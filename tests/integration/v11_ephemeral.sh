#!/usr/bin/env bash
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)"
DB="agenda_r39_staging"
CID=""

fail() {
    echo "R39_SQL_INTEGRATION=FAIL"
    echo "REASON=$1"
    exit 1
}

cleanup() {
    if [[ -n "$CID" ]]; then
        if sudo -n docker container inspect "$CID" \
            >/dev/null 2>&1; then
            if sudo -n docker rm -f "$CID" >/dev/null; then
                echo "TEMP_CONTAINER_CLEANUP=PASS"
            else
                echo "TEMP_CONTAINER_CLEANUP=FAILED"
            fi
        fi
    fi
}

trap cleanup EXIT

cd "$ROOT" || fail "REPOSITORY_MISSING"

[[ "$ROOT" != "/srv/docker/agenda-personal" ]] \
    || fail "PRODUCTION_PATH"

R39_TEST_BRANCH="$(git branch --show-current)"
[[ "$R39_TEST_BRANCH" == "refactor/r39-architecture" || \
   "$R39_TEST_BRANCH" == "main" ]] \
    || fail "WRONG_BRANCH"

for f in \
    database/schema.sql \
    database/migrations/011_registro_invitaciones.sql \
    database/migrations/012_finalizar_registro_v11.sql \
    database/migrations/013_admin_mfa_storage.sql \
    database/migrations/014_r36j2_notificaciones_exclusiones.sql \
    tests/fixtures/r39_v11_synthetic.sql
do
    [[ -f "$f" && ! -L "$f" ]] \
        || fail "SQL_INPUT_MISSING"
done

AVAILABLE_KIB="$(
    awk '/^MemAvailable:/ {print $2}' /proc/meminfo
)"

[[ "$AVAILABLE_KIB" -ge 1572864 ]] \
    || fail "INSUFFICIENT_AVAILABLE_RAM"

IMAGE="$(sudo -n docker inspect \
    --type container \
    --format '{{.Image}}' mariadb-laboratorio)" \
    || fail "LOCAL_IMAGE_NOT_FOUND"

[[ -n "$IMAGE" ]] || fail "EMPTY_IMAGE_ID"

sudo -n docker image inspect "$IMAGE" >/dev/null \
    || fail "LOCAL_IMAGE_MISSING"

echo "SQL_TEST_MODE=EPHEMERAL"
echo "NETWORK=NONE"
echo "IMAGE_PULL=DISABLED"
echo "PERSISTENT_VOLUMES=NONE"

CID="$(sudo -n docker run \
    --detach \
    --rm \
    --pull=never \
    --name "r39-integration-$(id -u)-$$" \
    --label "jgg3360.r39=ephemeral-integration" \
    --network=none \
    --memory=768m \
    --memory-swap=768m \
    --cpus=1 \
    --pids-limit=128 \
    --security-opt=no-new-privileges \
    --tmpfs /var/lib/mysql:rw,size=512m,mode=1777 \
    --tmpfs /run/mysqld:rw,size=16m,mode=1777 \
    --tmpfs /tmp:rw,size=64m,mode=1777 \
    --env MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1 \
    "$IMAGE")" || fail "CONTAINER_START_FAILED"

[[ "$(sudo -n docker inspect \
    --format '{{.HostConfig.NetworkMode}}' "$CID")" == "none" ]] \
    || fail "NETWORK_ISOLATION_FAILED"

ready=0

for attempt in $(seq 1 90); do
    running="$(sudo -n docker inspect \
        --format '{{.State.Running}}' "$CID" \
        2>/dev/null || true)"

    [[ "$running" == "true" ]] \
        || fail "TEMP_DATABASE_STOPPED"

    process="$(sudo -n docker exec "$CID" \
        cat /proc/1/comm 2>/dev/null \
        | tr -d '\r\n' || true)"

    if [[ "$process" == "mariadbd" \
       || "$process" == "mysqld" ]]; then
        if sudo -n docker exec "$CID" \
            mariadb --no-defaults --skip-ssl \
            --protocol=socket -uroot \
            -e 'SELECT 1' >/dev/null 2>&1; then
            ready=1
            break
        fi
    fi

    sleep 2
done

[[ "$ready" -eq 1 ]] \
    || fail "FINAL_MARIADB_NOT_READY"

echo "FINAL_MARIADB_READY=PASS"

dbsql() {
    sudo -n docker exec -i "$CID" \
        mariadb --no-defaults --skip-ssl \
        --protocol=socket -uroot "$@"
}

query() {
    sudo -n docker exec "$CID" \
        mariadb --no-defaults --skip-ssl \
        --protocol=socket -uroot \
        --batch --skip-column-names \
        "$DB" -e "$1"
}

assert_equal() {
    local actual="$1"
    local expected="$2"
    local label="$3"

    if [[ "$actual" != "$expected" ]]; then
        echo "${label}_ACTUAL=$actual"
        fail "${label}_MISMATCH"
    fi

    echo "${label}=PASS"
}

echo
echo "[SCHEMA BOOTSTRAP]"

sed 's/`agenda_personal`/`agenda_r39_staging`/g' \
    database/schema.sql | dbsql \
    || fail "V10_IMPORT_FAILED"

assert_equal \
    "$(query "SELECT valor FROM configuracion
        WHERE clave='schema_version'")" \
    "10" "V10_VERSION"

for migration in \
    011_registro_invitaciones.sql \
    012_finalizar_registro_v11.sql \
    013_admin_mfa_storage.sql \
    014_r36j2_notificaciones_exclusiones.sql
do
    dbsql "$DB" \
        < "database/migrations/$migration" \
        || fail "MIGRATION_FAILED_$migration"
done

assert_equal \
    "$(query "SELECT valor FROM configuracion
        WHERE clave='schema_version'")" \
    "11" "V11_VERSION"

assert_equal \
    "$(query "SELECT COUNT(*)
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA='$DB'
        AND TABLE_TYPE='BASE TABLE'")" \
    "14" "V11_TABLES"

assert_equal \
    "$(query "SELECT COUNT(*)
        FROM information_schema.REFERENTIAL_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA='$DB'")" \
    "21" "V11_FOREIGN_KEYS"

echo
echo "[SYNTHETIC DATA]"

dbsql "$DB" \
    < tests/fixtures/r39_v11_synthetic.sql \
    || fail "FIXTURE_IMPORT_FAILED"

assert_equal \
    "$(query 'SELECT COUNT(*) FROM usuarios')" \
    "2" "TWO_USERS"

assert_equal \
    "$(query 'SELECT COUNT(*) FROM materias')" \
    "2" "TWO_SUBJECTS"

assert_equal \
    "$(query 'SELECT COUNT(*) FROM tareas')" \
    "2" "TWO_TASKS"

echo
echo "[OWNER FILTERS]"

assert_equal \
    "$(query 'SELECT COUNT(*) FROM tareas
        WHERE user_id=91001')" \
    "1" "USER_A_TASKS"

assert_equal \
    "$(query 'SELECT COUNT(*) FROM tareas
        WHERE user_id=91002')" \
    "1" "USER_B_TASKS"

assert_equal \
    "$(query 'SELECT COUNT(*) FROM tareas
        WHERE user_id=91001 AND id=93002')" \
    "0" "USER_A_CANNOT_SELECT_B_WITH_OWNER_FILTER"

assert_equal \
    "$(query 'SELECT COUNT(*) FROM tareas
        WHERE user_id=91002 AND id=93001')" \
    "0" "USER_B_CANNOT_SELECT_A_WITH_OWNER_FILTER"

echo
echo "[DATABASE CONSTRAINTS]"

# El mismo codigo es valido para usuarios distintos;
# la fixture ya demostro que ambos INSERT funcionaron.

if printf '%s\n' \
    "INSERT INTO materias
     (user_id,nombre,codigo)
     VALUES (91001,'Duplicada R39','R39-DEMO');" \
    | dbsql "$DB" >/dev/null 2>&1; then
    fail "SAME_USER_DUPLICATE_ACCEPTED"
fi

echo "UNIQUE_PER_USER=PASS"

if printf '%s\n' \
    "INSERT INTO materias
     (user_id,nombre,codigo)
     VALUES (999999,'Huerfana R39','R39-ORPHAN');" \
    | dbsql "$DB" >/dev/null 2>&1; then
    fail "INVALID_USER_FK_ACCEPTED"
fi

echo "INVALID_OWNER_FK_REJECTED=PASS"

assert_equal \
    "$(query 'SELECT COUNT(*) FROM materias')" \
    "2" "SUBJECT_COUNT_UNCHANGED"

echo
echo "R39_SQL_INTEGRATION=PASS"

sudo -n docker rm -f "$CID" >/dev/null \
    || fail "CONTAINER_REMOVAL_FAILED"

CID=""

echo "TEMP_CONTAINER_REMOVED=YES"
echo "EPHEMERAL_DATABASE_DESTROYED=YES"
