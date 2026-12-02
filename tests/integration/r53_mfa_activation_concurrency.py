#!/usr/bin/env python3

from pathlib import Path
import runpy

root = Path(__file__).resolve().parent

engine = runpy.run_path(
    str(root / 'r53_tenant_regression.py'),
    run_name='r53_mfa_activation_concurrency',
)

source = engine['preflight']()


def replace(text, old, new):
    if text.count(old) != 1:
        raise RuntimeError(
            'Unexpected infrastructure anchor: ' + repr(old)
        )
    return text.replace(old, new, 1)


with engine['temporary_sources']() as create:
    proxy = (
        root / 'https_session_proxy.php'
    ).read_text(encoding='utf-8')

    proxy2 = create(
        replace(
            proxy,
            'tls://127.0.0.1:18443',
            'tls://127.0.0.1:18444',
        ),
        '.php',
    )

    def parallel_create(text, suffix):
        if suffix == '.sh' and 'proxy_pid=$!' in text:
            text = replace(
                text,
                '        proxy_pid=""',
                '        proxy_pid=""\n'
                '        proxy2_pid=""',
            )

            text = replace(
                text,
                '        cleanup_processes() {',
                '''        cleanup_processes() {
            if [ -n "$proxy2_pid" ]; then
                kill "$proxy2_pid" 2>/dev/null || true
                wait "$proxy2_pid" 2>/dev/null || true
            fi
''',
            )

            anchor = (
                '        php ' + '\\' + '\n'
                '            -d session.save_path=/tmp/r39-sessions '
                + '\\' + '\n'
            )

            text = replace(
                text,
                anchor,
                anchor.replace(
                    '        php ',
                    '        PHP_CLI_SERVER_WORKERS=2 php ',
                    1,
                ),
            )

            text = replace(
                text,
                '        proxy_pid=$!',
                '        proxy_pid=$!\n\n'
                '        php /var/www/tests/integration/'
                + proxy2.name
                + ' >/tmp/r53-tls-second.log 2>&1 &\n'
                '        proxy2_pid=$!',
            )

            text = replace(
                text,
                'foreach ([18881, 18443] as $port)',
                'foreach ([18881, 18443, 18444] as $port)',
            )

            print('PARALLEL_PHP_WORKERS=CONFIGURED', flush=True)
            print('INDEPENDENT_TLS_PROXIES=2', flush=True)

        return create(text, suffix)

    runner = engine['build_https'](
        source,
        parallel_create,
        'MFA_ACTIVATION_RACE',
        'r53_mfa_activation_race_probe.php',
        12,
    )

    engine['execute_suite'](runner, [
        'AUTH_VERSION_MIGRATION=PASS',
        'R53_AUTH_VERSION_PERSISTENCE=PASS_17_TESTS',
        'SIMULTANEOUS_LOCKING_QUERIES=2',
        'R53_MFA_ACTIVATION_RACE_ASSERTIONS=PASS_12_TESTS',
        'R53_MFA_ACTIVATION_RACE_TENANT_ISOLATION=PASS',
        'H2C3_STAGE=PASS',
        'R39_PHP_DB_INTEGRATION=PASS',
        'TEMP_DATABASE_REMOVED=YES',
    ])

print('R53_MFA_ACTIVATION_RACE_VERIFIED=12_OF_12')
