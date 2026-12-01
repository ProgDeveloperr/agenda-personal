#!/usr/bin/env python3
"""Real InnoDB contention using disposable synthetic accounts."""

import json
import re
import select
import subprocess
import sys
import time


if len(sys.argv) != 2:
    raise RuntimeError('Expected disposable container ID')

cid = sys.argv[1]

if re.fullmatch(r'[a-f0-9]{64}', cid) is None:
    raise RuntimeError('Invalid container ID')

docker = ['sudo', '-n', 'docker']

metadata = json.loads(subprocess.check_output(
    docker + ['inspect', cid], text=True
))[0]

host = metadata['HostConfig']
labels = metadata['Config']['Labels'] or {}

if not (
    metadata['Name'].startswith('/r39-phpdb-')
    and metadata['State']['Running']
    and labels.get('jgg3360.r39') == 'php-db-integration'
    and host['NetworkMode'] == 'none'
    and '/var/lib/mysql' in (host.get('Tmpfs') or {})
    and not any(
        m['Type'] in ('bind', 'volume')
        for m in metadata.get('Mounts', [])
    )
):
    raise RuntimeError('Unsafe database container')

command = docker + [
    'exec', '-i', cid,
    'mariadb', '--no-defaults', '--skip-ssl',
    '--protocol=socket', '-uroot',
    '--batch', '--skip-column-names', '--unbuffered',
    'agenda_r39_staging',
]

checks = 0


def check(condition, label):
    global checks

    if not condition:
        raise RuntimeError('FAIL: ' + label)

    checks += 1
    print('PASS: ' + label, flush=True)


def query(sql):
    return subprocess.check_output(
        command + ['-e', sql],
        text=True,
        timeout=10,
    ).strip()


def row(uid):
    value = query(
        'SELECT auth_version,activo,rol FROM usuarios '
        f'WHERE id={uid}'
    ).split('\t')

    if len(value) != 3:
        raise RuntimeError('Synthetic account unavailable')

    return int(value[0]), int(value[1]), value[2]


class Connection:
    def __init__(self):
        self.process = subprocess.Popen(
            command,
            stdin=subprocess.PIPE,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            text=True,
            bufsize=1,
        )

        self.send(
            'SET SESSION innodb_lock_wait_timeout=30;'
            'SELECT CONNECTION_ID();'
        )

        self.id = int(self.receive())

    def send(self, sql):
        self.process.stdin.write(sql + '\n')
        self.process.stdin.flush()

    def receive(self, timeout=12):
        ready, _, _ = select.select(
            [self.process.stdout], [], [], timeout
        )

        if not ready:
            raise RuntimeError('SQL response timeout')

        result = self.process.stdout.readline()

        if not result:
            raise RuntimeError('SQL connection closed')

        return result.strip()

    def execute(self, sql):
        self.send(sql + "; SELECT 'DONE';")

        if self.receive() != 'DONE':
            raise RuntimeError('SQL operation not confirmed')

    def begin(self):
        self.execute('START TRANSACTION')

    def update(self, sql, uid):
        self.send(
            sql + '; SELECT auth_version FROM usuarios '
            f'WHERE id={uid};'
        )

    def close(self):
        if self.process.poll() is None:
            try:
                self.send('ROLLBACK;')
                self.process.stdin.close()
                self.process.wait(timeout=5)
            except Exception:
                self.process.terminate()
                try:
                    self.process.wait(timeout=3)
                except subprocess.TimeoutExpired:
                    self.process.kill()
                    self.process.wait()


def wait_for_lock(blocker, waiter):
    sql = (
        'SELECT COUNT(*) '
        'FROM information_schema.INNODB_LOCK_WAITS w '
        'JOIN information_schema.INNODB_TRX r '
        'ON r.trx_id=w.requesting_trx_id '
        'JOIN information_schema.INNODB_TRX b '
        'ON b.trx_id=w.blocking_trx_id '
        f'WHERE r.trx_mysql_thread_id={waiter.id} '
        f'AND b.trx_mysql_thread_id={blocker.id}'
    )

    deadline = time.monotonic() + 10

    while time.monotonic() < deadline:
        if int(query(sql)) > 0:
            return True
        time.sleep(0.2)

    return False


a0 = row(91001)
b0 = row(91002)

check(
    query('SELECT DATABASE()') == 'agenda_r39_staging'
    and a0 == (1, 1, 'USER')
    and b0 == (1, 1, 'USER'),
    'CONCURRENCY_SYNTHETIC_ENVIRONMENT',
)

a = None
b = None

try:
    a = Connection()
    b = Connection()

    # Scenario 1: two committed security changes.
    print('\n[CONCURRENT COMMIT]', flush=True)

    a.begin()
    b.begin()

    a.update(
        'UPDATE usuarios SET activo=0 WHERE id=91001',
        91001,
    )

    check(
        int(a.receive()) == a0[0] + 1
        and row(91001) == a0,
        'UNCOMMITTED_CHANGE_ISOLATED',
    )

    b.update(
        "UPDATE usuarios SET rol='ADMIN' WHERE id=91001",
        91001,
    )

    check(
        wait_for_lock(a, b),
        'REAL_ROW_LOCK_CONTENTION_OBSERVED',
    )

    a.execute('COMMIT')
    committed_version = int(b.receive())
    b.execute('COMMIT')

    a1 = row(91001)

    check(
        a1 == (a0[0] + 2, 0, 'ADMIN')
        and committed_version == a1[0],
        'CONCURRENT_COMMITS_NO_LOST_INCREMENT',
    )

    check(
        row(91002) == b0,
        'OTHER_ACCOUNT_UNCHANGED_AFTER_COMMITS',
    )

    # Scenario 2: first change rolls back.
    print('\n[CONCURRENT ROLLBACK]', flush=True)

    a.begin()
    b.begin()

    a.update(
        'UPDATE usuarios SET activo=1 WHERE id=91001',
        91001,
    )

    check(
        int(a.receive()) == a1[0] + 1
        and row(91001) == a1,
        'ROLLBACK_CANDIDATE_NOT_YET_VISIBLE',
    )

    b.update(
        'UPDATE usuarios SET auth_version=auth_version+1 '
        'WHERE id=91001',
        91001,
    )

    check(
        wait_for_lock(a, b),
        'ROLLBACK_ROW_LOCK_CONTENTION_OBSERVED',
    )

    a.execute('ROLLBACK')
    committed_version = int(b.receive())
    b.execute('COMMIT')

    a2 = row(91001)

    check(
        a2 == (a1[0] + 1, 0, 'ADMIN')
        and committed_version == a2[0],
        'ROLLBACK_DOES_NOT_PERSIST_EXTRA_INCREMENT',
    )

    # Scenario 3: different accounts remain independent.
    print('\n[INDEPENDENT ACCOUNT CONCURRENCY]', flush=True)

    a.begin()
    b.begin()

    a.update(
        "UPDATE usuarios SET rol='USER' WHERE id=91001",
        91001,
    )

    provisional = int(a.receive())

    b.update(
        'UPDATE usuarios SET auth_version=auth_version+1 '
        'WHERE id=91002',
        91002,
    )

    independent_version = int(b.receive(timeout=5))
    b.execute('COMMIT')

    check(
        independent_version == b0[0] + 1
        and provisional == a2[0] + 1
        and row(91001) == a2,
        'OTHER_ACCOUNT_COMMITS_WHILE_FIRST_ROW_LOCKED',
    )

    a.execute('ROLLBACK')

    check(
        row(91001) == a2,
        'FIRST_ACCOUNT_ROLLBACK_PRESERVED',
    )

    check(
        row(91002) == (b0[0] + 1, b0[1], b0[2]),
        'SECOND_ACCOUNT_INCREMENT_PERSISTED',
    )

finally:
    if a is not None:
        a.close()
    if b is not None:
        b.close()

deadline = time.monotonic() + 5

while time.monotonic() < deadline:
    if query(
        'SELECT COUNT(*) FROM information_schema.INNODB_LOCK_WAITS'
    ) == '0':
        break
    time.sleep(0.2)

check(
    query(
        'SELECT COUNT(*) FROM information_schema.INNODB_LOCK_WAITS'
    ) == '0',
    'ALL_ROW_LOCK_WAITS_RELEASED',
)

if checks != 12:
    raise RuntimeError('Assertion count mismatch')

print('R53_AUTH_VERSION_CONCURRENCY=PASS_12_TESTS')
print('REAL_LOCK_CONTENTION_SCENARIOS=2_OF_2')
print('REAL_USER_DATA_USED=NO')
