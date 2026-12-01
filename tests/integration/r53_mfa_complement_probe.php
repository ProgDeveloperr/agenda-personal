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


function backupD2(CurlHandle $client): array
{
    global $accounts;

    $start = setupD($client, [
        'action' => 'start',
        'password' => $accounts['admin']['password'],
    ]);

    if (
        $start['status'] !== 200
        || preg_match(
            '/<pre class="mfa-secret">([A-Z2-7]{32})<\/pre>/',
            $start['body'], $match
        ) !== 1
    ) {
        throw new RuntimeException('Synthetic setup unavailable.');
    }

    $verify = setupD($client, [
        'action' => 'verify',
        'code' => agendaTotpCode(
            $match[1], intdiv(time(), 30)
        ),
    ]);

    if (
        $verify['status'] !== 200
        || preg_match(
            '/<pre class="mfa-secret mfa-recovery">([^<]+)<\/pre>/',
            $verify['body'], $match
        ) !== 1
    ) {
        throw new RuntimeException('Synthetic backup phase unavailable.');
    }

    $codes = preg_split('/\s+/', trim($match[1]));
    $csrf = csrfR39($verify['body']);

    if (
        count($codes) !== 10
        || count(array_unique($codes)) !== 10
        || $csrf === null
    ) {
        throw new RuntimeException('Synthetic backup fixture invalid.');
    }

    return [$codes, $csrf];
}

function rotateD2(): void
{
    global $db, $accounts;

    $password = bin2hex(random_bytes(24));

    $q = $db->prepare(
        'UPDATE usuarios SET password_hash=:hash WHERE id=91003'
    );

    $q->execute([
        'hash' => password_hash($password, PASSWORD_BCRYPT),
    ]);

    if ($q->rowCount() !== 1) {
        throw new RuntimeException('Synthetic password rotation failed.');
    }

    $accounts['admin']['password'] = $password;
}

function stateD2(): array
{
    global $db;

    $row = $db->query(
        'SELECT last_used_step,failed_count,blocked_until
         FROM usuario_mfa WHERE user_id=91003'
    )->fetch(PDO::FETCH_ASSOC);

    if (!is_array($row)) {
        throw new RuntimeException('Synthetic MFA row unavailable.');
    }

    return $row;
}

function loginRedirectD2(array $response): bool
{
    return $response['status'] === 303
        && stripos(
            $response['headers'], 'Location: /login.php'
        ) !== false;
}

[$admin] = loginD('admin');
[$b] = loginD('b');

$initial = versionD(91003);
$bVersion = versionD(91002);

checkR39(
    requestR39($b, '/mfa-configurar.php')['status'] === 403
    && apiD($b) === 200,
    'D2_USER_CANNOT_CONFIGURE_ADMIN_MFA'
);

$invalid = requestR39($admin, '/mfa-configurar.php', [
    'action' => 'start',
    'password' => $accounts['admin']['password'],
    'csrf_token' => str_repeat('0', 64),
]);

checkR39(
    $invalid['status'] === 403
    && countsD() === [0,0,0]
    && versionD(91003) === $initial,
    'D2_INVALID_CSRF_PRESERVES_DATABASE'
);

backupD2($admin);

checkR39(
    countsD() === [0,0,0]
    && versionD(91003) === $initial,
    'D2_PREPARATION_HAS_NO_PERSISTENT_EFFECT'
);

$cancel = setupD($admin, ['action' => 'cancel']);
$form = requestR39($admin, '/mfa-configurar.php');

checkR39(
    $cancel['status'] === 303
    && $form['status'] === 200
    && str_contains(
        $form['body'], 'Comenzar configuración segura'
    ),
    'D2_CANCEL_CLEARS_SETUP_FLOW'
);

$cancelled = setupD($admin, [
    'action' => 'activate',
    'saved' => '1',
    'password' => $accounts['admin']['password'],
]);

checkR39(
    $cancelled['status'] === 200
    && countsD() === [0,0,0]
    && versionD(91003) === $initial,
    'D2_CANCELLED_SETUP_CANNOT_ACTIVATE'
);

curl_close($admin);

$scenarios = [
    'ACCOUNT_STATE' => [
        'UPDATE usuarios SET activo=0 WHERE id=91003',
        'UPDATE usuarios SET activo=1 WHERE id=91003',
    ],
    'ROLE' => [
        "UPDATE usuarios SET rol='USER' WHERE id=91003",
        "UPDATE usuarios SET rol='ADMIN' WHERE id=91003",
    ],
    'PASSWORD' => [],
];

foreach ($scenarios as $name => $operations) {
    [$client] = loginD('admin');
    [, $csrf] = backupD2($client);

    $oldPassword = $accounts['admin']['password'];
    $before = versionD(91003);

    if ($name === 'PASSWORD') {
        rotateD2();
        $increments = 1;
    } else {
        foreach ($operations as $sql) {
            $db->exec($sql);
        }
        $increments = count($operations);
    }

    checkR39(
        (int)versionD(91003) === (int)$before + $increments,
        'D2_SETUP_' . $name . '_VERSION_CHANGED'
    );

    $denied = requestR39($client, '/mfa-configurar.php', [
        'action' => 'activate',
        'saved' => '1',
        'password' => $oldPassword,
        'csrf_token' => $csrf,
    ]);

    checkR39(
        loginRedirectD2($denied) && apiD($client) === 401,
        'D2_SETUP_' . $name . '_STALE_ACTIVATION_DENIED'
    );

    checkR39(
        countsD() === [0,0,0] && apiD($b) === 200,
        'D2_SETUP_' . $name . '_DATABASE_PRESERVED'
    );

    curl_close($client);
}

[$first] = loginD('admin');
[$second] = loginD('admin');

[$codes, $csrf1] = backupD2($first);
[, $csrf2] = backupD2($second);

$before = versionD(91003);

checkR39(
    countsD() === [0,0,0],
    'D2_TWO_PREPARATIONS_NO_PERSISTENCE'
);

$activate = requestR39($first, '/mfa-configurar.php', [
    'action' => 'activate',
    'saved' => '1',
    'password' => $accounts['admin']['password'],
    'csrf_token' => $csrf1,
]);

checkR39(
    $activate['status'] === 200
    && str_contains(
        $activate['body'], 'MFA activado para tu cuenta ADMIN.'
    )
    && countsD() === [1,10,0]
    && (int)versionD(91003) === (int)$before + 1,
    'D2_FIRST_PREPARATION_ACTIVATES_ONCE'
);

$activatedVersion = versionD(91003);

$stale = requestR39($second, '/mfa-configurar.php', [
    'action' => 'activate',
    'saved' => '1',
    'password' => $accounts['admin']['password'],
    'csrf_token' => $csrf2,
]);

checkR39(
    loginRedirectD2($stale)
    && apiD($second) === 401
    && countsD() === [1,10,0]
    && versionD(91003) === $activatedVersion,
    'D2_SECOND_PREPARATION_CANNOT_REACTIVATE'
);

checkR39(
    apiD($first) === 200
    && apiD($b) === 200
    && versionD(91002) === $bVersion,
    'D2_ACTIVATION_PRESERVES_AUTHORIZED_SESSIONS'
);

curl_close($first);
curl_close($second);

foreach (['DISABLED','DEMOTED','PASSWORD_ROTATED'] as $name) {
    [$pending, $csrf] = pendingD();

    $beforeState = stateD2();

    if ($name === 'DISABLED') {
        $db->exec(
            'UPDATE usuarios SET activo=0 WHERE id=91003'
        );
    } elseif ($name === 'DEMOTED') {
        $db->exec(
            "UPDATE usuarios SET rol='USER' WHERE id=91003"
        );
    } else {
        rotateD2();
    }

    $denied = verifyD($pending, $csrf, $codes[0]);

    checkR39(
        loginRedirectD2($denied)
        && apiD($pending) === 401,
        'D2_PENDING_' . $name . '_DENIED'
    );

    checkR39(
        countsD() === [1,10,0]
        && stateD2() === $beforeState,
        'D2_PENDING_' . $name . '_MFA_STATE_PRESERVED'
    );

    if ($name === 'DISABLED') {
        $db->exec(
            'UPDATE usuarios SET activo=1 WHERE id=91003'
        );
    } elseif ($name === 'DEMOTED') {
        $db->exec(
            "UPDATE usuarios SET rol='ADMIN' WHERE id=91003"
        );
    }

    curl_close($pending);
}

[$legacy, $csrf] = pendingD();

$ids = [];

foreach (curl_getinfo($legacy, CURLINFO_COOKIELIST) as $cookie) {
    $parts = explode("\t", $cookie);

    if (
        count($parts) === 7
        && $parts[5] === 'agenda_session'
        && strtoupper($parts[3]) === 'TRUE'
    ) {
        $ids[] = $parts[6];
    }
}

if (
    count($ids) !== 1
    || preg_match('/\A[A-Za-z0-9,-]{16,128}\z/D', $ids[0]) !== 1
) {
    throw new RuntimeException('Synthetic cookie fixture invalid.');
}

$directory = '/tmp/r39-sessions';
$file = $directory . '/sess_' . $ids[0];

if (
    realpath($directory) !== $directory
    || is_link($directory)
    || !is_file($file)
    || is_link($file)
    || realpath($file) !== $file
) {
    throw new RuntimeException('Unsafe synthetic session path.');
}

$raw = file_get_contents($file);

$pattern = '/mfa_pending_auth_version\|s:[0-9]+:"[1-9][0-9]*";/';

if (
    !is_string($raw)
    || substr_count($raw, 'mfa_pending_user_id|i:91003;') !== 1
    || str_contains($raw, 'auth_user_id|i:')
    || preg_match_all($pattern, $raw) !== 1
) {
    throw new RuntimeException('Unexpected pending session format.');
}

$updated = preg_replace($pattern, '', $raw, 1);

if (
    !is_string($updated)
    || file_put_contents($file, $updated, LOCK_EX) !== strlen($updated)
) {
    throw new RuntimeException('Synthetic pending fixture failed.');
}

checkR39(
    loginRedirectD2(verifyD($legacy, $csrf, $codes[0]))
    && apiD($legacy) === 401
    && countsD() === [1,10,0],
    'D2_LEGACY_PENDING_WITHOUT_VERSION_DENIED'
);

curl_close($legacy);

[$fresh, $csrf] = pendingD();
$accepted = verifyD($fresh, $csrf, $codes[0]);

checkR39(
    $accepted['status'] === 303
    && apiD($fresh) === 200
    && countsD() === [1,10,1],
    'D2_FRESH_AUTHENTICATION_RECOVERY_SUCCEEDS'
);

checkR39(
    apiD($b) === 200
    && versionD(91002) === $bVersion
    && taskExistsR39($accounts['a']['task_id'], 91001)
    && taskExistsR39($accounts['b']['task_id'], 91002),
    'D2_FINAL_TENANT_INTEGRITY'
);

curl_close($fresh);
curl_close($b);

unset($raw, $updated, $ids, $codes, $oldPassword);

echo "R53_MFA_COMPLEMENT_ASSERTIONS=PASS_{$checks}_TESTS\n";
echo "R53_MFA_COMPLEMENT_TENANT_ISOLATION=PASS\n";
echo "REAL_MFA_SECRETS_USED=NO\n";
echo "RECOVERY_CODES_PRINTED=NO\n";
echo "REAL_SESSION_FILES_READ=NO\n";
