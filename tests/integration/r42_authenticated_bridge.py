#!/usr/bin/env python3
"""R42: compatibility bridge for the validated R39 integration suite."""

from pathlib import Path
import subprocess
import hashlib
import re
import tempfile
import os
import sys

ROOT = Path(__file__).resolve().parents[2]
EXPECTED_ROOT = Path("/home/joaquin/repos/agenda-personal")
RUNNER = ROOT / "tests/integration/php_tenant_ephemeral.sh"

EXPECTED_SHA = (
    "5ae09fd0486b0b9aba35e55499fb486a3b84c562dd92a10b491763335e381254"
)

def fail(reason):
    print("R42_BRIDGE=BLOCKED_" + reason, flush=True)
    sys.exit(1)

if ROOT != EXPECTED_ROOT:
    fail("UNEXPECTED_REPOSITORY")

branch = subprocess.check_output(
    ["git", "-C", str(ROOT), "branch", "--show-current"],
    text=True
).strip()

if (
    branch in ("main", "refactor/r39-architecture")
    or re.fullmatch(r"[A-Za-z0-9._/-]{1,120}", branch) is None
):
    fail("UNSUPPORTED_BRANCH")

if RUNNER.is_symlink() or not RUNNER.is_file():
    fail("INVALID_RUNNER")

raw = RUNNER.read_bytes()

if hashlib.sha256(raw).hexdigest() != EXPECTED_SHA:
    fail("R39_RUNNER_HASH_CHANGED")

source = raw.decode("utf-8")

branch_old = '"$R39_TEST_BRANCH" == "main" ]]'

branch_new = (
    '"$R39_TEST_BRANCH" == "main" || \\\n'
    f'   "$R39_TEST_BRANCH" == "{branch}" ]]'
)

if source.count(branch_old) != 1:
    fail("R39_BRANCH_GUARD_CHANGED")

source = source.replace(branch_old, branch_new, 1)

needle = 'echo "R39_PHP_DB_INTEGRATION=PASS"'

hook = (
    'echo\n'
    'echo "[RUN AUTHENTICATED HTTPS CONTRACT]"\n'
    'bash tests/integration/https_authenticated_stage.sh \\\n'
    '    "$CID" "$CONFIG" "$PHP_IMAGE" \\\n'
    '    || fail "HTTPS_AUTHENTICATED_TESTS_FAILED"\n'
    'echo "R39_PHP_DB_INTEGRATION=PASS"'
)

if source.count(needle) != 1:
    fail("R39_HOOK_CHANGED")

source = source.replace(needle, hook, 1)

fd, temporary = tempfile.mkstemp(
    prefix=".r42-integration-",
    suffix=".sh",
    dir=str(RUNNER.parent)
)

try:
    os.fchmod(fd, 0o600)

    with os.fdopen(fd, "w", encoding="utf-8") as file:
        file.write(source)

    syntax = subprocess.run(
        ["bash", "-n", temporary],
        check=False
    )

    if syntax.returncode:
        fail("BRIDGE_SYNTAX")

    print("ORIGINAL_R39_RUNNER=UNCHANGED", flush=True)
    print("TEMPORARY_BRANCH_ADAPTATION=READY", flush=True)
    print("EPHEMERAL_DB_TESTS=STARTING", flush=True)

    result = subprocess.run(
        ["bash", temporary],
        cwd=ROOT,
        check=False
    )

    if result.returncode:
        fail("INTEGRATION_SUITE_FAILED")

    print("R42_BRIDGE=PASS", flush=True)

finally:
    Path(temporary).unlink(missing_ok=True)
