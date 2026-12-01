<?php

require_once '/var/www/app/mfa_totp.php';
require_once '/var/www/app/mfa_storage.php';

checkR39(
    $db->query('SELECT DATABASE()')->fetchColumn()
        === 'agenda_r39_staging'
    && $accounts['admin']['id'] === 91003,
    'MFA_LIFECYCLE_SYNTHETIC_ENVIRONMENT'
);

function versionD(int $uid): string
{
    global $db;

    $q = $db->prepare(
        'SELECT auth_version FROM usuarios WHERE id=:id'
    );

    $q->execute(['id' => $uid]);

    return (string)$q->fetchColumn();
}

function loginD(string $account): array
{
    global $accounts;

    $client = clientR39();

    $form = requestR39($client, '/login.php');
    $token = csrfR39($form['body']);

    if ($form['status'] !== 200 || $token === null) {
        throw new RuntimeException('Login form unavailable.');
    }

    $response = requestR39($client, '/login.php', [
        'username' => $accounts[$account]['username'],
        'password' => $accounts[$account]['password'],
        'csrf_token' => $token,
    ]);

    if ($response['verify'] !== 0 || $response['status'] !== 303) {
        throw new RuntimeException('Synthetic login failed.');
    }

    return [$client, $response];
}

function apiD(CurlHandle $client): int
{
    return requestR39(
        $client, '/api/search.php?q=R39H2C3'
    )['status'];
}

function setupD(CurlHandle $client, array $data): array
{
    $form = requestR39($client, '/mfa-configurar.php');
    $csrf = csrfR39($form['body']);

    if ($form['status'] !== 200 || $csrf === null) {
        throw new RuntimeException('MFA setup form unavailable.');
    }

    return requestR39(
        $client,
        '/mfa-configurar.php',
        $data + ['csrf_token' => $csrf]
    );
}

function countsD(): array
{
    global $db;

    return [
        (int)$db->query(
            'SELECT COUNT(*) FROM usuario_mfa
             WHERE user_id=91003 AND enabled_at IS NOT NULL'
        )->fetchColumn(),

        (int)$db->query(
            'SELECT COUNT(*) FROM usuario_mfa_recuperacion
             WHERE user_id=91003'
        )->fetchColumn(),

        (int)$db->query(
            'SELECT COUNT(*) FROM usuario_mfa_recuperacion
             WHERE user_id=91003 AND used_at IS NOT NULL'
        )->fetchColumn(),
    ];
}

function pendingD(): array
{
    [$client, $response] = loginD('admin');

    if (
        stripos(
            $response['headers'],
            'Location: /mfa-verificar.php'
        ) === false
    ) {
        throw new RuntimeException('MFA challenge not required.');
    }

    $form = requestR39($client, '/mfa-verificar.php');
    $csrf = csrfR39($form['body']);

    if ($form['status'] !== 200 || $csrf === null) {
        throw new RuntimeException('Challenge form unavailable.');
    }

    return [$client, $csrf];
}

function verifyD(
    CurlHandle $client,
    string $csrf,
    string $code
): array {
    return requestR39($client, '/mfa-verificar.php', [
        'csrf_token' => $csrf,
        'code' => $code,
    ]);
}

[$admin1] = loginD('admin');
[$admin2] = loginD('admin');
[$b] = loginD('b');

$initial = versionD(91003);
$bVersion = versionD(91002);

checkR39(
    apiD($admin1) === 200
    && apiD($admin2) === 200,
    'TWO_ADMIN_SESSIONS_ACTIVE'
);

checkR39(
    apiD($b) === 200,
    'OTHER_TENANT_SESSION_ACTIVE'
);

$password = $accounts['admin']['password'];

$start = setupD($admin1, [
    'action' => 'start',
    'password' => $password,
]);

$secret = null;

if (
    preg_match(
        '/<pre class="mfa-secret">([A-Z2-7]{32})<\/pre>/',
        $start['body'],
        $match
    ) === 1
) {
    $secret = $match[1];
}

checkR39(
    $start['status'] === 200
    && is_string($secret),
    'REAL_MFA_SETUP_STARTED'
);

$totp = agendaTotpCode(
    $secret, intdiv(time(), 30)
);

$verified = setupD($admin1, [
    'action' => 'verify',
    'code' => $totp,
]);

$codes = [];

if (
    preg_match(
        '/<pre class="mfa-secret mfa-recovery">([^<]+)<\/pre>/',
        $verified['body'],
        $match
    ) === 1
) {
    $codes = preg_split(
        '/\s+/', trim($match[1])
    );
}

checkR39(
    $verified['status'] === 200
    && count($codes) === 10
    && count(array_unique($codes)) === 10,
    'TOTP_VERIFIED_TEN_RECOVERY_CODES'
);

checkR39(
    countsD() === [0,0,0]
    && versionD(91003) === $initial,
    'PREACTIVATION_DOES_NOT_CHANGE_DATABASE'
);

$noAck = setupD($admin1, [
    'action' => 'activate',
    'password' => $password,
]);

checkR39(
    $noAck['status'] === 200
    && countsD() === [0,0,0]
    && versionD(91003) === $initial,
    'MISSING_ACK_PRESERVES_DATABASE'
);

$badPassword = setupD($admin1, [
    'action' => 'activate',
    'saved' => '1',
    'password' => 'incorrect-' . bin2hex(random_bytes(12)),
]);

checkR39(
    $badPassword['status'] === 200
    && countsD() === [0,0,0]
    && versionD(91003) === $initial,
    'WRONG_PASSWORD_PRESERVES_DATABASE'
);

$activate = setupD($admin1, [
    'action' => 'activate',
    'saved' => '1',
    'password' => $password,
]);

checkR39(
    $activate['status'] === 200
    && str_contains(
        $activate['body'],
        'MFA activado para tu cuenta ADMIN.'
    ),
    'REAL_MFA_ACTIVATION_SUCCEEDED'
);

checkR39(
    (int)versionD(91003) === (int)$initial + 1,
    'ACTIVATION_INCREMENTS_AUTH_VERSION_ONCE'
);

checkR39(
    countsD() === [1,10,0],
    'ACTIVATION_PERSISTS_MFA_AND_RECOVERY_HASHES'
);

checkR39(
    apiD($admin1) === 200
    && requestR39($admin1, '/sistema.php')['status'] === 200,
    'ACTIVATING_SESSION_REMAINS_AUTHORIZED'
);

checkR39(
    apiD($admin2) === 401,
    'OTHER_ADMIN_SESSION_REVOKED'
);

checkR39(
    apiD($b) === 200
    && versionD(91002) === $bVersion,
    'ACTIVATION_PRESERVES_OTHER_ACCOUNT'
);

$scenarios = [
    'DISABLE_REENABLE' => [
        'UPDATE usuarios SET activo=0 WHERE id=91003',
        'UPDATE usuarios SET activo=1 WHERE id=91003',
    ],
    'DEMOTE_PROMOTE' => [
        "UPDATE usuarios SET rol='USER' WHERE id=91003",
        "UPDATE usuarios SET rol='ADMIN' WHERE id=91003",
    ],
    'EXPLICIT_REVOCATION' => [
        'UPDATE usuarios SET auth_version=auth_version+1
         WHERE id=91003',
    ],
];

foreach ($scenarios as $name => $operations) {
    [$pending, $csrf] = pendingD();

    checkR39(
        apiD($pending) === 401,
        $name . '_PASSWORD_ONLY_NOT_AUTHORIZED'
    );

    $before = versionD(91003);

    foreach ($operations as $sql) {
        $db->exec($sql);
    }

    checkR39(
        (int)versionD(91003) ===
            (int)$before + count($operations),
        $name . '_VERSION_CHANGED'
    );

    $denied = verifyD(
        $pending, $csrf, $codes[0]
    );

    checkR39(
        $denied['status'] === 303
        && stripos(
            $denied['headers'],
            'Location: /login.php'
        ) !== false
        && apiD($pending) === 401,
        $name . '_STALE_CHALLENGE_REVOKED'
    );

    checkR39(
        countsD() === [1,10,0],
        $name . '_RECOVERY_CODE_NOT_CONSUMED'
    );

    curl_close($pending);
}

[$fresh, $csrf] = pendingD();

checkR39(
    apiD($fresh) === 401,
    'FRESH_MFA_PENDING_REQUIRED'
);

$accepted = verifyD(
    $fresh, $csrf, $codes[0]
);

checkR39(
    $accepted['status'] === 303
    && apiD($fresh) === 200
    && requestR39($fresh, '/sistema.php')['status'] === 200,
    'FRESH_MFA_AUTHENTICATION_SUCCEEDED'
);

checkR39(
    countsD() === [1,10,1],
    'VALID_RECOVERY_CODE_CONSUMED_ONCE'
);

[$replay, $csrf] = pendingD();

checkR39(
    apiD($replay) === 401,
    'REPLAY_SESSION_REQUIRES_MFA'
);

$denied = verifyD($replay, $csrf, $codes[0]);

checkR39(
    $denied['status'] === 200
    && apiD($replay) === 401
    && countsD() === [1,10,1],
    'RECOVERY_REPLAY_REJECTED'
);

checkR39(
    apiD($b) === 200
    && apiD($fresh) === 200
    && versionD(91002) === $bVersion
    && taskExistsR39($accounts['a']['task_id'], 91001)
    && taskExistsR39($accounts['b']['task_id'], 91002),
    'FINAL_TENANT_AND_SESSION_INTEGRITY'
);

foreach ([$admin1,$admin2,$b,$fresh,$replay] as $client) {
    curl_close($client);
}

unset($secret,$totp,$codes,$password,$match);

echo "R53_MFA_LIFECYCLE_ASSERTIONS=PASS_{$checks}_TESTS\n";
echo "R53_MFA_LIFECYCLE_TENANT_ISOLATION=PASS\n";
echo "REAL_MFA_SECRETS_USED=NO\n";
echo "RECOVERY_CODES_PRINTED=NO\n";
