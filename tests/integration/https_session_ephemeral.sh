#!/usr/bin/env bash
set -Eeuo pipefail

ROOT="$(
    cd "$(dirname "${BASH_SOURCE[0]}")/../.." &&
    pwd -P
)"

cd "$ROOT"

test -r tests/integration/https_session_proxy.php
test -r tests/integration/https_session_probe.php

sudo -n docker info >/dev/null

IMAGE="$(
    sudo -n docker inspect \
        --format '{{.Image}}' agenda-personal-web
)"

test -n "$IMAGE"
sudo -n docker image inspect "$IMAGE" >/dev/null

OWNER="$(stat -c '%u:%g' "$ROOT")"
test "$OWNER" = "1000:1000"

TEMP_DIR="$(mktemp -d)"
CID_FILE="$TEMP_DIR/cid"

cleanup() {
    if [[ -s "$CID_FILE" ]]; then
        CID="$(cat "$CID_FILE")"

        if [[ "$CID" =~ ^[a-f0-9]{64}$ ]]; then
            sudo -n docker rm -f "$CID" \
                >/dev/null 2>&1 || true
        fi
    fi

    rm -f -- "$CID_FILE"
    rmdir -- "$TEMP_DIR" 2>/dev/null || true
}

trap cleanup EXIT

sudo -n docker run \
    --rm \
    --pull=never \
    --cidfile "$CID_FILE" \
    --network=none \
    --read-only \
    --cap-drop=ALL \
    --security-opt no-new-privileges \
    --pids-limit=96 \
    --memory=256m \
    --user "$OWNER" \
    --tmpfs /tmp:rw,nosuid,nodev,size=64m,mode=1777 \
    --tmpfs /run/agenda:rw,nosuid,nodev,size=1m,mode=1777 \
    --mount "type=bind,source=$ROOT,target=/var/www,readonly" \
    --workdir /var/www \
    --entrypoint sh \
    "$IMAGE" \
    -ec '
        set -eu
        umask 077

        test -r /var/www/app/auth.php
        test -r /var/www/public/login.php
        test ! -e /run/agenda/agenda.env

        php -r '\''
            if (
                !extension_loaded("openssl")
                || !extension_loaded("curl")
            ) {
                exit(1);
            }
        '\''

        mkdir -p /tmp/r39-sessions
        chmod 700 /tmp/r39-sessions

        printf "AGENDA_PUBLIC_HOST=r39.test.invalid\n" \
            > /run/agenda/agenda.env

        chmod 600 /run/agenda/agenda.env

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
            echo "CERTIFICATE_GENERATION=FAILED"
            exit 1
        fi

        chmod 600 /tmp/r39-key.pem

        echo "TEST_CERTIFICATE=GENERATED"
        echo "PRIVATE_CONFIG=SYNTHETIC_HOST_ONLY"
        echo "DATABASE_CONFIG=ABSENT"
        echo "SOURCE_MOUNT=READ_ONLY"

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
                        $errno,
                        $errstr,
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
            echo "HTTPS_SERVER_STARTUP=FAILED"
            echo "[PHP SERVER LOG]"
            tail -n 25 /tmp/r39-php.log
            echo "[TLS PROXY LOG]"
            tail -n 25 /tmp/r39-tls.log
            exit 1
        fi

        echo "HTTPS_SERVER=READY"
        echo "TLS_BIND=CONTAINER_LOOPBACK_ONLY"
        echo "DOCKER_NETWORK=NONE"
        echo "HOST_PORTS_PUBLISHED=NONE"

        if ! php \
            /var/www/tests/integration/https_session_probe.php
        then
            echo "HTTPS_CLIENT=FAILED"
            echo "[PHP SERVER LOG]"
            tail -n 35 /tmp/r39-php.log
            echo "[TLS PROXY LOG]"
            tail -n 35 /tmp/r39-tls.log
            exit 1
        fi
    '
