<?php
declare(strict_types=1);

/*
 * R39 - Pruebas de caracterización TOTP.
 * Vectores públicos RFC 6238, sin secretos reales.
 * No utiliza DB, sesiones ni recursos de producción.
 */

require_once dirname(__DIR__, 2) . '/app/mfa_totp.php';

function checkR39(bool $condition, string $name): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$name}\n");
        exit(1);
    }

    echo "PASS: {$name}\n";
}

$raw = '12345678901234567890';
$encoded = agendaTotpBase32Encode($raw);

checkR39(
    agendaTotpBase32Decode($encoded) === $raw,
    'BASE32_ROUNDTRIP'
);

checkR39(
    agendaTotpCode($encoded, 1, 8) === '94287082',
    'RFC6238_SHA1_VECTOR_T59'
);

checkR39(
    agendaTotpCode($encoded, 1, 6) === '287082',
    'TOTP_SIX_DIGITS'
);

checkR39(
    agendaTotpVerify($encoded, '287082', 59) === 1,
    'TOTP_VALID_CODE'
);

checkR39(
    agendaTotpVerify($encoded, '287082', 59, 1) === null,
    'TOTP_REPLAY_REJECTED'
);

checkR39(
    agendaTotpVerify($encoded, 'invalid', 59) === null,
    'TOTP_INVALID_FORMAT_REJECTED'
);

$invalidKeyRejected = false;

try {
    agendaTotpBase32Decode('INVALID*');
} catch (InvalidArgumentException $exception) {
    $invalidKeyRejected = true;
}

checkR39(
    $invalidKeyRejected,
    'INVALID_BASE32_REJECTED'
);

echo "R39_TOTP_CHARACTERIZATION=PASS_7_TESTS\n";
