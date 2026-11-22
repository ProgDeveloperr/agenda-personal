#!/usr/bin/env bash
set -Eeuo pipefail

ROOT="$(
    cd "$(dirname "${BASH_SOURCE[0]}")/../.." &&
    pwd -P
)"

cd "$ROOT"

ORIGINAL='tests/integration/php_tenant_ephemeral.sh'
EXPECTED_SHA='2a9949fd64e38adb69e6f4d18c61dbb89ff93099c6791c3d2751dd567c14a7d1'

actual="$(sha256sum "$ORIGINAL" | awk '{print $1}')"

[[ "$actual" == "$EXPECTED_SHA" ]] || {
    echo 'H2C3=BLOCKED_DB_RUNNER_CHANGED'
    exit 1
}

BRIDGE="$(
    mktemp "$ROOT/tests/integration/.r39-h2c3-bridge-XXXXXXXX.sh"
)"

cleanup() {
    rm -f -- "$BRIDGE"
}

trap cleanup EXIT

python3 -B - "$ORIGINAL" "$BRIDGE" <<'PY'
from pathlib import Path
import sys

original = Path(sys.argv[1]).read_text(encoding='utf-8')

needle = 'echo "R39_PHP_DB_INTEGRATION=PASS"'

if original.count(needle) != 1:
    raise SystemExit('BLOCKED=DB_RUNNER_HOOK_CHANGED')

hook = '''echo
 echo "[RUN AUTHENTICATED HTTPS CONTRACT]"
 bash tests/integration/https_authenticated_stage.sh \
     "$CID" "$CONFIG" "$PHP_IMAGE" \
     || fail "HTTPS_AUTHENTICATED_TESTS_FAILED"
 echo "R39_PHP_DB_INTEGRATION=PASS"'''

patched = original.replace(needle, hook, 1)

Path(sys.argv[2]).write_text(
    patched,
    encoding='utf-8'
)

print('EXISTING_DB_BOOTSTRAP=REUSED_UNCHANGED')
print('EPHEMERAL_RUNNER=IN_MEMORY_COMPATIBILITY_BRIDGE')
print('HTTP_HOOK=AFTER_EXISTING_INTEGRATION_TESTS')
PY

bash -n "$BRIDGE"
bash "$BRIDGE"
