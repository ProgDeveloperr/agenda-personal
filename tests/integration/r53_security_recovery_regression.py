#!/usr/bin/env python3
"""R53: isolated concurrency and security recovery regression."""

from pathlib import Path
import runpy
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]
INTEGRATION = ROOT / 'tests/integration'

engine = runpy.run_path(
    str(INTEGRATION / 'r53_tenant_regression.py'),
    run_name='r53_security_recovery',
)


def database_suite(filename, failure, markers):
    source = engine['preflight']()

    anchor = 'echo "R39_PHP_DB_INTEGRATION=PASS"'

    if source.count(anchor) != 1:
        raise RuntimeError('Database runner contract changed')

    hook = (
        f'python3 -u -B tests/integration/{filename} "$CID"'
        f' || fail "{failure}"\n'
        + anchor
    )

    with engine['temporary_sources']() as create:
        runner = create(
            source.replace(anchor, hook, 1),
            '.sh',
        )

        subprocess.run(
            ['bash', '-n', str(runner)],
            check=True,
        )

        engine['execute_suite'](
            runner,
            markers + [
                'AUTH_VERSION_MIGRATION=PASS',
                'R53_AUTH_VERSION_PERSISTENCE=PASS_17_TESTS',
                'R39_PHP_DB_INTEGRATION=PASS',
                'TEMP_DATABASE_REMOVED=YES',
            ],
        )


def main():
    print('SECURITY_SUITE_EXECUTION=SEQUENTIAL', flush=True)

    print('\n[R53 SECURITY: SQL CONCURRENCY]', flush=True)

    database_suite(
        'r53_auth_version_concurrency.py',
        'AUTH_VERSION_CONCURRENCY_FAILED',
        [
            'R53_AUTH_VERSION_CONCURRENCY=PASS_12_TESTS',
            'REAL_LOCK_CONTENTION_SCENARIOS=2_OF_2',
        ],
    )

    print('\n[R53 SECURITY: MFA CONCURRENCY]', flush=True)

    subprocess.run(
        [
            sys.executable, '-u', '-B',
            str(
                INTEGRATION /
                'r53_mfa_activation_concurrency.py'
            ),
        ],
        cwd=ROOT,
        check=True,
    )

    print('\n[R53 SECURITY: SQL RESTORE]', flush=True)

    database_suite(
        'r53_auth_restore_probe.py',
        'AUTH_RESTORE_PROBE_FAILED',
        [
            'R53_AUTH_RESTORE_ASSERTIONS=PASS_14_TESTS',
            'AUTH_VERSION_REWIND=CONFIRMED',
            'AUTH_VERSION_COLLISION=CONFIRMED',
            'MFA_SECURITY_STATE_REWIND=CONFIRMED',
            'RESTORED_TRIGGER=FUNCTIONAL',
            'SYNTHETIC_BACKUP_REMOVED=YES',
        ],
    )

    print('\n[R53 SECURITY: SESSION INVALIDATION]', flush=True)

    engine['run_suite'](
        engine['preflight'](),
        'RESTORE_SESSION',
        'r53_restore_session_probe.php',
        18,
        False,
    )

    if engine['docker_test_containers']():
        raise RuntimeError('Security regression cleanup failed')

    print('R53_SECURITY_RECOVERY_ASSERTIONS=PASS_56_TESTS')
    print('R53_SECURITY_RECOVERY_SUITES=PASS_4_OF_4')
    print('R53_SECURITY_RECOVERY_CLEANUP=VERIFIED')


if __name__ == '__main__':
    main()
