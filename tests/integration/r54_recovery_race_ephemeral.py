#!/usr/bin/env python3
import subprocess
import r53_tenant_regression as base

source=base.preflight()
marker='echo "AUTH_VERSION_MIGRATION=PASS"'
source=base.replace_once(source,marker,marker+'''
for migration in 016_admin_user_audit.sql 017_legal_acceptances.sql 018_password_recovery.sql; do
    dbsql "$DB" < "database/migrations/$migration" || fail "RECOVERY_SCHEMA_FAILED"
done
echo "RECOVERY_RACE_RESTORE_SCHEMA=PASS"
''','RECOVERY_RACE_SCHEMA_HOOK_CHANGED')
start='echo "[RUN REAL PHP REPOSITORIES]"'
end='echo "R39_PHP_DB_INTEGRATION=PASS"'
base.require(source.count(start)==1 and source.count(end)==1,'RECOVERY_RACE_RUNNER_HOOK_CHANGED')
with base.temporary_sources() as create:
    runner=create(source[:source.index(start)]+'''python3 -u -B tests/integration/r54_recovery_race_driver.py "$CID" "$CONFIG" "$PHP_IMAGE" || fail "RECOVERY_RACE_RESTORE_FAILED"
'''+source[source.index(end):],'.sh')
    subprocess.run(['bash','-n',str(runner)],check=True)
    base.execute_suite(runner,['AUTH_VERSION_MIGRATION=PASS','RECOVERY_RACE_RESTORE_SCHEMA=PASS',
        'R54_RECOVERY_RACE_RESTORE_ASSERTIONS=PASS_15_TESTS','R39_PHP_DB_INTEGRATION=PASS','TEMP_DATABASE_REMOVED=YES'])
print('R54_RECOVERY_RACE_RESTORE=PASS')
