#!/usr/bin/env bash
set -Eeuo pipefail

ROOT="/home/joaquin/repos/agenda-personal"
BRANCH="test/r45-recurrence-regression"
BASE="bafb29650913fe9848ed9a2452bfbf32e3f3f165"
ORIGINAL="$ROOT/tests/integration/php_tenant_ephemeral.sh"
EXPECTED_SHA="5ae09fd0486b0b9aba35e55499fb486a3b84c562dd92a10b491763335e381254"
TEST="$ROOT/tests/integration/r45_recurrence_regression.php"
TEMP=""

fail() {
    echo "R45_RECURRENCE_INTEGRATION=BLOCKED_$1"
    exit 1
}

cleanup() {
    if [[ -n "$TEMP" && -f "$TEMP" ]]; then
        rm -f -- "$TEMP"
    fi
}
trap cleanup EXIT

cd "$ROOT" || fail "REPOSITORY_MISSING"
[[ "$(git branch --show-current)" == "$BRANCH" ]] || fail "WRONG_BRANCH"
[[ "$(git rev-parse HEAD)" == "$BASE" ]] || fail "UNEXPECTED_BASE"
[[ -f "$TEST" && ! -L "$TEST" ]] || fail "TEST_FILE_MISSING"
[[ -f "$ORIGINAL" && ! -L "$ORIGINAL" ]] || fail "ORIGINAL_RUNNER_MISSING"
[[ "$(sha256sum "$ORIGINAL" | cut -d' ' -f1)" == "$EXPECTED_SHA" ]] || fail "RUNNER_HASH_CHANGED"

sudo -n docker info >/dev/null || fail "DOCKER_UNAVAILABLE"

umask 077
TEMP="$(mktemp "$ROOT/tests/integration/.r45-ephemeral-XXXXXXXX.sh")" || fail "TEMP_CREATION"

python3 -B - "$ORIGINAL" "$TEMP" <<'PY'
from pathlib import Path
import sys

original = Path(sys.argv[1]).read_text(encoding='utf-8')
old_branch = '"$R39_TEST_BRANCH" == "main" ]]'
new_branch = ('"$R39_TEST_BRANCH" == "main" || \\\n'
              '   "$R39_TEST_BRANCH" == "test/r45-recurrence-regression" ]]')
old_hook = ('php tests/integration/php_tenant_repository.php'
            ' && php tests/integration/php_tareas_repository.php')
new_hook = (old_hook
            + ' && R45_EPHEMERAL_PROBE=1'
            + ' php tests/integration/r45_recurrence_regression.php')

if original.count(old_branch) != 1 or original.count(old_hook) != 1:
    raise SystemExit('R45=BLOCKED_ORIGINAL_RUNNER_HOOK_CHANGED')

patched = original.replace(old_branch, new_branch, 1)
patched = patched.replace(old_hook, new_hook, 1)
Path(sys.argv[2]).write_text(patched, encoding='utf-8')
print('ORIGINAL_R39_RUNNER=UNCHANGED', flush=True)
print('TEMPORARY_R45_BRANCH_AND_TEST_HOOK=READY', flush=True)
PY

bash -n "$TEMP" || fail "TEMP_SYNTAX"
bash "$TEMP" || fail "EPHEMERAL_TEST_FAILED"

echo "R45_RECURRENCE_INTEGRATION=PASS_EPHEMERAL"
echo "PRODUCTION_DEPLOY=NO"
