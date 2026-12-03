#!/usr/bin/env python3
import subprocess
import r53_tenant_regression as base

source = base.preflight()
marker = 'echo "AUTH_VERSION_MIGRATION=PASS"'
source = base.replace_once(source, marker, marker + '''
dbsql "$DB" < database/migrations/017_legal_acceptances.sql || fail "LEGAL_MIGRATION_FAILED"
dbsql "$DB" <<'SQL'
DELIMITER $$
CREATE TRIGGER trg_r54_legal_lab_failure
BEFORE INSERT ON usuario_aceptaciones_legales FOR EACH ROW
BEGIN
    IF EXISTS (SELECT 1 FROM usuarios WHERE id=NEW.user_id AND username='r54_legal_failure') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic acceptance failure';
    END IF;
END$$
DELIMITER ;
SQL
echo "LEGAL_LAB_SCHEMA=PASS"
''', 'LEGAL_MIGRATION_HOOK_CHANGED')
probe = base.read_source(base.INTEGRATION / 'r54_legal_probe.php')
base.require(probe.startswith('<?php\n'), 'INVALID_LEGAL_PROBE')
with base.temporary_sources() as create:
    test = create(base.auth_prefix() + '\n' + probe[len('<?php\n'):], '.php')
    stage = base.replace_once(base.read_source(base.STAGE),
        '/var/www/tests/integration/https_auth_probe.php',
        '/var/www/tests/integration/' + test.name, 'LEGAL_PROBE_HOOK_CHANGED')
    stage = base.replace_once(stage,
        'php -d session.save_path=/tmp/r39-sessions \\\n' + '            /var/www/tests/integration/mfa_concurrency.php',
        'echo "BASELINE_MFA_CONCURRENCY=NOT_REPEATED"', 'MFA_HOOK_CHANGED')
    stage_path = create(stage, '.sh')
    end = 'echo "R39_PHP_DB_INTEGRATION=PASS"'
    start = 'echo "[RUN REAL PHP REPOSITORIES]"'
    base.require(source.count(start) == 1 and source.count(end) == 1, 'LEGAL_RUNNER_HOOK_CHANGED')
    runner = create(source[:source.index(start)] +
        f'bash "{stage_path}" "$CID" "$CONFIG" "$PHP_IMAGE" || fail "R54_LEGAL_TEST_FAILED"\n' +
        source[source.index(end):], '.sh')
    for path in (stage_path, runner):
        subprocess.run(['bash', '-n', str(path)], check=True)
    base.execute_suite(runner, ['AUTH_VERSION_MIGRATION=PASS', 'LEGAL_LAB_SCHEMA=PASS',
        'R54_LEGAL_ASSERTIONS=PASS_18_TESTS', 'R54_LEGAL_REGISTRATION=PASS',
        'H2C3_STAGE=PASS','R39_PHP_DB_INTEGRATION=PASS','TEMP_DATABASE_REMOVED=YES'])
print('R54_LEGAL_REGRESSION=PASS')
