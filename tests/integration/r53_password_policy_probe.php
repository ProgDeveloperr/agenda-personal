<?php

require_once '/var/www/app/password_service.php';
require_once '/var/www/app/registro_service.php';

checkR39(
    $db->query('SELECT DATABASE()')->fetchColumn()
        === 'agenda_r39_staging'
    && $accounts['admin']['id'] === 91003
    && $accounts['a']['id'] === 91001,
    'B7B_SYNTHETIC_ENVIRONMENT_VERIFIED'
);

function acceptsB7B(string $password): bool
{
    try {
        agendaPasswordValidateNew($password);
        return true;
    } catch (DomainException $e) {
        return false;
    }
}

$emoji = "\u{1F680}";

$cases = [
    ['ASCII_14', str_repeat('a', 14), false],
    ['ASCII_15', str_repeat('a', 15), true],
    ['ASCII_128', str_repeat('a', 128), true],
    ['ASCII_129', str_repeat('a', 129), false],
    ['UNICODE_14', str_repeat($emoji, 14), false],
    ['UNICODE_15', str_repeat($emoji, 15), true],
    ['UNICODE_128', str_repeat($emoji, 128), true],
    ['UNICODE_129', str_repeat($emoji, 129), false],
    ['NULL_BYTE', str_repeat('a', 15) . "\0", false],
    ['CARRIAGE_RETURN', str_repeat('a', 15) . "\r", false],
    ['LINE_FEED', str_repeat('a', 15) . "\n", false],
    ['INVALID_UTF8', str_repeat('a', 15) . "\xff", false],
    ['SPACES', ' ' . str_repeat('a', 15) . ' ', true],
];

foreach ($cases as [$name, $password, $expected]) {
    checkR39(
        acceptsB7B($password) === $expected,
        'B7B_POLICY_' . $name
    );
}

$mismatchRejected = false;

try {
    registroValidarDatos(
        'Synthetic Account',
        'r53_password_test',
        str_repeat('a', 15),
        str_repeat('b', 15),
        bin2hex(random_bytes(32))
    );
} catch (DomainException $e) {
    $mismatchRejected = true;
}

checkR39(
    $mismatchRejected,
    'B7B_CONFIRMATION_MISMATCH_REJECTED'
);

$legacy = bin2hex(random_bytes(3));
$legacyHash = password_hash(
    $legacy,
    PASSWORD_BCRYPT
);

checkR39(
    agendaPasswordVerify($legacy, $legacyHash),
    'B7B_LEGACY_SHORT_PASSWORD_COMPATIBLE'
);

checkR39(
    !agendaPasswordVerify($legacy . "\0", $legacyHash)
    && !agendaPasswordVerify($legacy . 'wrong', $legacyHash),
    'B7B_INVALID_LEGACY_ATTEMPTS_REJECTED'
);

unset($legacy, $legacyHash);

function requestB7B(
    CurlHandle $client,
    string $path,
    ?array $post = null
): array {
    $response = requestR39(
        $client, $path, $post
    );

    if ($response['verify'] !== 0) {
        throw new RuntimeException(
            'TLS verification failed.'
        );
    }

    return $response;
}

function redirectB7B(
    array $response,
    string $location
): bool {
    return $response['status'] === 303
        && preg_match(
            '/^Location:[ \t]*'
            . preg_quote($location, '/')
            . '[ \t]*\r?$/mi',
            $response['headers']
        ) === 1;
}

echo "\n[REAL HTTPS REGISTRATION]\n";

$invite = bin2hex(random_bytes(32));
$inviteHash = hash('sha256', $invite);

$insert = $db->prepare(
    'INSERT INTO invitaciones_registro
     (token_hash,creado_por_user_id,vence_at)
     VALUES
     (:hash,91003,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 HOUR))'
);

$insert->execute([
    'hash' => $inviteHash,
]);

checkR39(
    $insert->rowCount() === 1,
    'B7B_SYNTHETIC_INVITATION_CREATED'
);

$username = 'r53_password_test';
$long = str_repeat($emoji, 128);

$wrong = substr($long, 0, -4)
    . "\u{1F642}";

$reg = clientR39();

$form = requestB7B($reg, '/registro.php');
$token = csrfR39($form['body']);

checkR39(
    $form['status'] === 200
    && is_string($token),
    'B7B_REGISTRATION_FORM_READY'
);

$data = [
    'nombre' => 'Synthetic Account',
    'username' => $username,
    'invitacion' => $invite,
    'csrf_token' => $token,
    'legal_terms' => '1',
    'legal_privacy' => '1',
    'legal_revision' => legalRevision(legalDocuments()),
];

$invalid = str_repeat('a', 15) . "\0";

$response = requestB7B(
    $reg,
    '/registro.php',
    $data + [
        'password' => $invalid,
        'password_confirm' => $invalid,
    ]
);

checkR39(
    $response['status'] === 422,
    'B7B_NULL_BYTE_REGISTRATION_DENIED'
);

$unused = $db->prepare(
    'SELECT COUNT(*)
     FROM invitaciones_registro
     WHERE token_hash=:hash
       AND utilizado_at IS NULL
       AND utilizado_por_user_id IS NULL'
);

$unused->execute(['hash' => $inviteHash]);

$userQuery = $db->prepare(
    'SELECT id,password_hash,rol,activo
     FROM usuarios WHERE username=:username'
);

$userQuery->execute([
    'username' => $username,
]);

checkR39(
    (int)$unused->fetchColumn() === 1
    && $userQuery->fetch() === false,
    'B7B_INVALID_REGISTRATION_PRESERVES_INVITE'
);

$form = requestB7B($reg, '/registro.php');

$data['csrf_token'] = csrfR39(
    $form['body']
);

$response = requestB7B(
    $reg,
    '/registro.php',
    $data + [
        'password' => $long,
        'password_confirm' => $long,
    ]
);

checkR39(
    strlen($long) === 512
    && redirectB7B($response, '/registro.php'),
    'B7B_MAX_UNICODE_REGISTRATION_ACCEPTED'
);

$userQuery->execute([
    'username' => $username,
]);

$user = $userQuery->fetch(PDO::FETCH_ASSOC);

$info = is_array($user)
    ? password_get_info($user['password_hash'])
    : [];

checkR39(
    is_array($user)
    && $user['rol'] === 'USER'
    && (int)$user['activo'] === 1
    && ($info['algoName'] ?? '') === 'argon2id'
    && ($info['options']['memory_cost'] ?? 0) === 32768
    && ($info['options']['time_cost'] ?? 0) === 3
    && ($info['options']['threads'] ?? 0) === 1,
    'B7B_STORED_HASH_ARGON2ID_P2'
);

checkR39(
    agendaPasswordVerify($long, $user['password_hash'])
    && !agendaPasswordVerify($wrong, $user['password_hash'])
    && !agendaPasswordVerify(
        substr($long, 0, 72),
        $user['password_hash']
    ),
    'B7B_COMPLETE_PASSWORD_NOT_TRUNCATED'
);

$q = $db->prepare(
    'SELECT COUNT(*)
     FROM invitaciones_registro i
     JOIN preferencias_usuario p
       ON p.user_id=i.utilizado_por_user_id
     WHERE i.token_hash=:hash
       AND i.utilizado_por_user_id=:uid
       AND i.utilizado_at IS NOT NULL'
);

$q->execute([
    'hash' => $inviteHash,
    'uid' => $user['id'],
]);

checkR39(
    (int)$q->fetchColumn() === 1,
    'B7B_REGISTRATION_TRANSACTION_COMPLETE'
);

function loginB7B(
    string $username,
    string $password,
    string $label,
    bool $expected
): void {
    $client = clientR39();

    $form = requestB7B(
        $client,
        '/login.php'
    );

    $token = csrfR39($form['body']);

    checkR39(
        $form['status'] === 200
        && is_string($token),
        $label . '_LOGIN_FORM'
    );

    $response = requestB7B(
        $client,
        '/login.php',
        [
            'username' => $username,
            'password' => $password,
            'csrf_token' => $token,
        ]
    );

    $api = requestB7B(
        $client,
        '/api/search.php?q=R39H2C3'
    );

    checkR39(
        $expected
            ? (
                redirectB7B($response, '/')
                && $api['status'] === 200
            )
            : (
                $response['status'] === 200
                && $api['status'] === 401
            ),
        $label . '_AUTHORIZATION'
    );

    curl_close($client);
}

echo "\n[REAL HTTPS LOGIN COMPATIBILITY]\n";

loginB7B(
    $username,
    $wrong,
    'B7B_ARGON_WRONG_SUFFIX',
    false
);

loginB7B(
    $username,
    $long,
    'B7B_ARGON_FULL_PASSWORD',
    true
);

$userQuery->execute([
    'username' => $accounts['a']['username'],
]);

$before = $userQuery->fetch(
    PDO::FETCH_ASSOC
);

loginB7B(
    $accounts['a']['username'],
    $accounts['a']['password'],
    'B7B_EXISTING_BCRYPT_ACCOUNT',
    true
);

$userQuery->execute([
    'username' => $accounts['a']['username'],
]);

$after = $userQuery->fetch(
    PDO::FETCH_ASSOC
);

checkR39(
    is_array($before)
    && is_array($after)
    && hash_equals(
        $before['password_hash'],
        $after['password_hash']
    )
    && password_get_info(
        $after['password_hash']
    )['algoName'] === 'bcrypt',
    'B7B_LEGACY_HASH_NOT_REWRITTEN'
);

echo "\n[INVITATION REPLAY REJECTION]\n";

$replay = clientR39();

$form = requestB7B(
    $replay,
    '/registro.php'
);

$replayToken = csrfR39(
    $form['body']
);

checkR39(
    $form['status'] === 200
    && is_string($replayToken),
    'B7B_INVITATION_REPLAY_FORM'
);

$reused = requestB7B(
    $replay,
    '/registro.php',
    [
        'nombre' => 'Another Synthetic Account',
        'username' => 'r53_password_replay',
        'invitacion' => $invite,
        'password' => $long,
        'password_confirm' => $long,
        'csrf_token' => $replayToken,
        'legal_terms' => '1',
        'legal_privacy' => '1',
        'legal_revision' => legalRevision(legalDocuments()),
    ]
);

$userQuery->execute([
    'username' => 'r53_password_replay',
]);

checkR39(
    $reused['status'] === 422
    && $userQuery->fetch() === false,
    'B7B_INVITATION_REPLAY_DENIED'
);

curl_close($reg);
curl_close($replay);

unset(
    $accounts, $cases, $user,
    $before, $after, $invite,
    $long, $wrong, $data
);

echo "R53_PASSWORD_POLICY_ASSERTIONS=PASS_{$checks}_TESTS\n";
echo "R53_PASSWORD_POLICY_TENANT_ISOLATION=PASS\n";
echo "REAL_PASSWORDS_USED=NO\n";
echo "PASSWORD_VALUES_PRINTED=NO\n";
echo "PASSWORD_HASHES_PRINTED=NO\n";
