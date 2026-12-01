#!/usr/bin/env bash
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)"
DB="agenda_r39_staging"
CID=""
TEMP_DIR=""

fail() {
    echo "R39_PHP_DB_INTEGRATION=FAIL"
    echo "REASON=$1"
    exit 1
}

cleanup() {
    if [[ -n "$CID" ]]; then
        if sudo -n docker container inspect "$CID" \
            >/dev/null 2>&1; then
            if sudo -n docker rm -f "$CID" >/dev/null; then
                echo "TEMP_DB_CLEANUP=PASS"
            else
                echo "TEMP_DB_CLEANUP=FAILED"
            fi
        fi
    fi

    if [[ -n "$TEMP_DIR" \
        && "$TEMP_DIR" == /tmp/r39-phpdb.* \
        && -d "$TEMP_DIR" ]]; then
        rm -rf -- "$TEMP_DIR"
    fi
}

trap cleanup EXIT

cd "$ROOT" || fail "REPOSITORY_NOT_FOUND"

[[ "$ROOT" != "/srv/docker/agenda-personal" ]] \
    || fail "PRODUCTION_DIRECTORY"

R39_TEST_BRANCH="$(git branch --show-current)"
[[ "$R39_TEST_BRANCH" == "refactor/r39-architecture" || \
   "$R39_TEST_BRANCH" == "main" ]] \
    || fail "WRONG_BRANCH"

for file in \
    database/schema.sql \
    database/migrations/011_registro_invitaciones.sql \
    database/migrations/012_finalizar_registro_v11.sql \
    database/migrations/013_admin_mfa_storage.sql \
    database/migrations/014_r36j2_notificaciones_exclusiones.sql \
    database/migrations/015_auth_version.sql \
    tests/fixtures/r39_v11_synthetic.sql \
    tests/integration/php_tenant_repository.php
do
    [[ -f "$file" && ! -L "$file" ]] \
        || fail "INPUT_FILE_MISSING"
done

AVAILABLE_KIB="$(
    awk '/^MemAvailable:/ {print $2}' /proc/meminfo
)"

[[ "$AVAILABLE_KIB" -ge 1572864 ]] \
    || fail "INSUFFICIENT_AVAILABLE_RAM"

DB_IMAGE="$(sudo -n docker inspect \
    --type container \
    --format '{{.Image}}' mariadb-laboratorio)" \
    || fail "DB_IMAGE_MISSING"

PHP_IMAGE="$(sudo -n docker inspect \
    --type container \
    --format '{{.Image}}' agenda-personal-web)" \
    || fail "PHP_IMAGE_MISSING"

[[ -n "$DB_IMAGE" && -n "$PHP_IMAGE" ]] \
    || fail "EMPTY_IMAGE_ID"

sudo -n docker image inspect "$DB_IMAGE" >/dev/null \
    || fail "DB_IMAGE_NOT_LOCAL"

sudo -n docker image inspect "$PHP_IMAGE" >/dev/null \
    || fail "PHP_IMAGE_NOT_LOCAL"

echo "LOCAL_IMAGES=PASS"
echo "IMAGE_PULL=DISABLED"
echo "PRODUCTION_NETWORK_ACCESS=NONE"

# Validacion del runtime PHP antes de iniciar MariaDB.
sudo -n docker run \
    --rm \
    --pull=never \
    --network=none \
    --read-only \
    --user="$(id -u):$(id -g)" \
    --cap-drop=ALL \
    --security-opt=no-new-privileges \
    --entrypoint php \
    "$PHP_IMAGE" \
    -r 'exit(extension_loaded("pdo_mysql") ? 0 : 1);' \
    || fail "PDO_MYSQL_EXTENSION_MISSING"

echo "PDO_MYSQL_EXTENSION=PASS"

umask 077
TEMP_DIR="$(mktemp -d -t r39-phpdb.XXXXXXXX)" \
    || fail "TEMP_DIRECTORY_FAILED"

PASSWORD="$(python3 -c \
    'import secrets; print(secrets.token_hex(32))')"

CONFIG="$TEMP_DIR/agenda.env"

printf '%s\n' \
    'DB_HOST=127.0.0.1' \
    'DB_PORT=3306' \
    "DB_NAME=$DB" \
    'DB_USER=r39_test_app' \
    "DB_PASSWORD=$PASSWORD" \
    > "$CONFIG"

chmod 600 "$CONFIG"

echo "EPHEMERAL_CONFIGURATION=CREATED"
echo "REAL_CREDENTIALS_USED=NO"

CID="$(sudo -n docker run \
    --detach \
    --rm \
    --pull=never \
    --name "r39-phpdb-$(id -u)-$$" \
    --label "jgg3360.r39=php-db-integration" \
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
    "$DB_IMAGE")" || fail "TEMP_DB_START_FAILED"

[[ -n "$CID" ]] || fail "EMPTY_CONTAINER_ID"

[[ "$(sudo -n docker inspect \
    --format '{{.HostConfig.NetworkMode}}' "$CID")" == "none" ]] \
    || fail "DATABASE_NETWORK_NOT_ISOLATED"

echo "TEMP_DB_CREATED=YES"
echo "DATABASE_NETWORK=NONE"
echo "PERSISTENT_DB_VOLUMES=NONE"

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
    || fail "FINAL_DB_NOT_READY"

echo "FINAL_MARIADB_READY=PASS"

dbsql() {
    sudo -n docker exec -i "$CID" \
        mariadb --no-defaults --skip-ssl \
        --protocol=socket -uroot "$@"
}

echo
echo "[SCHEMA BOOTSTRAP]"

sed 's/`agenda_personal`/`agenda_r39_staging`/g' \
    database/schema.sql | dbsql \
    || fail "BASE_SCHEMA_FAILED"

for migration in \
    011_registro_invitaciones.sql \
    012_finalizar_registro_v11.sql \
    013_admin_mfa_storage.sql \
    014_r36j2_notificaciones_exclusiones.sql
do
    dbsql "$DB" < "database/migrations/$migration" \
        || fail "MIGRATION_FAILED"
done

dbsql "$DB" < tests/fixtures/r39_v11_synthetic.sql \
    || fail "SYNTHETIC_FIXTURE_FAILED"

VERSION="$(sudo -n docker exec "$CID" \
    mariadb --no-defaults --skip-ssl \
    --protocol=socket -uroot \
    --batch --skip-column-names "$DB" \
    -e "SELECT valor FROM configuracion
        WHERE clave='schema_version'")" \
    || fail "VERSION_QUERY_FAILED"

[[ "$VERSION" == "11" ]] \
    || fail "WRONG_SCHEMA_VERSION"

echo "V11_SCHEMA=PASS"
echo "SYNTHETIC_FIXTURE=PASS"
echo
echo "[AUTH VERSION MIGRATION]"
dbsql "$DB" < database/migrations/015_auth_version.sql || fail "AUTH_VERSION_MIGRATION_FAILED"
echo "AUTH_VERSION_MIGRATION=PASS"


echo
echo "[CREATE ISOLATED TEST ACCOUNT]"

printf "%s\n" \
    "CREATE USER 'r39_test_app'@'%' IDENTIFIED BY '$PASSWORD';" \
    "GRANT SELECT,INSERT,UPDATE,DELETE ON \`$DB\`.* TO 'r39_test_app'@'%';" \
    | dbsql "$DB" >/dev/null \
    || fail "TEMP_DB_USER_CREATION_FAILED"

echo "TEMP_DB_ACCOUNT=CREATED"
echo "TEST_DB_ONLY_GRANTS=YES"

echo
echo "[RUN REAL PHP REPOSITORIES]"

sudo -n docker run \
    --rm \
    --pull=never \
    --network "container:$CID" \
    --read-only \
    --user="$(id -u):$(id -g)" \
    --cap-drop=ALL \
    --security-opt=no-new-privileges \
    --pids-limit=64 \
    --memory=256m \
    --cpus=1 \
    --mount "type=bind,source=$ROOT,target=/work,readonly" \
    --mount "type=bind,source=$CONFIG,target=/run/agenda/agenda.env,readonly" \
    --workdir /work \
    --entrypoint sh \
    "$PHP_IMAGE" \
    -ec 'php tests/integration/php_tenant_repository.php && php tests/integration/php_tareas_repository.php && php tests/integration/r53_auth_version_persistence.php' \
    || fail "PHP_REPOSITORY_TESTS_FAILED"

echo
echo "R39_PHP_DB_INTEGRATION=PASS"

sudo -n docker rm -f "$CID" >/dev/null \
    || fail "TEMP_DB_REMOVAL_FAILED"

CID=""

echo "TEMP_DATABASE_REMOVED=YES"
