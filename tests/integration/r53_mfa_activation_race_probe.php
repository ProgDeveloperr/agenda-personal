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


[$first] = loginD('admin');
[$second] = loginD('admin');
[$other] = loginD('b');

$initial = versionD(91003);
$otherVersion = versionD(91002);

checkR39(
    apiD($first) === 200
    && apiD($second) === 200
    && apiD($other) === 200,
    'RACE_INDEPENDENT_SESSIONS_ACTIVE'
);

[$codes1, $csrf1] = backupD2($first);
[$codes2, $csrf2] = backupD2($second);

checkR39(
    countsD() === [0,0,0]
    && versionD(91003) === $initial,
    'RACE_TWO_PREPARATIONS_NO_PERSISTENT_EFFECT'
);

checkR39(
    $csrf1 !== $csrf2
    && count(array_intersect($codes1, $codes2)) === 0,
    'RACE_DISTINCT_PREPARATION_FLOWS'
);

$clients = [$first, $second];
$tokens = [$csrf1, $csrf2];
$ports = [18443, 18444];

$multi = curl_multi_init();

$results = [];
$responses = [];
$overlap = false;
$running = 0;

try {
    foreach ($clients as $i => $client) {
        curl_setopt_array($client, [
            CURLOPT_URL =>
                'https://r39.test.invalid:' . $ports[$i]
                . '/mfa-configurar.php',

            CURLOPT_RESOLVE => [
                'r39.test.invalid:18443:127.0.0.1',
                'r39.test.invalid:18444:127.0.0.1',
            ],

            CURLOPT_POST => true,

            CURLOPT_POSTFIELDS => http_build_query([
                'action' => 'activate',
                'saved' => '1',
                'password' => $accounts['admin']['password'],
                'csrf_token' => $tokens[$i],
            ]),

            CURLOPT_TIMEOUT => 20,
        ]);

        if (curl_multi_add_handle($multi, $client) !== CURLM_OK) {
            throw new RuntimeException('Parallel client setup failed.');
        }
    }

    // Hold the synthetic administrator row before starting requests.
    $db->beginTransaction();

    try {
        $locked = $db->query(
            'SELECT id FROM usuarios
             WHERE id=91003 FOR UPDATE'
        )->fetchColumn();

        if ((int)$locked !== 91003) {
            throw new RuntimeException('Synthetic row lock failed.');
        }

        $deadline = microtime(true) + 5;

        do {
            if (curl_multi_exec($multi, $running) !== CURLM_OK) {
                throw new RuntimeException('Parallel transport failed.');
            }

            $waiting = (int)$db->query(
                "SELECT COUNT(DISTINCT ID)
                 FROM information_schema.PROCESSLIST
                 WHERE ID <> CONNECTION_ID()
                 AND DB=DATABASE()
                 AND INFO LIKE
                    'SELECT id, password_hash, rol, activo, auth_version FROM usuarios WHERE id=% FOR UPDATE'"
            )->fetchColumn();

            if ($waiting === 2 && $running === 2) {
                $overlap = true;
                break;
            }

            if ($running < 2) {
                break;
            }

            if (curl_multi_select($multi, 0.1) === -1) {
                usleep(10000);
            }

        } while (microtime(true) < $deadline);

    } finally {
        $db->rollBack();
    }

    echo 'SIMULTANEOUS_LOCKING_QUERIES='
        . ($overlap ? '2' : 'NOT_CONFIRMED') . "\n";

    $deadline = microtime(true) + 20;

    do {
        if (curl_multi_exec($multi, $running) !== CURLM_OK) {
            throw new RuntimeException('Parallel execution failed.');
        }

        while ($message = curl_multi_info_read($multi)) {
            $results[spl_object_id($message['handle'])]
                = $message['result'];
        }

        if ($running > 0) {
            if (curl_multi_select($multi, 0.1) === -1) {
                usleep(10000);
            }
        }

    } while ($running > 0 && microtime(true) < $deadline);

    if ($running !== 0) {
        throw new RuntimeException('Parallel request timeout.');
    }

    foreach ($clients as $i => $client) {
        $raw = curl_multi_getcontent($client);

        $responses[$i] = [
            'transport' =>
                $results[spl_object_id($client)] ?? -1,

            'verify' =>
                curl_getinfo($client, CURLINFO_SSL_VERIFYRESULT),

            'status' =>
                curl_getinfo($client, CURLINFO_RESPONSE_CODE),

            'body' => substr(
                $raw,
                curl_getinfo($client, CURLINFO_HEADER_SIZE)
            ),
        ];
    }

} finally {
    foreach ($clients as $client) {
        curl_multi_remove_handle($multi, $client);
    }

    curl_multi_close($multi);
}

checkR39(
    $overlap,
    'RACE_BOTH_REQUESTS_REACHED_DATABASE_LOCK'
);

checkR39(
    $responses[0]['transport'] === CURLE_OK
    && $responses[1]['transport'] === CURLE_OK
    && $responses[0]['verify'] === 0
    && $responses[1]['verify'] === 0
    && in_array($responses[0]['status'], [200,303], true)
    && in_array($responses[1]['status'], [200,303], true),
    'RACE_BOTH_HTTPS_TRANSPORTS_VERIFIED'
);

$winners = [];

foreach ($responses as $i => $response) {
    if (
        $response['status'] === 200
        && str_contains(
            $response['body'],
            'MFA activado para tu cuenta ADMIN.'
        )
    ) {
        $winners[] = $i;
    }
}

checkR39(
    count($winners) === 1,
    'RACE_EXACTLY_ONE_MFA_ACTIVATION'
);

$winner = $winners[0];
$loser = 1 - $winner;

checkR39(
    (int)versionD(91003) === (int)$initial + 1,
    'RACE_AUTH_VERSION_INCREMENTED_ONCE'
);

checkR39(
    countsD() === [1,10,0],
    'RACE_EXACTLY_ONE_MFA_AND_TEN_RECOVERY_CODES'
);


// Use independent HTTPS clients after releasing the multi handle.
// Preserve the exact cookie state without performing another login.
$followup = [];

foreach ($clients as $client) {
    $jar = curl_getinfo(
        $client, CURLINFO_COOKIELIST
    );

    if (!is_array($jar) || $jar === []) {
        throw new RuntimeException(
            'Post-race cookie state unavailable.'
        );
    }

    $fresh = clientR39();

    foreach ($jar as $cookie) {
        if (!curl_setopt(
            $fresh, CURLOPT_COOKIELIST, $cookie
        )) {
            throw new RuntimeException(
                'Cookie state transfer failed.'
            );
        }
    }

    $copied = curl_getinfo(
        $fresh, CURLINFO_COOKIELIST
    );

    if (!is_array($copied)) {
        throw new RuntimeException(
            'Transferred cookie state unavailable.'
        );
    }

    sort($jar, SORT_STRING);
    sort($copied, SORT_STRING);

    if ($jar !== $copied) {
        throw new RuntimeException(
            'Cookie state changed during transfer.'
        );
    }

    $followup[] = $fresh;
}

$clients = $followup;

unset($jar, $copied, $cookie);

echo "POST_RACE_COOKIE_STATE=PRESERVED_2_OF_2\n";
echo "POST_RACE_TLS_CLIENTS=RECREATED\n";
echo "POST_RACE_REAUTHENTICATION=NO\n";

checkR39(
    apiD($clients[$winner]) === 200
    && requestR39(
        $clients[$winner], '/sistema.php'
    )['status'] === 200
    && apiD($clients[$loser]) === 401,
    'RACE_ONLY_WINNING_SESSION_AUTHORIZED'
);

$winningCodes = $winner === 0 ? $codes1 : $codes2;

$expectedHashes = array_map(
    'agendaMfaRecoveryHash', $winningCodes
);

$storedHashes = $db->query(
    'SELECT code_hash
     FROM usuario_mfa_recuperacion
     WHERE user_id=91003'
)->fetchAll(PDO::FETCH_COLUMN);

sort($expectedHashes);
sort($storedHashes);

checkR39(
    $storedHashes === $expectedHashes,
    'RACE_ONLY_WINNING_RECOVERY_HASHES_PERSISTED'
);

checkR39(
    apiD($other) === 200
    && versionD(91002) === $otherVersion
    && taskExistsR39($accounts['a']['task_id'], 91001)
    && taskExistsR39($accounts['b']['task_id'], 91002),
    'RACE_OTHER_TENANT_DATA_AND_SESSION_PRESERVED'
);

foreach ([$first,$second,$other] as $client) {
    curl_close($client);
}

unset(
    $codes1, $codes2, $winningCodes,
    $expectedHashes, $storedHashes,
    $responses, $tokens
);

echo "R53_MFA_ACTIVATION_RACE_ASSERTIONS=PASS_{$checks}_TESTS\n";
echo "R53_MFA_ACTIVATION_RACE_TENANT_ISOLATION=PASS\n";
echo "REAL_MFA_SECRETS_USED=NO\n";
echo "RECOVERY_CODES_PRINTED=NO\n";
