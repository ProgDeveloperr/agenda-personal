#!/usr/bin/env python3
"""Characterize security-state rollback after a real synthetic SQL restore."""

import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile


if len(sys.argv) != 2:
    raise RuntimeError('Expected disposable container ID')

cid = sys.argv[1]

if re.fullmatch(r'[a-f0-9]{64}', cid) is None:
    raise RuntimeError('Invalid disposable container ID')

docker = ['sudo', '-n', 'docker']

meta = json.loads(subprocess.check_output(
    docker + ['inspect', cid], text=True
))[0]

host = meta['HostConfig']

if not (
    meta['Name'].startswith('/r39-phpdb-')
    and meta['State']['Running']
    and (meta['Config']['Labels'] or {}).get(
        'jgg3360.r39'
    ) == 'php-db-integration'
    and host['NetworkMode'] == 'none'
    and '/var/lib/mysql' in (host.get('Tmpfs') or {})
    and not any(
        mount['Type'] in ('bind', 'volume')
        for mount in meta.get('Mounts', [])
    )
):
    raise RuntimeError('Unsafe restore environment')

DB = 'agenda_r39_staging'

client = docker + [
    'exec', '-i', cid,
    'mariadb', '--no-defaults', '--skip-ssl',
    '--protocol=socket', '-uroot',
    '--batch', '--skip-column-names', DB,
]

checks = 0


def query(sql):
    return subprocess.check_output(
        client + ['-e', sql],
        text=True,
        timeout=20,
    ).strip()


def check(ok, label):
    global checks

    if not ok:
        raise RuntimeError('FAIL: ' + label)

    checks += 1
    print('PASS: ' + label, flush=True)


def user(uid):
    return tuple(query(
        'SELECT auth_version,activo,rol,password_hash '
        f'FROM usuarios WHERE id={uid}'
    ).split('\t'))


def mfa_state():
    return query(
        'SELECT last_used_step,failed_count,'
        'IF(blocked_until IS NULL,0,1) '
        'FROM usuario_mfa WHERE user_id=91003'
    )


def recovery_state():
    return query(
        'SELECT COUNT(*),'
        'COALESCE(SUM(used_at IS NOT NULL),0) '
        'FROM usuario_mfa_recuperacion WHERE user_id=91003'
    )


def task_state():
    return query(
        'SELECT id,user_id FROM tareas '
        'WHERE id IN (93001,93002) ORDER BY id'
    )


a0 = user(91001)
b0 = user(91002)
tasks0 = task_state()

check(
    query('SELECT DATABASE()') == DB
    and a0[:3] == ('1', '1', 'USER')
    and b0[:3] == ('1', '1', 'USER')
    and query(
        'SELECT COUNT(*) FROM usuarios WHERE id=91003'
    ) == '0',
    'RESTORE_SYNTHETIC_ENVIRONMENT',
)

# Metadata-only synthetic MFA fixture.
# No valid password, TOTP secret or recovery credential.
query("""
INSERT INTO usuarios
    (id,username,nombre,password_hash,rol,activo)
VALUES
    (91003,'r53_restore_admin','Synthetic Restore Admin',
     'R53_SYNTHETIC_BEFORE','ADMIN',1);

INSERT INTO usuario_mfa
    (user_id,secret_nonce,secret_cipher,enabled_at,last_used_step)
VALUES
    (91003,UNHEX(REPEAT('12',24)),
     UNHEX(REPEAT('34',48)),NOW(),100);

INSERT INTO usuario_mfa_recuperacion
    (user_id,code_hash)
VALUES
    (91003,SHA2('R53_SYNTHETIC_RECOVERY_FIXTURE',256));
""")

admin0 = user(91003)
mfa0 = mfa_state()
recovery0 = recovery_state()

check(
    admin0[:3] == ('1', '1', 'ADMIN')
    and mfa0 == '100\t0\t0'
    and recovery0 == '1\t0',
    'RESTORE_SECURITY_FIXTURE_CREATED',
)

os.umask(0o077)

with tempfile.TemporaryDirectory(
    prefix='r53-auth-restore-'
) as directory:

    backup = Path(directory) / 'synthetic.sql'

    print('\n[REAL SYNTHETIC BACKUP]', flush=True)

    with backup.open('wb') as output:
        subprocess.run(
            docker + [
                'exec', '-i', cid,
                'mariadb-dump',
                '--no-defaults', '--skip-ssl',
                '--protocol=socket', '-uroot',
                '--single-transaction',
                '--skip-lock-tables',
                '--triggers',
                '--hex-blob',
                DB,
            ],
            stdout=output,
            check=True,
            timeout=45,
        )

    check(
        backup.stat().st_size > 0
        and backup.stat().st_mode & 0o777 == 0o600
        and b'trg_usuarios_auth_version_bu'
            in backup.read_bytes(),
        'RESTORE_DUMP_CREATED_WITH_TRIGGER',
    )

    print('\n[SECURITY CHANGES AFTER BACKUP]', flush=True)

    query(
        'UPDATE usuarios SET auth_version=auth_version+1 '
        'WHERE id=91001'
    )

    intermediate = user(91001)

    query(
        'UPDATE usuarios SET auth_version=auth_version+1 '
        'WHERE id=91001'
    )

    check(
        intermediate[0] == '2'
        and user(91001)[0] == '3',
        'RESTORE_TWO_REVOCATIONS_PERSISTED',
    )

    query("""
        UPDATE usuarios
        SET password_hash='R53_SYNTHETIC_AFTER',
            rol='USER',
            activo=0
        WHERE id=91003
    """)

    check(
        user(91003) == (
            '2', '0', 'USER', 'R53_SYNTHETIC_AFTER'
        ),
        'RESTORE_ADMIN_SECURITY_CHANGED',
    )

    query("""
        UPDATE usuario_mfa
        SET last_used_step=200,failed_count=5,
            blocked_until=DATE_ADD(NOW(), INTERVAL 10 MINUTE)
        WHERE user_id=91003;

        UPDATE usuario_mfa_recuperacion
        SET used_at=NOW()
        WHERE user_id=91003;
    """)

    check(
        mfa_state() == '200\t5\t1'
        and recovery_state() == '1\t1',
        'RESTORE_RECOVERY_CONSUMPTION_PERSISTED',
    )

    check(
        user(91002) == b0,
        'RESTORE_OTHER_ACCOUNT_UNCHANGED_BEFORE_RESTORE',
    )

    print('\n[REAL SYNTHETIC RESTORATION]', flush=True)

    with backup.open('rb') as source:
        subprocess.run(
            client,
            stdin=source,
            stdout=subprocess.DEVNULL,
            check=True,
            timeout=45,
        )

    check(
        user(91001) == a0,
        'RESTORE_AUTH_VERSION_REWIND_OBSERVED',
    )

    check(
        user(91003) == admin0,
        'RESTORE_OLD_PASSWORD_ROLE_AND_STATUS_OBSERVED',
    )

    check(
        mfa_state() == mfa0
        and recovery_state() == recovery0,
        'RESTORE_OLD_MFA_SECURITY_STATE_OBSERVED',
    )

    check(
        task_state() == tasks0
        and tasks0 == '93001\t91001\n93002\t91002',
        'RESTORE_TENANT_TASK_DATA_PRESERVED',
    )

    check(
        query("""
            SELECT COUNT(*)
            FROM information_schema.TRIGGERS
            WHERE TRIGGER_SCHEMA=DATABASE()
              AND TRIGGER_NAME='trg_usuarios_auth_version_bu'
              AND EVENT_OBJECT_TABLE='usuarios'
              AND ACTION_TIMING='BEFORE'
              AND EVENT_MANIPULATION='UPDATE'
        """) == '1',
        'RESTORE_TRIGGER_DEFINITION_PRESERVED',
    )

    # Incrementing a restored version is not sufficient:
    # it can produce a version that already existed.
    query(
        'UPDATE usuarios SET auth_version=auth_version+1 '
        'WHERE id=91001'
    )

    check(
        user(91001) == intermediate,
        'RESTORE_PREVIOUS_VERSION_COLLISION_OBSERVED',
    )

    query(
        'UPDATE usuarios SET activo=0 WHERE id=91001'
    )

    check(
        user(91001)[:3] == ('3', '0', 'USER')
        and user(91002) == b0,
        'RESTORE_TRIGGER_EXECUTES_AFTER_RESTORATION',
    )

if checks != 14:
    raise RuntimeError('Restore assertion count mismatch')

print('R53_AUTH_RESTORE_ASSERTIONS=PASS_14_TESTS')
print('AUTH_VERSION_REWIND=CONFIRMED')
print('AUTH_VERSION_COLLISION=CONFIRMED')
print('MFA_SECURITY_STATE_REWIND=CONFIRMED')
print('RESTORED_TRIGGER=FUNCTIONAL')
print('SYNTHETIC_BACKUP_REMOVED=YES')
print('REAL_USER_DATA_USED=NO')
print('REAL_BACKUPS_USED=NO')
