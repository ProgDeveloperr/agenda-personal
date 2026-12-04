#!/usr/bin/env python3
import subprocess
import r53_tenant_regression as base

source = base.preflight()
marker = 'echo "AUTH_VERSION_MIGRATION=PASS"'
source = base.replace_once(source, marker, marker + '''
for migration in 016_admin_user_audit.sql 017_legal_acceptances.sql 018_password_recovery.sql; do
    dbsql "$DB" < "database/migrations/$migration" || fail "EXPORT_SCHEMA_FAILED"
done
echo "EXPORT_FULL_V11_SCHEMA=PASS"
''', 'EXPORT_SCHEMA_HOOK_CHANGED')
probe = base.read_source(base.INTEGRATION / 'r54_personal_export_stress_probe.php')
base.require(probe.startswith('<?php\n'), 'INVALID_EXPORT_PROBE')
with base.temporary_sources() as create:
    test = create(base.auth_prefix() + '\n' + probe[len('<?php\n'):], '.php')
    stage = base.replace_once(base.read_source(base.STAGE),
        '/var/www/tests/integration/https_auth_probe.php',
        '/var/www/tests/integration/' + test.name, 'EXPORT_PROBE_HOOK_CHANGED')
    stage = base.replace_once(stage,
        'php -d session.save_path=/tmp/r39-sessions \\\n' + '            /var/www/tests/integration/mfa_concurrency.php',
        'echo "BASELINE_MFA_CONCURRENCY=NOT_REPEATED"', 'MFA_HOOK_CHANGED')
    stage_path = create(stage, '.sh')
    start = 'echo "[RUN REAL PHP REPOSITORIES]"'
    end = 'echo "R39_PHP_DB_INTEGRATION=PASS"'
    base.require(source.count(start)==1 and source.count(end)==1,'EXPORT_RUNNER_HOOK_CHANGED')
    runner = create(source[:source.index(start)] +
        f'bash "{stage_path}" "$CID" "$CONFIG" "$PHP_IMAGE" || fail "R54_EXPORT_TEST_FAILED"\n' +
        source[source.index(end):], '.sh')
    for path in (stage_path, runner):
        subprocess.run(['bash','-n',str(path)],check=True)
    base.execute_suite(runner, ['AUTH_VERSION_MIGRATION=PASS','EXPORT_FULL_V11_SCHEMA=PASS',
        'R54_PERSONAL_EXPORT_STRESS_ASSERTIONS=PASS_16_TESTS','EXPORT_STRESS_INTERLEAVING=REAL_TWO_CONNECTIONS',
        'H2C3_STAGE=PASS','R39_PHP_DB_INTEGRATION=PASS','TEMP_DATABASE_REMOVED=YES'])
print('R54_PERSONAL_EXPORT_STRESS=PASS')
