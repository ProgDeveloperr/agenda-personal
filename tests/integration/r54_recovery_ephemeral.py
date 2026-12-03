#!/usr/bin/env python3
import subprocess
import r53_tenant_regression as base

source = base.preflight()
source = base.replace_once(source, 'echo "AUTH_VERSION_MIGRATION=PASS"', '''echo "AUTH_VERSION_MIGRATION=PASS"
dbsql "$DB" < database/migrations/016_admin_user_audit.sql || fail "AUDIT_SCHEMA_FAILED"
dbsql "$DB" < database/migrations/017_legal_acceptances.sql || fail "LEGAL_SCHEMA_FAILED"
echo "BASELINE_LEGAL_AND_AUDIT_SCHEMA=PASS"
dbsql "$DB" < database/migrations/018_password_recovery.sql || fail "RECOVERY_SCHEMA_FAILED"
dbsql "$DB" <<'SQL'
DELIMITER $$
CREATE TRIGGER trg_r54_recovery_lab_fault
BEFORE DELETE ON usuario_password_recuperacion
FOR EACH ROW
BEGIN
    IF OLD.user_id=91002 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic recovery consumption failure';
    END IF;
END$$
DELIMITER ;
SQL
echo "RECOVERY_LAB_SCHEMA=PASS"''', 'RECOVERY_SCHEMA_HOOK_CHANGED')
probe = base.read_source(base.INTEGRATION / 'r54_recovery_probe.php')
base.require(probe.startswith('<?php\n'), 'INVALID_RECOVERY_PROBE')
with base.temporary_sources() as create:
    test = create(base.auth_prefix() + '\n' + probe[len('<?php\n'):], '.php')
    stage = base.replace_once(base.read_source(base.STAGE),
        '/var/www/tests/integration/https_auth_probe.php',
        '/var/www/tests/integration/' + test.name, 'RECOVERY_PROBE_HOOK_CHANGED')
    stage = base.replace_once(stage,
        'php -d session.save_path=/tmp/r39-sessions \\\n' + '            /var/www/tests/integration/mfa_concurrency.php',
        'echo "BASELINE_MFA_CONCURRENCY=NOT_REPEATED"', 'MFA_HOOK_CHANGED')
    stage_path = create(stage, '.sh')
    marker = 'echo "R39_PHP_DB_INTEGRATION=PASS"'
    start = 'echo "[RUN REAL PHP REPOSITORIES]"'
    base.require(source.count(start)==1 and source.count(marker)==1,'RECOVERY_RUNNER_HOOK_CHANGED')
    runner = create(source[:source.index(start)] +
        f'bash "{stage_path}" "$CID" "$CONFIG" "$PHP_IMAGE" || fail "R54_RECOVERY_TEST_FAILED"\n' +
        source[source.index(marker):], '.sh')
    for path in (stage_path, runner):
        subprocess.run(['bash','-n',str(path)],check=True)
    base.execute_suite(runner, ['AUTH_VERSION_MIGRATION=PASS','BASELINE_LEGAL_AND_AUDIT_SCHEMA=PASS','RECOVERY_LAB_SCHEMA=PASS',
        'R54_RECOVERY_ASSERTIONS=PASS_26_TESTS','R54_RECOVERY_TENANT_ISOLATION=PASS',
        'H2C3_STAGE=PASS','R39_PHP_DB_INTEGRATION=PASS','TEMP_DATABASE_REMOVED=YES'])
print('R54_RECOVERY_REGRESSION=PASS')
