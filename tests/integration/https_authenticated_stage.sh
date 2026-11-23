#!/usr/bin/env bash
set -Eeuo pipefail

[[ $# -eq 3 ]] || {
    echo 'H2C3_STAGE=BAD_ARGS'
    exit 1
}

CID="$1"
CONFIG="$2"
PHP_IMAGE="$3"

ROOT="$(
    cd "$(dirname "${BASH_SOURCE[0]}")/../.." &&
    pwd -P
)"

[[ "$CID" =~ ^[a-f0-9]{64}$ ]] || {
    echo 'H2C3_STAGE=INVALID_DB_CID'
    exit 1
}

[[ -f "$CONFIG" && ! -L "$CONFIG" ]] || {
    echo 'H2C3_STAGE=CONFIG_INVALID'
    exit 1
}

[[ "$ROOT" == "/home/joaquin/repos/agenda-personal" ]] || {
    echo 'H2C3_STAGE=WRONG_REPO'
    exit 1
}

[[ -r /dev/shm && -w /dev/shm ]] || {
    echo 'H2C3_STAGE=SHM_UNAVAILABLE'
    exit 1
}

! grep -q '^AGENDA_PUBLIC_HOST=' "$CONFIG" || {
    echo 'H2C3_STAGE=DUPLICATE_HOST_CONFIG'
    exit 1
}

TMPDIR="$(mktemp -d /dev/shm/r39-h2c3.XXXXXXXX)"
chmod 700 "$TMPDIR"

CONFIG_HTTPS="$TMPDIR/agenda.env"
CID_FILE="$TMPDIR/php.cid"

cleanup() {
    if [[ -s "$CID_FILE" ]]; then
        local id
        id="$(sudo -n cat -- "$CID_FILE")"

        if [[ "$id" =~ ^[a-f0-9]{64}$ ]]; then
            sudo -n docker rm -f "$id" \
                >/dev/null 2>&1 || true
        fi
    fi

    rm -f -- "$CONFIG_HTTPS" "$CID_FILE"
    rmdir -- "$TMPDIR" 2>/dev/null || true
}

trap cleanup EXIT

umask 077

cat -- "$CONFIG" > "$CONFIG_HTTPS"
printf '\nAGENDA_PUBLIC_HOST=r39.test.invalid\n' \
    >> "$CONFIG_HTTPS"
MFA_KEY="$(python3 -B -c 'import secrets; print(secrets.token_hex(32))')"
[[ "$MFA_KEY" =~ ^[0-9a-f]{64}$ ]] || {
    echo 'H2E1=INVALID_SYNTHETIC_MFA_KEY'
    exit 1
}
printf 'AGENDA_MFA_KEY_HEX=%s\n' "$MFA_KEY" >> "$CONFIG_HTTPS"
unset MFA_KEY
chmod 600 "$CONFIG_HTTPS"

OWNER="$(stat -c '%u:%g' "$ROOT")"

[[ "$OWNER" == '1000:1000' ]] || {
    echo 'H2C3_STAGE=OWNER_CHANGED'
    exit 1
}

echo '[R39 AUTHENTICATED HTTPS STAGE]'
echo 'NETWORK=EPHEMERAL_DB_NAMESPACE_WITH_NO_EXTERNAL_NETWORK'
echo 'HOST_PORTS_PUBLISHED=NONE'
echo 'PRIVATE_CONFIG=TEMPORARY_SYNTHETIC_ONLY'

sudo -n docker run \
    --rm \
    --pull=never \
    --cidfile "$CID_FILE" \
    --network "container:$CID" \
    --read-only \
    --cap-drop=ALL \
    --security-opt=no-new-privileges \
    --pids-limit=96 \
    --memory=256m \
    --user "$OWNER" \
    --tmpfs /tmp:rw,nosuid,nodev,size=64m,mode=1777 \
    --mount "type=bind,source=$ROOT,target=/var/www,readonly" \
    --mount "type=bind,source=$CONFIG_HTTPS,target=/run/agenda/agenda.env,readonly" \
    --workdir /var/www \
    --entrypoint sh \
    "$PHP_IMAGE" \
    -ec '
        set -eu
        umask 077

        test -r /var/www/app/auth.php
        test -r /var/www/tests/integration/https_auth_seed.php
        test ! -e /tmp/r39-h2c3-accounts.json

        mkdir -p /tmp/r39-sessions
        chmod 700 /tmp/r39-sessions

        php /var/www/tests/integration/https_auth_seed.php

        if ! openssl req \
            -x509 \
            -newkey rsa:2048 \
            -nodes \
            -keyout /tmp/r39-key.pem \
            -out /tmp/r39-cert.pem \
            -days 1 \
            -subj "/CN=r39.test.invalid" \
            -addext "subjectAltName=DNS:r39.test.invalid" \
            >/tmp/r39-openssl.log 2>&1
        then
            echo "TLS_CERT_GENERATION=FAILED"
            exit 1
        fi

        chmod 600 /tmp/r39-key.pem

        server_pid=""
        proxy_pid=""

        cleanup_processes() {
            if [ -n "$proxy_pid" ]; then
                kill "$proxy_pid" 2>/dev/null || true
                wait "$proxy_pid" 2>/dev/null || true
            fi

            if [ -n "$server_pid" ]; then
                kill "$server_pid" 2>/dev/null || true
                wait "$server_pid" 2>/dev/null || true
            fi
        }

        trap cleanup_processes EXIT

        php \
            -d session.save_path=/tmp/r39-sessions \
            -d display_errors=0 \
            -d log_errors=1 \
            -S 127.0.0.1:18881 \
            -t /var/www/public \
            >/tmp/r39-php.log 2>&1 &

        server_pid=$!

        php \
            /var/www/tests/integration/https_session_proxy.php \
            >/tmp/r39-tls.log 2>&1 &

        proxy_pid=$!

        ready=0
        attempts=0

        while [ "$attempts" -lt 50 ]; do
            if php -r '\''
                foreach ([18881, 18443] as $port) {
                    $s = @fsockopen(
                        "127.0.0.1",
                        $port,
                        $e,
                        $d,
                        0.2
                    );

                    if ($s === false) {
                        exit(1);
                    }

                    fclose($s);
                }
            '\''; then
                ready=1
                break
            fi

            attempts=$((attempts + 1))
            sleep 0.2
        done

        if [ "$ready" -ne 1 ]; then
            echo "HTTPS_AUTH_SERVER_STARTUP=FAILED"
            echo "[SANITIZED SERVER LOG]"
            tail -n 20 /tmp/r39-php.log
            tail -n 20 /tmp/r39-tls.log
            exit 1
        fi

        echo "HTTPS_AUTH_SERVER=READY"
        echo "TLS_CERTIFICATE=EPHEMERAL"

        if ! php \
            /var/www/tests/integration/https_auth_probe.php
        then
            echo "HTTPS_AUTH_CLIENT=FAILED"
            echo "[SERVER LOG - NO POST BODIES]"
            tail -n 35 /tmp/r39-php.log
            echo "[TLS LOG]"
            tail -n 20 /tmp/r39-tls.log
            exit 1
        fi

        echo "[R39 MFA TRUE CONCURRENCY]"
        php -d session.save_path=/tmp/r39-sessions \
            /var/www/tests/integration/mfa_concurrency.php
    '

echo 'H2C3_STAGE=PASS'
