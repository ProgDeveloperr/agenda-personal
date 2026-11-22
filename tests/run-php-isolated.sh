#!/usr/bin/env bash
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd -P)"

if [[ "$ROOT" == "/srv/docker/agenda-personal" ]]; then
    echo "BLOCKED=PRODUCTION_DIRECTORY"
    exit 1
fi

if [[ ! -f "$ROOT/app/mfa_totp.php" ]] \
   || [[ ! -f "$ROOT/app/registro_rate_limit.php" ]]; then
    echo "BLOCKED=EXPECTED_SOURCE_MISSING"
    exit 1
fi

IMAGE="$(sudo docker inspect --type container \
    --format '{{.Image}}' agenda-personal-web 2>/dev/null)" \
    || {
        echo "BLOCKED=LOCAL_PHP_IMAGE_UNAVAILABLE"
        exit 1
    }

if [[ -z "$IMAGE" ]]; then
    echo "BLOCKED=EMPTY_IMAGE_ID"
    exit 1
fi

sudo docker image inspect "$IMAGE" >/dev/null

echo "R39_PHP_RUNNER=START"
echo "NETWORK=DISABLED"
echo "SOURCE_MOUNT=READ_ONLY"
echo "IMAGE_PULL=DISABLED"

sudo docker run \
    --rm \
    --pull=never \
    --network=none \
    --read-only \
    --user="$(id -u):$(id -g)" \
    --cap-drop=ALL \
    --security-opt=no-new-privileges \
    --pids-limit=64 \
    --memory=256m \
    --cpus=1 \
    --mount "type=bind,source=$ROOT,target=/work,readonly" \
    --workdir /work \
    --entrypoint sh \
    "$IMAGE" \
    -ec '
        set -eu

        test -r app/mfa_totp.php
        test -r app/registro_rate_limit.php
        test -r tests/characterization/totp_rfc6238.php
        test -r tests/characterization/registration_buckets.php

        echo
        echo "[PHP RUNTIME]"
        php -v | head -n 1

        echo
        echo "[PHP SYNTAX]"

        count=$(find app public tests \
            -type f -name "*.php" | wc -l)

        test "$count" -ge 46

        find app public tests \
            -type f -name "*.php" -print0 \
            | xargs -0 -r -n 1 php -l >/dev/null

        echo "PHP_LINT=PASS"
        echo "PHP_FILES_CHECKED=$count"

        echo
        echo "[TOTP CHARACTERIZATION]"
        php tests/characterization/totp_rfc6238.php

        echo
        echo "[REGISTRATION CHARACTERIZATION]"
        php tests/characterization/registration_buckets.php

        echo
        echo
        echo "[MATERIAS BUSINESS POLICY]"
        php tests/characterization/materias_deletion_policy.php

        echo
        echo "[TAREAS DELETION POLICY]"
        php tests/characterization/tareas_deletion_policy.php

        echo "R39_PHP_TEST_SUITE=PASS"
    '
