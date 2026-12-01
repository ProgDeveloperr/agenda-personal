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


function replayRestoreR53(CurlHandle $client): array
{
    $cookies = curl_getinfo(
        $client, CURLINFO_COOKIELIST
    );

    if (!is_array($cookies) || $cookies === []) {
        throw new RuntimeException(
            'Synthetic cookie state unavailable.'
        );
    }

    $ids = [];
    $copy = clientR39();

    foreach ($cookies as $cookie) {
        $parts = explode("\t", $cookie);

        if (
            count($parts) === 7
            && $parts[5] === 'agenda_session'
            && strtoupper($parts[3]) === 'TRUE'
        ) {
            $ids[] = $parts[6];
        }

        if (!curl_setopt(
            $copy, CURLOPT_COOKIELIST, $cookie
        )) {
            throw new RuntimeException(
                'Synthetic cookie transfer failed.'
            );
        }
    }

    if (
        count($ids) !== 1
        || preg_match(
            '/\A[A-Za-z0-9,-]{16,128}\z/D',
            $ids[0]
        ) !== 1
    ) {
        throw new RuntimeException(
            'Invalid synthetic session identifier.'
        );
    }

    $copied = curl_getinfo(
        $copy, CURLINFO_COOKIELIST
    );

    if (!is_array($copied)) {
        throw new RuntimeException(
            'Transferred cookie state unavailable.'
        );
    }

    sort($cookies, SORT_STRING);
    sort($copied, SORT_STRING);

    if ($cookies !== $copied) {
        throw new RuntimeException(
            'Cookie state changed during transfer.'
        );
    }

    return [$copy, $ids[0]];
}

function restoreVersionsR53(): array
{
    return [
        versionD(91001),
        versionD(91002),
        versionD(91003),
    ];
}

if (
    PHP_SAPI !== 'cli'
    || session_status() === PHP_SESSION_ACTIVE
    || $db->query('SELECT DATABASE()')->fetchColumn()
        !== 'agenda_r39_staging'
    || !is_file('/tmp/r39-h2c3-accounts.json')
    || !is_file('/tmp/r39-cert.pem')
) {
    throw new RuntimeException(
        'Unsafe session invalidation environment.'
    );
}

[$a] = loginD('a');
[$b] = loginD('b');
[$admin] = loginD('admin');

checkR39(
    apiD($a) === 200 && apiD($b) === 200,
    'RESTORE_TWO_ORDINARY_SESSIONS_AUTHORIZED'
);

[$codes, $setupCsrf] = backupD2($admin);

checkR39(
    count($codes) === 10
    && countsD() === [0,0,0],
    'RESTORE_MFA_PREPARATION_READY'
);

$activate = setupD($admin, [
    'action' => 'activate',
    'saved' => '1',
    'password' => $accounts['admin']['password'],
]);

checkR39(
    $activate['status'] === 200
    && str_contains(
        $activate['body'],
        'MFA activado para tu cuenta ADMIN.'
    )
    && countsD() === [1,10,0],
    'RESTORE_MFA_ACTIVATION_READY'
);

checkR39(
    apiD($admin) === 200
    && requestR39(
        $admin, '/sistema.php'
    )['status'] === 200,
    'RESTORE_ADMIN_MFA_SESSION_AUTHORIZED'
);

[$pending, $pendingCsrf] = pendingD();

checkR39(
    apiD($pending) === 401
    && countsD() === [1,10,0],
    'RESTORE_PENDING_MFA_SESSION_READY'
);

$preauth = clientR39();
$preauthForm = requestR39($preauth, '/login.php');
$oldCsrf = csrfR39($preauthForm['body']);

checkR39(
    $preauthForm['status'] === 200
    && $oldCsrf !== null,
    'RESTORE_PREAUTH_SESSION_READY'
);

$versionsBefore = restoreVersionsR53();
$mfaBefore = countsD();

$originals = [$a,$b,$admin,$pending,$preauth];

$replays = [];
$sessionIds = [];

foreach ($originals as $client) {
    [$copy, $id] = replayRestoreR53($client);

    $replays[] = $copy;
    $sessionIds[] = $id;
}

$directory = '/tmp/r39-sessions';

if (
    realpath($directory) !== $directory
    || !is_dir($directory)
    || is_link($directory)
) {
    throw new RuntimeException(
        'Unsafe synthetic session directory.'
    );
}

$filesExist = true;

foreach ($sessionIds as $id) {
    $file = $directory . '/sess_' . $id;

    $filesExist = $filesExist
        && is_file($file)
        && !is_link($file)
        && realpath($file) === $file;
}

checkR39(
    count(array_unique($sessionIds)) === 5
    && $filesExist,
    'RESTORE_FIVE_ORIGINAL_SESSION_FILES_VERIFIED'
);

echo "ORIGINAL_COOKIE_STATES=PRESERVED_5_OF_5\n";

foreach ($originals as $client) {
    curl_close($client);
}

// No outstanding HTTP operations in this sequential laboratory.
// Validate every candidate before unlinking any file.
// This is not a production maintenance or restore command.

$targets = [];

foreach (new DirectoryIterator($directory) as $entry) {
    if ($entry->isDot()) {
        continue;
    }

    $name = $entry->getFilename();
    $file = $entry->getPathname();

    if (
        $entry->isLink()
        || !$entry->isFile()
        || preg_match(
            '/\Asess_[A-Za-z0-9,-]{16,128}\z/D',
            $name
        ) !== 1
        || realpath($file) !== $file
    ) {
        throw new RuntimeException(
            'Unexpected synthetic session entry.'
        );
    }

    $targets[] = $file;
}

if (count($targets) < 5) {
    throw new RuntimeException(
        'Incomplete synthetic session inventory.'
    );
}

foreach ($targets as $file) {
    if (!unlink($file)) {
        throw new RuntimeException(
            'Synthetic session removal failed.'
        );
    }
}

$remaining = array_values(array_diff(
    scandir($directory),
    ['.','..']
));

checkR39(
    $remaining === [],
    'RESTORE_SYNTHETIC_SESSION_STORAGE_EMPTIED'
);

echo "SYNTHETIC_SESSION_FILES_REMOVED="
    . count($targets) . "\n";

echo "AUTH_VERSION_RESET_PERFORMED=NO\n";

checkR39(
    apiD($replays[0]) === 401
    && apiD($replays[1]) === 401,
    'RESTORE_OLD_ORDINARY_COOKIES_REJECTED'
);

$adminPage = requestR39(
    $replays[2], '/sistema.php'
);

checkR39(
    $adminPage['status'] === 303
    && stripos(
        $adminPage['headers'],
        'Location: /login.php'
    ) !== false
    && apiD($replays[2]) === 401,
    'RESTORE_OLD_ADMIN_MFA_COOKIE_REJECTED'
);

$denied = verifyD(
    $replays[3], $pendingCsrf, $codes[0]
);

checkR39(
    $denied['status'] === 303
    && stripos(
        $denied['headers'],
        'Location: /login.php'
    ) !== false
    && apiD($replays[3]) === 401
    && countsD() === $mfaBefore,
    'RESTORE_OLD_PENDING_MFA_REJECTED_WITHOUT_CONSUMPTION'
);

$oldLogin = requestR39(
    $replays[4],
    '/login.php',
    [
        'username' => $accounts['a']['username'],
        'password' => $accounts['a']['password'],
        'csrf_token' => $oldCsrf,
    ]
);

checkR39(
    $oldLogin['status'] === 200
    && apiD($replays[4]) === 401,
    'RESTORE_OLD_PREAUTH_CSRF_REJECTED'
);

checkR39(
    restoreVersionsR53() === $versionsBefore
    && countsD() === $mfaBefore
    && taskExistsR39(
        $accounts['a']['task_id'], 91001
    )
    && taskExistsR39(
        $accounts['b']['task_id'], 91002
    ),
    'RESTORE_SESSION_PURGE_PRESERVES_DATABASE'
);

[$freshA] = loginD('a');

$own = requestR39(
    $freshA, '/api/search.php?q=R39H2C3'
);

checkR39(
    $own['status'] === 200
    && str_contains(
        $own['body'], $accounts['a']['marker']
    )
    && !str_contains(
        $own['body'], $accounts['b']['marker']
    ),
    'RESTORE_FRESH_USER_AUTHENTICATION_SUCCEEDS'
);

[$freshAdmin, $freshCsrf] = pendingD();

checkR39(
    apiD($freshAdmin) === 401,
    'RESTORE_FRESH_ADMIN_STILL_REQUIRES_MFA'
);

$accepted = verifyD(
    $freshAdmin, $freshCsrf, $codes[0]
);

checkR39(
    $accepted['status'] === 303
    && apiD($freshAdmin) === 200
    && requestR39(
        $freshAdmin, '/sistema.php'
    )['status'] === 200
    && countsD() === [1,10,1],
    'RESTORE_FRESH_ADMIN_MFA_SUCCEEDS'
);

checkR39(
    restoreVersionsR53() === $versionsBefore
    && taskExistsR39(
        $accounts['a']['task_id'], 91001
    )
    && taskExistsR39(
        $accounts['b']['task_id'], 91002
    )
    && apiD($freshA) === 200,
    'RESTORE_FINAL_SESSION_AND_TENANT_INTEGRITY'
);

foreach ($replays as $client) {
    curl_close($client);
}

curl_close($freshA);
curl_close($freshAdmin);

unset(
    $codes, $sessionIds, $targets,
    $setupCsrf, $pendingCsrf, $oldCsrf,
    $freshCsrf
);

echo "R53_RESTORE_SESSION_ASSERTIONS=PASS_{$checks}_TESTS\n";
echo "R53_RESTORE_SESSION_TENANT_ISOLATION=PASS\n";
echo "REAL_SESSION_FILES_MODIFIED=NO\n";
echo "SESSION_IDENTIFIERS_PRINTED=NO\n";
echo "RECOVERY_CODES_PRINTED=NO\n";
