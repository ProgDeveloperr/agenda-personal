<?php
declare(strict_types=1);

/*
 * R39 - Caracterización de buckets del registro.
 * Identificadores ficticios; no requiere MariaDB.
 */

require_once dirname(__DIR__, 2)
    . '/app/registro_rate_limit.php';

function checkRegistrationR39(
    bool $condition,
    string $name
): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$name}\n");
        exit(1);
    }

    echo "PASS: {$name}\n";
}

$actual = r9RegistroRateBuckets(
    'session-r39',
    ' ExampleUser ',
    ' Invite-R39 '
);

$normalized = r9RegistroRateBuckets(
    'session-r39',
    'exampleuser',
    'invite-r39'
);

checkRegistrationR39(
    count($actual) === 4,
    'FOUR_BUCKETS'
);

checkRegistrationR39(
    array_column($actual, 'limit') ===
    [100, 10, 8, 8],
    'RATE_LIMIT_THRESHOLDS'
);

$hashesValid = true;

foreach ($actual as $bucket) {
    if (
        !isset($bucket['hash'])
        || !is_string($bucket['hash'])
        || preg_match(
            '/\A[a-f0-9]{64}\z/D',
            $bucket['hash']
        ) !== 1
    ) {
        $hashesValid = false;
        break;
    }
}

checkRegistrationR39(
    $hashesValid,
    'SHA256_HASH_FORMAT'
);

checkRegistrationR39(
    $actual[0]['hash'] === hash(
        'sha256',
        'R9|global|all'
    ),
    'GLOBAL_BUCKET_DETERMINISTIC'
);

checkRegistrationR39(
    $actual === $normalized,
    'USERNAME_INVITATION_NORMALIZATION'
);

$anotherSession = r9RegistroRateBuckets(
    'session-r39-other',
    'exampleuser',
    'invite-r39'
);

checkRegistrationR39(
    $anotherSession[0] === $actual[0]
    && $anotherSession[1] !== $actual[1]
    && $anotherSession[2] === $actual[2]
    && $anotherSession[3] === $actual[3],
    'SESSION_BUCKET_ISOLATION'
);

$anotherUsername = r9RegistroRateBuckets(
    'session-r39',
    'anotheruser',
    'invite-r39'
);

checkRegistrationR39(
    $anotherUsername[0] === $actual[0]
    && $anotherUsername[1] === $actual[1]
    && $anotherUsername[2] !== $actual[2]
    && $anotherUsername[3] === $actual[3],
    'USERNAME_BUCKET_ISOLATION'
);

$anotherInvitation = r9RegistroRateBuckets(
    'session-r39',
    'exampleuser',
    'another-invite'
);

checkRegistrationR39(
    $anotherInvitation[0] === $actual[0]
    && $anotherInvitation[1] === $actual[1]
    && $anotherInvitation[2] === $actual[2]
    && $anotherInvitation[3] !== $actual[3],
    'INVITATION_BUCKET_ISOLATION'
);

$emptyRejected = false;

try {
    r9RegistroRateBuckets('', 'user', 'invitation');
} catch (RuntimeException $e) {
    $emptyRejected = true;
}

checkRegistrationR39(
    $emptyRejected,
    'EMPTY_SESSION_REJECTED'
);

$longRejected = false;

try {
    r9RegistroRateBuckets(
        str_repeat('x', 129),
        'user',
        'invitation'
    );
} catch (RuntimeException $e) {
    $longRejected = true;
}

checkRegistrationR39(
    $longRejected,
    'OVERSIZED_SESSION_REJECTED'
);

$serialized = json_encode($actual);

checkRegistrationR39(
    is_string($serialized)
    && !str_contains($serialized, 'ExampleUser')
    && !str_contains($serialized, 'exampleuser')
    && !str_contains($serialized, 'Invite-R39')
    && !str_contains($serialized, 'invite-r39'),
    'NO_PLAINTEXT_IDENTIFIERS_IN_BUCKETS'
);

echo "R39_REGISTRATION_BUCKETS=PASS_11_TESTS\n";
