#!/usr/bin/env bash
set -Eeuo pipefail

ROOT="$(
    cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." &&
    pwd -P
)"

fail() {
    printf 'QUALITY_GATE=FAIL\n'
    printf 'REASON=%s\n' "$1"
    exit 1
}

if [[ $# -gt 1 ]]; then
    fail "EXPECTED_--static_--php_OR_--integration"
fi

MODE="${1:---static}"

case "$MODE" in
    --static)
        MODE_LABEL="STATIC"
        ;;
    --php)
        MODE_LABEL="PHP_ISOLATED"
        ;;
    --integration)
        MODE_LABEL="INTEGRATION_EPHEMERAL"
        ;;
    *)
        fail "UNSUPPORTED_MODE"
        ;;
esac

[[ "$ROOT" != "/srv/docker/agenda-personal" ]] ||
    fail "PRODUCTION_DIRECTORY"

[[ -d "$ROOT/tests" ]] ||
    fail "TEST_DIRECTORY_MISSING"

command -v git >/dev/null ||
    fail "GIT_UNAVAILABLE"

command -v bash >/dev/null ||
    fail "BASH_UNAVAILABLE"

command -v python3 >/dev/null ||
    fail "PYTHON_UNAVAILABLE"

REPO_ROOT="$(
    git -C "$ROOT" rev-parse --show-toplevel
)" || fail "NOT_A_GIT_REPOSITORY"

[[ "$REPO_ROOT" == "$ROOT" ]] ||
    fail "UNEXPECTED_REPOSITORY"

echo "=============================================="
echo "AGENDA PERSONAL | QUALITY GATE"
echo "MODE=$MODE_LABEL"
echo "=============================================="

echo
echo "[1] STATIC VALIDATION"

bash_count=0
python_count=0
php_count=0
other_count=0

while IFS= read -r -d '' relative; do
    file="$ROOT/$relative"

    [[ -f "$file" && ! -L "$file" ]] ||
        fail "INVALID_TEST_FILE"

    case "$relative" in
        *.sh)
            if ! bash -n "$file"; then
                fail "BASH_SYNTAX"
            fi

            bash_count=$((bash_count + 1))
            ;;

        *.py)
            if ! python3 -B -c '
import ast
from pathlib import Path
import sys

path = Path(sys.argv[1])
source = path.read_text(encoding="utf-8")
ast.parse(source, filename=str(path))
' "$file"; then
                fail "PYTHON_SYNTAX"
            fi

            python_count=$((python_count + 1))
            ;;

        *.php)
            php_count=$((php_count + 1))
            ;;

        *)
            other_count=$((other_count + 1))
            ;;
    esac

done < <(
    git -C "$ROOT" ls-files \
        --cached --others \
        --exclude-standard \
        -z -- tests
)

[[ "$bash_count" -ge 7 ]] ||
    fail "BASH_INVENTORY_UNEXPECTED"

[[ "$python_count" -ge 2 ]] ||
    fail "PYTHON_INVENTORY_UNEXPECTED"

[[ "$php_count" -ge 17 ]] ||
    fail "PHP_INVENTORY_UNEXPECTED"

echo "BASH_SYNTAX=${bash_count}_PASS"
echo "PYTHON_SYNTAX=${python_count}_PASS"
echo "PHP_FILES_DISCOVERED=$php_count"
echo "OTHER_TEST_FILES=$other_count"

echo
echo "[2] GIT WHITESPACE CHECK"

if ! git -C "$ROOT" diff --check; then
    fail "GIT_WHITESPACE"
fi

echo "GIT_DIFF_CHECK=PASS"

echo
echo "[2A] COMMITTED CHANGE WHITESPACE CHECK"

if [[ "${GITHUB_ACTIONS:-false}" == "true" ]]; then
    [[ -n "${R44_DIFF_BASE:-}" && -n "${R44_DIFF_HEAD:-}" ]] ||
        fail "CI_COMMIT_RANGE_MISSING"
fi

if [[ -n "${R44_DIFF_BASE:-}" || -n "${R44_DIFF_HEAD:-}" ]]; then

    [[ "${R44_DIFF_BASE:-}" =~ ^[0-9a-f]{40}$ ]] ||
        fail "COMMIT_RANGE_BASE_INVALID"

    [[ "${R44_DIFF_HEAD:-}" =~ ^[0-9a-f]{40}$ ]] ||
        fail "COMMIT_RANGE_HEAD_INVALID"

    CURRENT_HEAD="$(git -C "$ROOT" rev-parse HEAD)" ||
        fail "CURRENT_HEAD_UNAVAILABLE"

    [[ "$CURRENT_HEAD" == "$R44_DIFF_HEAD" ]] ||
        fail "COMMIT_RANGE_HEAD_MISMATCH"

    git -C "$ROOT" cat-file -e "${R44_DIFF_BASE}^{commit}" \
        >/dev/null 2>&1 ||
        fail "COMMIT_RANGE_BASE_NOT_FOUND"

    git -C "$ROOT" cat-file -e "${R44_DIFF_HEAD}^{commit}" \
        >/dev/null 2>&1 ||
        fail "COMMIT_RANGE_HEAD_NOT_FOUND"

    git -C "$ROOT" merge-base --is-ancestor \
        "$R44_DIFF_BASE" "$R44_DIFF_HEAD" ||
        fail "COMMIT_RANGE_NOT_ANCESTRAL"

    if ! git -C "$ROOT" diff --check \
        "$R44_DIFF_BASE" "$R44_DIFF_HEAD"; then
        fail "COMMITTED_WHITESPACE_ERROR"
    fi

    echo "GIT_COMMIT_RANGE_CHECK=PASS"

else
    echo "GIT_COMMIT_RANGE_CHECK=SKIPPED_LOCAL"
fi

echo
echo "[2B] PREPUBLICATION SECRET CHECK"

SCANNER="$ROOT/tests/security/scan_tracked_secrets.py"

[[ -f "$SCANNER" && ! -L "$SCANNER" ]] ||
    fail "SECRET_SCANNER_MISSING"

if ! python3 -B "$SCANNER" --self-test; then
    fail "SECRET_SCANNER_SELF_TEST_FAILED"
fi

if ! python3 -B "$SCANNER" --check; then
    fail "SECRET_SCANNER_CHECK_FAILED"
fi

echo "PREPUBLICATION_SECRET_CHECK=PASS"

echo
echo "[3] ISOLATED PHP TEST SUITE"

if [[ "$MODE" == "--php" || "$MODE" == "--integration" ]]; then

    RUNNER="$ROOT/tests/run-php-isolated.sh"

    [[ -f "$RUNNER" && ! -L "$RUNNER" ]] ||
        fail "PHP_RUNNER_INVALID"

    git -C "$ROOT" ls-files         --error-unmatch         tests/run-php-isolated.sh         >/dev/null ||
        fail "PHP_RUNNER_NOT_TRACKED"

    git -C "$ROOT" diff --quiet HEAD --         tests/run-php-isolated.sh ||
        fail "PHP_RUNNER_MODIFIED"

    for flag in         "--network=none"         "--pull=never"         "--read-only"         "--rm"
    do
        grep -Fq -- "$flag" "$RUNNER" ||
            fail "PHP_RUNNER_ISOLATION_CHANGED"
    done

    if ! bash "$RUNNER"; then
        fail "PHP_ISOLATED_SUITE_FAILED"
    fi

    echo "PHP_SUITE=PASS"

else
    echo "PHP_SUITE=SKIPPED_STATIC_MODE"
fi

echo
echo "[3B] HTTPS AND DATABASE INTEGRATION"

if [[ "$MODE" == "--integration" ]]; then

    CURRENT_BRANCH="$(
        git -C "$ROOT" branch --show-current
    )" || fail "BRANCH_QUERY_FAILED"

    if [[ "$CURRENT_BRANCH" == "main" || "$CURRENT_BRANCH" == "refactor/r39-architecture" ]]; then

        if ! bash \
            "$ROOT/tests/integration/https_authenticated_ephemeral.sh"
        then
            fail "INTEGRATION_SUITE_FAILED"
        fi

    elif [[ "$CURRENT_BRANCH" =~ ^[A-Za-z0-9._/-]{1,120}$ ]]; then

        HELPER="$ROOT/tests/integration/r42_authenticated_bridge.py"

        [[ -f "$HELPER" && ! -L "$HELPER" ]] ||
            fail "R42_BRIDGE_MISSING"

        if ! python3 -u -B "$HELPER"; then
            fail "R42_BRIDGE_EXECUTION_FAILED"
        fi

    else
        fail "INTEGRATION_BRANCH_NOT_SUPPORTED"
    fi

    echo
    echo "[3C] R53 COMPLEMENTARY TENANT REGRESSION"

    R53_HELPER="$ROOT/tests/integration/r53_tenant_regression.py"

    [[ -f "$R53_HELPER" && ! -L "$R53_HELPER" ]] ||
        fail "R53_HELPER_INVALID"

    if ! python3 -u -B "$R53_HELPER"; then
        fail "R53_COMPLEMENTARY_REGRESSION_FAILED"
    fi


    echo
    echo "[3D] R53 SECURITY AND RECOVERY REGRESSION"

    R53_SECURITY="$ROOT/tests/integration/r53_security_recovery_regression.py"

    [[ -f "$R53_SECURITY" && ! -L "$R53_SECURITY" ]] ||
        fail "R53_SECURITY_HELPER_INVALID"

    if ! python3 -u -B "$R53_SECURITY"; then
        fail "R53_SECURITY_RECOVERY_REGRESSION_FAILED"
    fi

    echo
    echo "[3E] R54 ADMINISTRATIVE REGRESSION"

    R54_HELPER="$ROOT/tests/integration/r54_admin_users_ephemeral.py"

    [[ -f "$R54_HELPER" && ! -L "$R54_HELPER" ]] || \
        fail "R54_ADMIN_HELPER_INVALID"

    if ! python3 -u -B "$R54_HELPER"; then
        fail "R54_ADMIN_REGRESSION_FAILED"
    fi

    echo
    echo "[3F] R54 ACCOUNT SELF-SERVICE REGRESSION"
    if ! python3 -u -B "$ROOT/tests/integration/r54_account_ephemeral.py"; then
        fail "R54_ACCOUNT_REGRESSION_FAILED"
    fi

    echo
    echo "[3G] R54 LEGAL REGISTRATION REGRESSION"
    if ! python3 -u -B "$ROOT/tests/integration/r54_legal_ephemeral.py"; then
        fail "R54_LEGAL_REGRESSION_FAILED"
    fi

    echo
    echo "[3H] R54 PASSWORD RECOVERY REGRESSION"
    for suite in r54_recovery_ephemeral.py r54_recovery_race_ephemeral.py r54_recovery_web_ephemeral.py; do
        if ! python3 -u -B "$ROOT/tests/integration/$suite"; then
            fail "R54_RECOVERY_REGRESSION_FAILED"
        fi
    done

    echo
    echo "[3I] R54 PERSONAL DATA EXPORT REGRESSION"
    for suite in r54_personal_export_ephemeral.py r54_personal_export_stress_ephemeral.py r54_personal_export_web_ephemeral.py; do
        if ! python3 -u -B "$ROOT/tests/integration/$suite"; then
            fail "R54_PERSONAL_EXPORT_REGRESSION_FAILED"
        fi
    done

    echo "INTEGRATION_SUITE=PASS"

else
    echo "INTEGRATION_SUITE=SKIPPED"
fi

echo
echo "[4] EXECUTION BOUNDARIES"

if [[ "$MODE" == "--php" || "$MODE" == "--integration" ]]; then
    echo "PHP_LINT=EXECUTED_IN_DOCKER"
    echo "DOCKER_OPERATIONS=ISOLATED_TEST_ONLY"
else
    echo "PHP_LINT=NOT_EXECUTED"
    echo "DOCKER_OPERATIONS=NO"
fi

echo "HISTORICAL_R39_GUARDS=NOT_EXECUTED"
if [[ "$MODE" == "--integration" ]]; then
    echo "DATABASE_OPERATIONS=EPHEMERAL_ONLY"
else
    echo "DATABASE_OPERATIONS=NO"
fi
echo "PRODUCTION_DEPLOY=NO"
echo "GITHUB_PUSH=NO"

echo

if [[ "$MODE" == "--integration" ]]; then
    echo "QUALITY_GATE=PASS_INTEGRATION_EPHEMERAL"
elif [[ "$MODE" == "--php" ]]; then
    echo "QUALITY_GATE=PASS_PHP_ISOLATED"
else
    echo "QUALITY_GATE=PASS_STATIC"
fi

echo "=============================================="
