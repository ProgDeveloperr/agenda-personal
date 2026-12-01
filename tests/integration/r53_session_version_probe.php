<?php

checkR39(
    $db->query('SELECT DATABASE()')->fetchColumn()
        === 'agenda_r39_staging'
    && $accounts['a']['id'] === 91001
    && $accounts['b']['id'] === 91002,
    'SESSION_VERSION_SYNTHETIC_ENVIRONMENT'
);

function versionB7C2(int $id): string
{
    global $db;

    $q = $db->prepare(
        'SELECT auth_version FROM usuarios WHERE id=:id'
    );

    $q->execute(['id' => $id]);

    return (string)$q->fetchColumn();
}

function loginB7C2(string $account, string $label): CurlHandle
{
    global $accounts;

    $client = clientR39();

    $form = requestR39($client, '/login.php');
    $token = csrfR39($form['body']);

    if ($form['status'] !== 200 || $token === null) {
        throw new RuntimeException('Synthetic login form unavailable.');
    }

    $login = requestR39($client, '/login.php', [
        'username' => $accounts[$account]['username'],
        'password' => $accounts[$account]['password'],
        'csrf_token' => $token,
    ]);

    checkR39(
        $login['verify'] === 0
        && $login['status'] === 303
        && requestR39(
            $client, '/api/search.php?q=R39H2C3'
        )['status'] === 200,
        $label
    );

    return $client;
}

function statusB7C2(CurlHandle $client): int
{
    return requestR39(
        $client, '/api/search.php?q=R39H2C3'
    )['status'];
}

$a1 = loginB7C2('a', 'A_DEVICE_1_LOGIN');
$a2 = loginB7C2('a', 'A_DEVICE_2_LOGIN');
$b = loginB7C2('b', 'B_INDEPENDENT_LOGIN');

$before = versionB7C2(91001);
$bVersion = versionB7C2(91002);

$own = requestR39($a1, '/api/search.php?q=R39H2C3');

checkR39(
    $own['status'] === 200
    && str_contains($own['body'], $accounts['a']['marker'])
    && !str_contains($own['body'], $accounts['b']['marker']),
    'A_OWN_DATA_ISOLATED'
);

$db->exec(
    "UPDATE usuarios
     SET nombre='Synthetic Updated',ultimo_login_at=NOW()
     WHERE id=91001"
);

checkR39(
    versionB7C2(91001) === $before
    && statusB7C2($a1) === 200
    && statusB7C2($a2) === 200,
    'PROFILE_UPDATE_PRESERVES_BOTH_SESSIONS'
);

$db->exec('UPDATE usuarios SET activo=0 WHERE id=91001');
$db->exec('UPDATE usuarios SET activo=1 WHERE id=91001');

checkR39(
    (int)versionB7C2(91001) === (int)$before + 2,
    'DISABLE_REENABLE_INCREMENTS_TWICE'
);

checkR39(
    statusB7C2($a1) === 401,
    'UNTOUCHED_DEVICE_1_REVOKED'
);

checkR39(
    statusB7C2($a2) === 401,
    'UNTOUCHED_DEVICE_2_REVOKED'
);

checkR39(
    statusB7C2($b) === 200
    && versionB7C2(91002) === $bVersion,
    'OTHER_ACCOUNT_UNAFFECTED'
);

$a3 = loginB7C2('a', 'A_REAUTHENTICATES_AFTER_REACTIVATION');

$before = versionB7C2(91001);

$db->exec("UPDATE usuarios SET rol='ADMIN' WHERE id=91001");

checkR39(
    (int)versionB7C2(91001) === (int)$before + 1,
    'PROMOTION_INCREMENTS_VERSION'
);

$old = requestR39($a3, '/sistema.php');

checkR39(
    $old['status'] === 303
    && stripos($old['headers'], 'Location: /login.php') !== false
    && statusB7C2($a3) === 401,
    'OLD_USER_SESSION_CANNOT_GAIN_ADMIN_ACCESS'
);

$a4 = loginB7C2('a', 'PROMOTED_ACCOUNT_REAUTHENTICATES');

checkR39(
    requestR39($a4, '/sistema.php')['status'] === 200,
    'FRESH_ADMIN_SESSION_AUTHORIZED'
);

$before = versionB7C2(91001);

$db->exec("UPDATE usuarios SET rol='USER' WHERE id=91001");
$db->exec("UPDATE usuarios SET rol='ADMIN' WHERE id=91001");

checkR39(
    (int)versionB7C2(91001) === (int)$before + 2
    && statusB7C2($a4) === 401,
    'DEMOTION_REPROMOTION_REVOKES_UNTOUCHED_SESSION'
);

$db->exec("UPDATE usuarios SET rol='USER' WHERE id=91001");

$a5 = loginB7C2('a', 'A_NEW_USER_DEVICE_1');
$a6 = loginB7C2('a', 'A_NEW_USER_DEVICE_2');

$before = versionB7C2(91001);

$db->exec(
    'UPDATE usuarios
     SET auth_version=auth_version+1
     WHERE id=91001'
);

checkR39(
    (int)versionB7C2(91001) === (int)$before + 1
    && statusB7C2($a5) === 401
    && statusB7C2($a6) === 401,
    'EXPLICIT_GLOBAL_REVOCATION_DENIES_BOTH_DEVICES'
);

checkR39(
    statusB7C2($b) === 200
    && versionB7C2(91002) === $bVersion,
    'GLOBAL_REVOCATION_IS_ACCOUNT_SCOPED'
);

$legacy = loginB7C2('a', 'LEGACY_SESSION_FIXTURE_AUTHENTICATED');

$cookies = curl_getinfo($legacy, CURLINFO_COOKIELIST);
$ids = [];

foreach ($cookies as $cookie) {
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

if (
    !is_string($raw)
    || substr_count($raw, 'auth_user_id|i:91001;') !== 1
    || preg_match_all(
        '/auth_version\|s:[0-9]+:"[1-9][0-9]*";/',
        $raw
    ) !== 1
) {
    throw new RuntimeException('Unexpected session version format.');
}

$updated = preg_replace(
    '/auth_version\|s:[0-9]+:"[1-9][0-9]*";/',
    '',
    $raw,
    1
);

if (
    !is_string($updated)
    || file_put_contents($file, $updated, LOCK_EX)
        !== strlen($updated)
) {
    throw new RuntimeException('Synthetic legacy fixture failed.');
}

checkR39(
    statusB7C2($legacy) === 401,
    'LEGACY_SESSION_WITHOUT_VERSION_REJECTED'
);

checkR39(
    taskExistsR39($accounts['a']['task_id'], 91001)
    && taskExistsR39($accounts['b']['task_id'], 91002)
    && statusB7C2($b) === 200,
    'TENANT_DATA_AND_OTHER_SESSION_PRESERVED'
);

foreach ([$a1,$a2,$a3,$a4,$a5,$a6,$b,$legacy] as $client) {
    curl_close($client);
}

unset($raw, $updated, $ids, $cookies);

echo "R53_SESSION_VERSION_ASSERTIONS=PASS_{$checks}_TESTS\n";
echo "R53_SESSION_VERSION_TENANT_ISOLATION=PASS\n";
echo "REAL_SESSION_FILES_READ=NO\n";
echo "SESSION_IDENTIFIERS_PRINTED=NO\n";
