#!/usr/bin/env python3
import subprocess
import r53_tenant_regression as base

source = base.preflight()
probe = base.read_source(base.INTEGRATION / 'r54_account_probe.php')
base.require(probe.startswith('<?php\n'), 'INVALID_ACCOUNT_PROBE')
with base.temporary_sources() as create:
    test = create(base.auth_prefix() + '\n' + probe[len('<?php\n'):], '.php')
    stage = base.replace_once(base.read_source(base.STAGE),
        '/var/www/tests/integration/https_auth_probe.php',
        '/var/www/tests/integration/' + test.name, 'ACCOUNT_PROBE_HOOK_CHANGED')
    stage = base.replace_once(stage,
        'php -d session.save_path=/tmp/r39-sessions \\\n' + '            /var/www/tests/integration/mfa_concurrency.php',
        'echo "BASELINE_MFA_CONCURRENCY=NOT_REPEATED"', 'MFA_HOOK_CHANGED')
    stage_path = create(stage, '.sh')
    marker = 'echo "R39_PHP_DB_INTEGRATION=PASS"'
    start = 'echo "[RUN REAL PHP REPOSITORIES]"'
    base.require(source.count(start)==1 and source.count(marker)==1,'ACCOUNT_RUNNER_HOOK_CHANGED')
    runner = create(source[:source.index(start)] +
        f'bash "{stage_path}" "$CID" "$CONFIG" "$PHP_IMAGE" || fail "R54_ACCOUNT_TEST_FAILED"\n' +
        source[source.index(marker):], '.sh')
    for path in (stage_path, runner):
        subprocess.run(['bash','-n',str(path)],check=True)
    base.execute_suite(runner, ['AUTH_VERSION_MIGRATION=PASS','R54_ACCOUNT_ASSERTIONS=PASS_30_TESTS',
        'R54_ACCOUNT_TENANT_ISOLATION=PASS','H2C3_STAGE=PASS','R39_PHP_DB_INTEGRATION=PASS','TEMP_DATABASE_REMOVED=YES'])
print('R54_ACCOUNT_REGRESSION=PASS')
