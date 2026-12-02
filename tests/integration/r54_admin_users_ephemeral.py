#!/usr/bin/env python3

import subprocess
from pathlib import Path

import r53_tenant_regression as base

root = base.ROOT
directory = base.INTEGRATION

source = base.preflight()

source = base.replace_once(
    source,
    'echo "AUTH_VERSION_MIGRATION=PASS"',
    'echo "AUTH_VERSION_MIGRATION=PASS"\n' + '\necho "[R54 AUDIT MIGRATION]"\n\ndbsql "$DB" < database/migrations/016_admin_user_audit.sql\n\necho "R54_AUDIT_SCHEMA=PASS"\n\ndbsql "$DB" <<\'SQL\'\nDELIMITER $$\n\nCREATE TRIGGER trg_r54_lab_audit_fault\nBEFORE INSERT ON admin_user_audit\nFOR EACH ROW\nBEGIN\n    IF NEW.action_name=\'revoke\'\n       AND EXISTS (\n           SELECT 1 FROM usuarios\n           WHERE id=NEW.target_user_id\n             AND username=\'r54_dir_26\'\n       )\n    THEN\n        SIGNAL SQLSTATE \'45000\'\n        SET MESSAGE_TEXT=\'Synthetic R54 audit failure\';\n    END IF;\nEND$$\n\nDELIMITER ;\nSQL\n\necho "LAB_ONLY_AUDIT_FAULT_INJECTOR=READY"\n',
    "AUDIT_MIGRATION_HOOK_CHANGED"
)


probe_source = (
    directory / "r54_admin_users_probe.php"
).read_text()

base.require(
    probe_source.startswith("<?php\n"),
    "INVALID_PROBE"
)

with base.temporary_sources() as temporary:

    probe = temporary(
        base.auth_prefix()
        + "\n"
        + probe_source[len("<?php\n"):],
        ".php"
    )

    stage = base.STAGE.read_text()

    stage = base.replace_once(
        stage,
        "/var/www/tests/integration/https_auth_probe.php",
        "/var/www/tests/integration/" + probe.name,
        "PROBE_HOOK_CHANGED"
    )

    stage = base.replace_once(
        stage,
        'php -d session.save_path=/tmp/r39-sessions \\\n'
        '            /var/www/tests/integration/mfa_concurrency.php',
        'echo "BASELINE_MFA_CONCURRENCY=NOT_REPEATED"',
        "MFA_HOOK_CHANGED"
    )

    stage_path = temporary(stage, ".sh")

    begin = 'echo "[RUN REAL PHP REPOSITORIES]"'
    end = 'echo "R39_PHP_DB_INTEGRATION=PASS"'

    base.require(
        source.count(begin) == 1
        and source.count(end) == 1,
        "RUNNER_HOOK_CHANGED"
    )

    start_index = source.index(begin)
    end_index = source.index(end, start_index)

    hook = (
        f'bash "{stage_path}" '
        '"$CID" "$CONFIG" "$PHP_IMAGE" '
        '|| fail "R54_ADMIN_TEST_FAILED"\n'
    )

    runner = temporary(
        source[:start_index]
        + hook
        + source[end_index:],
        ".sh"
    )

    subprocess.run(
        ["bash", "-n", str(stage_path)],
        check=True
    )

    subprocess.run(
        ["bash", "-n", str(runner)],
        check=True
    )

    base.execute_suite(runner, [
        "AUTH_VERSION_MIGRATION=PASS",
        "R54_ADMIN_USERS_REGRESSION=PASS",
        "R54_ADMIN_MUTATIONS=PASS",
        "R54_AUDIT_SCHEMA=PASS",
        "R54_ADMIN_AUDIT=PASS",
        "R54_PREMIUM_UI_CONTRACT=PASS",
        "R54_DESIGNER_UI_CONTRACT=PASS",
        "R54_ADMIN_USERS_ASSERTIONS=PASS_65_TESTS",
        "R54_ADMIN_ATOMIC_ROLLBACK=PASS",
        "R54_ADMIN_CONCURRENCY=PASS",
        "H2C3_STAGE=PASS",
        "R39_PHP_DB_INTEGRATION=PASS",
        "TEMP_DATABASE_REMOVED=YES",
    ])

print("R54_C5_V1_REGRESSION=PASS")
print("LAB_CLEANUP=PASS")
