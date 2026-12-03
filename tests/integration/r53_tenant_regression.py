#!/usr/bin/env python3
"""R53: complementary tenant regression using isolated R39 infrastructure."""

import argparse
import hashlib
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile
from contextlib import contextmanager


ROOT = Path(__file__).resolve().parents[2]
INTEGRATION = ROOT / 'tests/integration'

RUNNER = INTEGRATION / 'php_tenant_ephemeral.sh'
STAGE = INTEGRATION / 'https_authenticated_stage.sh'
AUTH = INTEGRATION / 'https_auth_probe.php'
RECURRENCE = INTEGRATION / 'r45_recurrence_regression.php'

RUNNER_SHA = (
    'cda20baf973dc568cc4e83b0659f39f2'
    'e9317ae82ce7471136afd8c7ad02ff49'
)

SUITES = (
    ('VIDA', 'r53_vida_tenant_probe.php', 31),
    ('NOTIFICATIONS', 'r53_notifications_tenant_probe.php', 59),
    ('HOY', 'r53_hoy_tenant_probe.php', 68),
    ('READ_MODELS', 'r53_read_models_tenant_probe.php', 54),
    ('PASSWORD_POLICY', 'r53_password_policy_probe.php', 34),
    ('SESSION_VERSION', 'r53_session_version_probe.php', 23),
    ('MFA_LIFECYCLE', 'r53_mfa_lifecycle_probe.php', 32),
    ('MFA_COMPLEMENT', 'r53_mfa_complement_probe.php', 28),
)


def require(condition, reason):
    if not condition:
        raise RuntimeError(reason)


def read_source(path):
    require(
        path.is_file() and not path.is_symlink(),
        'INVALID_SOURCE_' + path.name,
    )
    return path.read_text(encoding='utf-8')


def replace_once(source, old, new, label):
    require(source.count(old) == 1, label)
    return source.replace(old, new, 1)


def branch_runner(source):
    branch = subprocess.check_output(
        ['git', 'branch', '--show-current'],
        cwd=ROOT,
        text=True,
    ).strip()

    require(
        re.fullmatch(r'[A-Za-z0-9._/-]{1,120}', branch)
        is not None,
        'UNSUPPORTED_BRANCH',
    )

    if branch in ('main', 'refactor/r39-architecture'):
        return source

    old = '"$R39_TEST_BRANCH" == "main" ]]'

    new = (
        '"$R39_TEST_BRANCH" == "main" || '
        f'"$R39_TEST_BRANCH" == "{branch}" ]]'
    )

    return replace_once(
        source, old, new,
        'BRANCH_GUARD_CHANGED',
    )


@contextmanager
def temporary_sources():
    files = []

    def create(source, suffix):
        fd, name = tempfile.mkstemp(
            prefix='.r53-regression-',
            suffix=suffix,
            dir=INTEGRATION,
        )

        path = Path(name)
        files.append(path)

        with os.fdopen(fd, 'w', encoding='utf-8') as stream:
            stream.write(source)

        return path

    try:
        yield create
    finally:
        for path in reversed(files):
            path.unlink(missing_ok=True)


def docker_test_containers():
    return subprocess.check_output(
        [
            'sudo', '-n', 'docker', 'ps', '-aq',
            '--filter',
            'label=jgg3360.r39=php-db-integration',
        ],
        text=True,
    ).strip()


def preflight():
    require(
        ROOT == Path('/home/joaquin/repos/agenda-personal'),
        'UNEXPECTED_REPOSITORY',
    )

    source = read_source(RUNNER)

    require(
        hashlib.sha256(RUNNER.read_bytes()).hexdigest()
        == RUNNER_SHA,
        'ORIGINAL_RUNNER_HASH_CHANGED',
    )

    for flag in (
        '--network=none',
        '--pull=never',
        '--read-only',
        '--tmpfs /var/lib/mysql',
        'agenda_r39_staging',
    ):
        require(flag in source, 'ISOLATION_CONTRACT_CHANGED')

    read_source(RECURRENCE)

    return branch_runner(source)


def auth_prefix():
    source = read_source(AUTH)

    marker = '$a = clientR39();'

    require(
        source.count(marker) == 1,
        'AUTH_HELPER_BOUNDARY_CHANGED',
    )

    prefix = source.split(marker, 1)[0]

    for guard in (
        'agenda_r39_staging',
        'CURLOPT_SSL_VERIFYPEER => true',
        'CURLOPT_SSL_VERIFYHOST => 2',
        'r39.test.invalid:18443:127.0.0.1',
    ):
        require(guard in prefix, 'HTTPS_CONTRACT_CHANGED')

    return prefix


def build_recurrence(source, create):
    old = (
        'php tests/integration/php_tenant_repository.php'
        ' && php tests/integration/php_tareas_repository.php'
    )

    new = (
        old
        + ' && R45_EPHEMERAL_PROBE=1'
        + ' php tests/integration/r45_recurrence_regression.php'
    )

    patched = replace_once(
        source, old, new,
        'RECURRENCE_HOOK_CHANGED',
    )

    return create(patched, '.sh')


def build_https(source, create, label, filename, count):
    suite = read_source(INTEGRATION / filename)

    require(
        suite.startswith('<?php\n'),
        'INVALID_PHP_SOURCE_' + label,
    )

    marker = f'R53_{label}_TENANT_ISOLATION=PASS'

    require(
        marker in suite
        and 'agenda_r39_staging' in suite,
        'INVALID_SUITE_CONTRACT_' + label,
    )

    body = suite[len('<?php\n'):]

    probe = (
        auth_prefix()
        + '\n'
        + body
        + '\n'
        + f'if ($checks !== {count}) {{\n'
        + '    fwrite(STDERR, "R53_ASSERTION_COUNT_MISMATCH\\n");\n'
        + '    exit(1);\n'
        + '}\n'
    )

    probe_path = create(probe, '.php')

    stage = read_source(STAGE)

    stage = replace_once(
        stage,
        '/var/www/tests/integration/https_auth_probe.php',
        '/var/www/tests/integration/' + probe_path.name,
        'HTTPS_PROBE_HOOK_CHANGED',
    )

    old_mfa = (
        'php -d session.save_path=/tmp/r39-sessions \\\n'
        '            /var/www/tests/integration/mfa_concurrency.php'
    )

    stage = replace_once(
        stage,
        old_mfa,
        'echo "MFA_CONCURRENCY=ALREADY_COVERED_BY_BASELINE"',
        'MFA_STAGE_HOOK_CHANGED',
    )

    stage = replace_once(
        stage,
        'echo "[R39 MFA TRUE CONCURRENCY]"',
        'echo "[R53 COMPLEMENTARY STAGE]"',
        'MFA_STAGE_LABEL_CHANGED',
    )

    stage_path = create(stage, '.sh')

    subprocess.run(
        ['bash', '-n', str(stage_path)],
        check=True,
    )

    old_hook = 'echo "R39_PHP_DB_INTEGRATION=PASS"'

    new_hook = (
        'bash tests/integration/' + stage_path.name
        + ' "$CID" "$CONFIG" "$PHP_IMAGE"'
        + ' || fail "R53_HTTPS_SUITE_FAILED"\n'
        + old_hook
    )

    runner = replace_once(
        source, old_hook, new_hook,
        'DATABASE_STAGE_HOOK_CHANGED',
    )

    return create(runner, '.sh')


def execute_suite(runner, expected_markers):
    require(
        not docker_test_containers(),
        'EXISTING_EPHEMERAL_DATABASE',
    )

    found = {marker: 0 for marker in expected_markers}
    failed = False

    with subprocess.Popen(
        ['bash', str(runner)],
        cwd=ROOT,
        stdout=subprocess.PIPE,
        stderr=subprocess.STDOUT,
        text=True,
        bufsize=1,
    ) as process:
        for line in process.stdout:
            print(line, end='', flush=True)

            line = line.strip()

            if line.startswith('FAIL:'):
                failed = True

            if line in found:
                found[line] += 1

        code = process.wait()

    require(
        not docker_test_containers(),
        'EPHEMERAL_DATABASE_CLEANUP_FAILED',
    )

    require(code == 0 and not failed, 'SUITE_EXECUTION_FAILED')

    for marker, count in found.items():
        require(
            count == 1,
            'MISSING_OR_DUPLICATE_MARKER_' + marker,
        )


def run_suite(source, label, filename, count, prepare_only):
    print(f'\n[R53 SUITE: {label}]', flush=True)
    if label == 'PASSWORD_POLICY':
        marker = 'echo "AUTH_VERSION_MIGRATION=PASS"'
        source = replace_once(source, marker, marker + '\ndbsql "$DB" < database/migrations/017_legal_acceptances.sql || fail "LEGAL_MIGRATION_FAILED"\n', 'LEGAL_MIGRATION_HOOK_CHANGED')

    with temporary_sources() as create:

        if label == 'RECURRENCE':
            runner = build_recurrence(source, create)
            markers = [
                'R45_RECURRENCE_DB_ASSERTIONS=PASS_30_TESTS',
                'R45_RECURRENCE_DB_TEST=PASS',
            ]

        else:
            runner = build_https(
                source, create, label, filename, count
            )

            markers = [
                f'R53_{label}_ASSERTIONS=PASS_{count}_TESTS',
                f'R53_{label}_TENANT_ISOLATION=PASS',
                'H2C3_STAGE=PASS',
            ]

        subprocess.run(
            ['bash', '-n', str(runner)],
            check=True,
        )

        if prepare_only:
            print(f'R53_{label}_BRIDGE=PREPARED', flush=True)
        else:
            execute_suite(
                runner,
                markers + [
                    'R39_PHP_DB_INTEGRATION=PASS',
                    'TEMP_DATABASE_REMOVED=YES',
                    'AUTH_VERSION_MIGRATION=PASS',
                    'R53_AUTH_VERSION_PERSISTENCE=PASS_17_TESTS',
                ],
            )

    if not prepare_only:
        print(f'R53_{label}_VERIFIED={count}_OF_{count}', flush=True)

    return count


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--prepare-only', action='store_true')
    args = parser.parse_args()

    source = preflight()

    print('ORIGINAL_DB_RUNNER=VERIFIED', flush=True)
    print('SUITE_EXECUTION=SEQUENTIAL', flush=True)
    print('DATABASE_SCOPE=EPHEMERAL_ONLY', flush=True)

    total = run_suite(
        source, 'RECURRENCE', None, 30, args.prepare_only
    )

    for label, filename, count in SUITES:
        total += run_suite(
            source, label, filename, count, args.prepare_only
        )

    require(total == 359, 'TOTAL_ASSERTION_CONTRACT_CHANGED')

    if args.prepare_only:
        print('R53_PREPARATION=PASS_9_SUITES')
        print('R53_ASSERTIONS_CONFIGURED=359')
        print('DATABASE_TESTS_EXECUTED=NO')
    else:
        print('R53_COMPLEMENTARY_ASSERTIONS=PASS_359_TESTS')
        print('R53_COMPLEMENTARY_SUITES=PASS_9_OF_9')
        print('R53_EPHEMERAL_CLEANUP=VERIFIED')
        print('R53_TENANT_REGRESSION=PASS')


if __name__ == '__main__':
    try:
        main()
    except (RuntimeError, OSError, subprocess.CalledProcessError) as error:
        print('R53_TENANT_REGRESSION=FAIL', file=sys.stderr)
        print(str(error), file=sys.stderr)
        sys.exit(1)
