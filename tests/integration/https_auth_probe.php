<?php
declare(strict_types=1);

// Requests are sent exclusively to TLS loopback within the disposable namespace.
const BASE_R39 = 'https://r39.test.invalid:18443';
const TEST_DB_R39 = 'agenda_r39_staging';

$settings = parse_ini_file('/run/agenda/agenda.env', false, INI_SCANNER_RAW);

if (!is_array($settings)
    || ($settings['DB_NAME'] ?? '') !== TEST_DB_R39
    || ($settings['AGENDA_PUBLIC_HOST'] ?? '') !== 'r39.test.invalid'
    || !in_array(($settings['DB_HOST'] ?? ''), ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('Unsafe test configuration.');
}

$accounts = json_decode(
    (string)file_get_contents('/tmp/r39-h2c3-accounts.json'),
    true,
    512,
    JSON_THROW_ON_ERROR
);

if (!is_array($accounts) || array_keys($accounts) !== ['a', 'b', 'admin']) {
    throw new RuntimeException('Synthetic accounts not available.');
}

require_once '/var/www/app/database.php';

$db = db();

if ($db->query('SELECT DATABASE()')->fetchColumn() !== TEST_DB_R39) {
    throw new RuntimeException('Unexpected test database.');
}

$checks = 0;

function checkR39(bool $ok, string $label): void
{
    global $checks;

    if (!$ok) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }

    $checks++;
    echo "PASS: {$label}\n";
}

function clientR39(): CurlHandle
{
    $c = curl_init();

    if (!$c instanceof CurlHandle) {
        throw new RuntimeException('curl init failed');
    }

    curl_setopt_array($c, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CAINFO => '/tmp/r39-cert.pem',
        CURLOPT_RESOLVE => [
            'r39.test.invalid:18443:127.0.0.1'
        ],
        CURLOPT_PROXY => '',
        CURLOPT_NOPROXY => '*',
        CURLOPT_COOKIEFILE => '',
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
    ]);

    return $c;
}

function requestR39(
    CurlHandle $c,
    string $path,
    ?array $post = null
): array {
    if (!str_starts_with($path, '/')) {
        throw new LogicException('Invalid test URL');
    }

    curl_setopt($c, CURLOPT_URL, BASE_R39 . $path);

    if ($post !== null) {
        curl_setopt($c, CURLOPT_POST, true);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    } else {
        curl_setopt($c, CURLOPT_HTTPGET, true);
    }

    $raw = curl_exec($c);

    if (!is_string($raw)) {
        fwrite(
            STDERR,
            "FAIL: HTTPS_TRANSPORT: " . curl_error($c) . "\n"
        );
        exit(1);
    }

    $size = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);

    return [
        'status' => (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE),
        'verify' => (int)curl_getinfo($c, CURLINFO_SSL_VERIFYRESULT),
        'headers' => substr($raw, 0, $size),
        'body' => substr($raw, $size),
    ];
}

function csrfR39(string $html): ?string
{
    return preg_match(
        '/name="csrf_token"\s+value="([a-f0-9]{64})"/',
        $html,
        $m
    ) === 1 ? $m[1] : null;
}

function taskExistsR39(int $id, int $owner): bool
{
    global $db;

    $q = $db->prepare(
        'SELECT COUNT(*) FROM tareas WHERE id = :id AND user_id = :owner'
    );
    $q->execute([
        'id' => $id,
        'owner' => $owner,
    ]);

    return (int)$q->fetchColumn() === 1;
}

$a = clientR39();
$b = clientR39();
$admin = clientR39();

$loginA = requestR39($a, '/login.php');
$loginB = requestR39($b, '/login.php');
$loginAdmin = requestR39($admin, '/login.php');

checkR39(
    $loginA['status'] === 200,
    'A_LOGIN_GET_200'
);
checkR39(
    $loginB['status'] === 200,
    'B_LOGIN_GET_200'
);
checkR39(
    $loginAdmin['status'] === 200,
    'ADMIN_LOGIN_GET_200'
);

checkR39(
    $loginA['verify'] === 0
    && $loginB['verify'] === 0
    && $loginAdmin['verify'] === 0,
    'TLS_VERIFIED_FOR_THREE_SESSIONS'
);

$tokenA = csrfR39($loginA['body']);
$tokenB = csrfR39($loginB['body']);
$tokenAdmin = csrfR39($loginAdmin['body']);

checkR39(
    $tokenA !== null
    && $tokenB !== null
    && $tokenAdmin !== null
    && count(array_unique([
        $tokenA,
        $tokenB,
        $tokenAdmin,
    ])) === 3,
    'THREE_INDEPENDENT_PREAUTH_CSRF_TOKENS'
);

$bad = requestR39($a, '/login.php', [
    'username' => $accounts['a']['username'],
    'password' => $accounts['a']['password'],
    'csrf_token' => $tokenB,
]);

checkR39(
    $bad['status'] === 200
    && str_contains($bad['body'], 'No se pudo iniciar sesión'),
    'A_VALID_CREDENTIALS_WITH_B_CSRF_REJECTED'
);

$bad = requestR39($b, '/login.php', [
    'username' => $accounts['b']['username'],
    'password' => $accounts['b']['password'],
    'csrf_token' => $tokenA,
]);

checkR39(
    $bad['status'] === 200
    && str_contains($bad['body'], 'No se pudo iniciar sesión'),
    'B_VALID_CREDENTIALS_WITH_A_CSRF_REJECTED'
);

foreach (
    [
        'a' => [$a, $tokenA],
        'b' => [$b, $tokenB],
        'admin' => [$admin, $tokenAdmin],
    ] as $label => [$client, $token]
) {
    $result = requestR39($client, '/login.php', [
        'username' => $accounts[$label]['username'],
        'password' => $accounts[$label]['password'],
        'csrf_token' => $token,
    ]);

    checkR39(
        $result['status'] === 303
        && stripos(
            $result['headers'],
            'Location: /'
        ) !== false,
        strtoupper($label) . '_VALID_LOGIN_303'
    );
}

$searchA = requestR39(
    $a,
    '/api/search.php?q=R39H2C3'
);

$searchB = requestR39(
    $b,
    '/api/search.php?q=R39H2C3'
);

checkR39(
    $searchA['status'] === 200,
    'AUTHENTICATED_A_SEARCH_200'
);
checkR39(
    $searchB['status'] === 200,
    'AUTHENTICATED_B_SEARCH_200'
);

checkR39(
    str_contains(
        $searchA['body'],
        $accounts['a']['marker']
    )
    && !str_contains(
        $searchA['body'],
        $accounts['b']['marker']
    ),
    'A_SEARCH_NO_CROSS_TENANT_LEAK'
);

checkR39(
    str_contains(
        $searchB['body'],
        $accounts['b']['marker']
    )
    && !str_contains(
        $searchB['body'],
        $accounts['a']['marker']
    ),
    'B_SEARCH_NO_CROSS_TENANT_LEAK'
);

$pageA = requestR39($a, '/tareas.php');
$pageB = requestR39($b, '/tareas.php');

$csrfA = csrfR39($pageA['body']);
$csrfB = csrfR39($pageB['body']);

checkR39(
    $pageA['status'] === 200
    && $csrfA !== null
    && str_contains(
        $pageA['body'],
        $accounts['a']['marker']
    )
    && !str_contains(
        $pageA['body'],
        $accounts['b']['marker']
    ),
    'A_PRIVATE_TASK_PAGE_AND_CSRF'
);

checkR39(
    $pageB['status'] === 200
    && $csrfB !== null
    && str_contains(
        $pageB['body'],
        $accounts['b']['marker']
    )
    && !str_contains(
        $pageB['body'],
        $accounts['a']['marker']
    ),
    'B_PRIVATE_TASK_PAGE_AND_CSRF'
);

checkR39(
    $csrfA !== $csrfB
    && $csrfA !== $tokenA
    && $csrfB !== $tokenB,
    'POSTLOGIN_CSRF_ROTATED_AND_ISOLATED'
);

$systemB = requestR39($b, '/sistema.php');

checkR39(
    $systemB['status'] === 403,
    'USER_B_ADMIN_ROUTE_DENIED_403'
);

$systemA = requestR39($a, '/sistema.php');

checkR39(
    $systemA['status'] === 403,
    'USER_A_ADMIN_ROUTE_DENIED_403'
);

$systemAdmin = requestR39(
    $admin,
    '/sistema.php'
);

checkR39(
    $systemAdmin['status'] === 200,
    'SYNTHETIC_ADMIN_ROUTE_ALLOWED_200'
);

$delete = [
    'accion' => 'r36f_eliminar_tarea',
    'id' => (string)$accounts['a']['delete_id'],
    'confirmacion' => 'ELIMINAR_DEFINITIVAMENTE',
];

checkR39(
    taskExistsR39(
        $accounts['a']['delete_id'],
        $accounts['a']['id']
    ),
    'A_DISPOSABLE_DELETE_FIXTURE_PRESENT'
);

$missing = requestR39(
    $a,
    '/tareas.php',
    $delete
);

checkR39(
    $missing['status'] === 403
    && taskExistsR39(
        $accounts['a']['delete_id'],
        $accounts['a']['id']
    ),
    'DELETE_WITHOUT_CSRF_DENIED_AND_PRESERVED'
);

$crossCsrf = requestR39(
    $a,
    '/tareas.php',
    $delete + ['csrf_token' => $csrfB]
);

checkR39(
    $crossCsrf['status'] === 403
    && taskExistsR39(
        $accounts['a']['delete_id'],
        $accounts['a']['id']
    ),
    'DELETE_WITH_OTHER_SESSION_CSRF_DENIED_AND_PRESERVED'
);

$foreignDelete = $delete;
$foreignDelete['id'] = (string)$accounts['b']['task_id'];
$foreignDelete['csrf_token'] = $csrfA;

$foreignResult = requestR39(
    $a,
    '/tareas.php',
    $foreignDelete
);

checkR39(
    $foreignResult['status'] === 303
    && taskExistsR39(
        $accounts['b']['task_id'],
        $accounts['b']['id']
    ),
    'FOREIGN_TASK_DELETE_REJECTED_AND_PRESERVED'
);

$ownDelete = requestR39(
    $a,
    '/tareas.php',
    $delete + ['csrf_token' => $csrfA]
);

checkR39(
    $ownDelete['status'] === 303
    && !taskExistsR39(
        $accounts['a']['delete_id'],
        $accounts['a']['id']
    )
    && taskExistsR39(
        $accounts['b']['task_id'],
        $accounts['b']['id']
    ),
    'OWN_TASK_DELETE_SUCCEEDS_FOREIGN_PRESERVED'
);

$getLogout = requestR39(
    $a,
    '/logout.php'
);

checkR39(
    $getLogout['status'] === 405,
    'AUTHENTICATED_LOGOUT_GET_REJECTED'
);

$logout = requestR39(
    $a,
    '/logout.php',
    ['csrf_token' => $csrfA]
);

checkR39(
    $logout['status'] === 303
    && stripos(
        $logout['headers'],
        'Location: /login.php'
    ) !== false,
    'AUTHENTICATED_LOGOUT_POST_VALID_CSRF'
);

$afterA = requestR39(
    $a,
    '/api/search.php?q=R39H2C3'
);

$afterB = requestR39(
    $b,
    '/api/search.php?q=R39H2C3'
);

checkR39(
    $afterA['status'] === 401,
    'LOGGED_OUT_A_API_DENIED'
);

checkR39(
    $afterB['status'] === 200
    && str_contains(
        $afterB['body'],
        $accounts['b']['marker']
    ),
    'B_SESSION_UNAFFECTED_BY_A_LOGOUT'
);

$afterAdmin = requestR39(
    $admin,
    '/api/search.php?q=R39H2C3'
);

checkR39(
    $afterAdmin['status'] === 200,
    'ADMIN_SESSION_UNAFFECTED_BY_A_LOGOUT'
);


// ARK3360_R39_H2D1_SESSION_REVOCATION_TESTS
// These mutations affect ONLY the disposable MariaDB fixture.

$disableB = $db->prepare(
    'UPDATE usuarios SET activo = 0 '
    . 'WHERE id = :id AND activo = 1'
);

$disableB->execute([
    'id' => $accounts['b']['id'],
]);

checkR39(
    $disableB->rowCount() === 1,
    'B_ACCOUNT_DEACTIVATED_IN_EPHEMERAL_DB'
);

$disabledB = requestR39(
    $b,
    '/api/search.php?q=R39H2C3'
);

checkR39(
    $disabledB['status'] === 401,
    'DISABLED_B_SESSION_REJECTED'
);

$enableB = $db->prepare(
    'UPDATE usuarios SET activo = 1 '
    . 'WHERE id = :id AND activo = 0'
);

$enableB->execute([
    'id' => $accounts['b']['id'],
]);

checkR39(
    $enableB->rowCount() === 1,
    'B_ACCOUNT_REACTIVATED_IN_EPHEMERAL_DB'
);

$oldB = requestR39(
    $b,
    '/api/search.php?q=R39H2C3'
);

checkR39(
    $oldB['status'] === 401,
    'REACTIVATION_DOES_NOT_RESTORE_OLD_SESSION'
);

$downgradeAdmin = $db->prepare(
    "UPDATE usuarios SET rol = 'USER' "
    . "WHERE id = :id AND rol = 'ADMIN'"
);

$downgradeAdmin->execute([
    'id' => $accounts['admin']['id'],
]);

checkR39(
    $downgradeAdmin->rowCount() === 1,
    'ADMIN_ROLE_DOWNGRADED_IN_EPHEMERAL_DB'
);

$deniedAdmin = requestR39(
    $admin,
    '/sistema.php'
);

checkR39(
    $deniedAdmin['status'] === 303
    && stripos(
        $deniedAdmin['headers'],
        'Location: /login.php'
    ) !== false,
    'DOWNGRADED_ADMIN_SESSION_REVOKED_303'
);

$restoreAdmin = $db->prepare(
    "UPDATE usuarios SET rol = 'ADMIN' "
    . "WHERE id = :id AND rol = 'USER'"
);

$restoreAdmin->execute([
    'id' => $accounts['admin']['id'],
]);

checkR39(
    $restoreAdmin->rowCount() === 1,
    'ADMIN_ROLE_RESTORED_IN_EPHEMERAL_DB'
);

$restoredAdmin = requestR39(
    $admin,
    '/sistema.php'
);

checkR39(
    $restoredAdmin['status'] === 303
    && stripos(
        $restoredAdmin['headers'],
        'Location: /login.php'
    ) !== false,
    'RESTORED_ROLE_DOES_NOT_RESTORE_OLD_SESSION'
);

// Establish a fresh session before testing password rotation.
$roleLoginForm = requestR39($admin, '/login.php');
$roleLoginToken = csrfR39($roleLoginForm['body']);

if (
    $roleLoginForm['status'] !== 200
    || $roleLoginToken === null
) {
    throw new RuntimeException('Role reauthentication form unavailable.');
}

$roleLogin = requestR39($admin, '/login.php', [
    'username' => $accounts['admin']['username'],
    'password' => $accounts['admin']['password'],
    'csrf_token' => $roleLoginToken,
]);

if (
    $roleLogin['status'] !== 303
    || requestR39($admin, '/sistema.php')['status'] !== 200
) {
    throw new RuntimeException('Role reauthentication failed.');
}

$newPassword = bin2hex(random_bytes(24));

$rotatePassword = $db->prepare(
    'UPDATE usuarios SET password_hash = :hash '
    . 'WHERE id = :id'
);

$rotatePassword->execute([
    'hash' => password_hash(
        $newPassword,
        PASSWORD_BCRYPT
    ),
    'id' => $accounts['admin']['id'],
]);

checkR39(
    $rotatePassword->rowCount() === 1,
    'ADMIN_PASSWORD_ROTATED_IN_EPHEMERAL_DB'
);

$oldAdminApi = requestR39(
    $admin,
    '/api/search.php?q=R39H2C3'
);

checkR39(
    $oldAdminApi['status'] === 401,
    'PASSWORD_CHANGE_INVALIDATES_OLD_SESSION'
);

$oldAdminPage = requestR39(
    $admin,
    '/sistema.php'
);

checkR39(
    $oldAdminPage['status'] === 303,
    'INVALIDATED_ADMIN_PRIVATE_PAGE_DENIED'
);

$newAdminForm = requestR39(
    $admin,
    '/login.php'
);

$newAdminToken = csrfR39(
    $newAdminForm['body']
);

checkR39(
    $newAdminForm['status'] === 200
    && $newAdminToken !== null,
    'ADMIN_CAN_REQUEST_NEW_LOGIN_SESSION'
);

$oldAdminPassword = requestR39(
    $admin,
    '/login.php',
    [
        'username' => $accounts['admin']['username'],
        'password' => $accounts['admin']['password'],
        'csrf_token' => $newAdminToken,
    ]
);

checkR39(
    $oldAdminPassword['status'] === 200
    && str_contains(
        $oldAdminPassword['body'],
        'No se pudo iniciar sesión'
    ),
    'PREVIOUS_ADMIN_PASSWORD_REJECTED'
);

$newAdminLogin = requestR39(
    $admin,
    '/login.php',
    [
        'username' => $accounts['admin']['username'],
        'password' => $newPassword,
        'csrf_token' => $newAdminToken,
    ]
);

checkR39(
    $newAdminLogin['status'] === 303
    && stripos(
        $newAdminLogin['headers'],
        'Location: /'
    ) !== false,
    'NEW_ADMIN_PASSWORD_AUTHENTICATES'
);

// End of R39-H2D1. Original assertions remain unchanged.


// ARK3360_R39_H2D2_SESSION_TIMEOUT_CHARACTERIZATION
// Manipulate only PHP sessions inside the disposable
// container filesystem, never the host's session storage.

function warpSessionR39(
    CurlHandle $client,
    int $expectedUserId,
    string $field,
    int $replacement
): void {
    global $db;

    if (
        $db->query('SELECT DATABASE()')->fetchColumn()
            !== TEST_DB_R39
        || !in_array(
            $field,
            ['auth_last_seen', 'auth_issued_at'],
            true
        )
        || $expectedUserId <= 0
        || $replacement <= 0
    ) {
        throw new RuntimeException(
            'Unsafe session time test environment.'
        );
    }

    $cookies = curl_getinfo(
        $client,
        CURLINFO_COOKIELIST
    );

    if (!is_array($cookies)) {
        throw new RuntimeException(
            'Cannot inspect test cookie jar.'
        );
    }

    $ids = [];

    foreach ($cookies as $cookie) {
        if (!is_string($cookie)) {
            continue;
        }

        $parts = explode("\t", $cookie);

        if (
            count($parts) === 7
            && $parts[5] === 'agenda_session'
            && strtoupper($parts[3]) === 'TRUE'
        ) {
            $ids[] = $parts[6];
        }
    }

    if (count($ids) !== 1) {
        throw new RuntimeException(
            'Expected exactly one Secure test session.'
        );
    }

    $sessionId = $ids[0];

    if (
        preg_match(
            '/\A[A-Za-z0-9,-]{16,128}\z/D',
            $sessionId
        ) !== 1
    ) {
        throw new RuntimeException(
            'Invalid synthetic session identifier.'
        );
    }

    $directory = '/tmp/r39-sessions';
    $path = $directory . '/sess_' . $sessionId;

    if (
        realpath($directory) !== $directory
        || !is_dir($directory)
        || is_link($directory)
        || !is_file($path)
        || is_link($path)
        || realpath($path) !== $path
    ) {
        throw new RuntimeException(
            'Test session file not available.'
        );
    }

    $original = file_get_contents($path);

    if (!is_string($original)) {
        throw new RuntimeException(
            'Cannot read synthetic session.'
        );
    }

    // Fail closed if the session serialization changes.
    if (
        substr_count(
            $original,
            'auth_user_id|i:' . $expectedUserId . ';'
        ) !== 1
        || substr_count(
            $original,
            'auth_password_fingerprint|s:64:'
        ) !== 1
    ) {
        throw new RuntimeException(
            'Unexpected authenticated session format.'
        );
    }

    $pattern = '/'
        . preg_quote($field, '/')
        . '\|i:[0-9]+;/';

    if (
        preg_match_all(
            $pattern,
            $original,
            $matches
        ) !== 1
    ) {
        throw new RuntimeException(
            'Session timestamp not unique.'
        );
    }

    $updated = preg_replace(
        $pattern,
        $field . '|i:' . $replacement . ';',
        $original,
        1
    );

    if (
        !is_string($updated)
        || $updated === $original
    ) {
        throw new RuntimeException(
            'Session timestamp mutation failed.'
        );
    }

    $bytes = file_put_contents(
        $path,
        $updated,
        LOCK_EX
    );

    if ($bytes !== strlen($updated)) {
        throw new RuntimeException(
            'Test session mutation incomplete.'
        );
    }

    if (file_get_contents($path) !== $updated) {
        throw new RuntimeException(
            'Session mutation verification failed.'
        );
    }
}

// B was previously deactivated and reactivated.
// Its original session must remain unusable.
// Establish a new authenticated session.

$bLoginForm = requestR39(
    $b,
    '/login.php'
);

$bLoginToken = csrfR39(
    $bLoginForm['body']
);

checkR39(
    $bLoginForm['status'] === 200
    && $bLoginToken !== null,
    'B_REAUTH_LOGIN_FORM_READY'
);

$bReauth = requestR39(
    $b,
    '/login.php',
    [
        'username' => $accounts['b']['username'],
        'password' => $accounts['b']['password'],
        'csrf_token' => $bLoginToken,
    ]
);

checkR39(
    $bReauth['status'] === 303,
    'B_REAUTH_LOGIN_SUCCEEDED'
);

$bBeforeTimeout = requestR39(
    $b,
    '/api/search.php?q=R39H2C3'
);

checkR39(
    $bBeforeTimeout['status'] === 200
    && str_contains(
        $bBeforeTimeout['body'],
        $accounts['b']['marker']
    ),
    'B_ACTIVE_SESSION_BEFORE_IDLE_TIMEOUT'
);

// Reauthenticate A after its earlier explicit logout.

$aLoginForm = requestR39(
    $a,
    '/login.php'
);

$aLoginToken = csrfR39(
    $aLoginForm['body']
);

checkR39(
    $aLoginForm['status'] === 200
    && $aLoginToken !== null,
    'A_REAUTH_LOGIN_FORM_READY'
);

$aReauth = requestR39(
    $a,
    '/login.php',
    [
        'username' => $accounts['a']['username'],
        'password' => $accounts['a']['password'],
        'csrf_token' => $aLoginToken,
    ]
);

checkR39(
    $aReauth['status'] === 303,
    'A_REAUTH_LOGIN_SUCCEEDED'
);

$aBeforeTimeout = requestR39(
    $a,
    '/api/search.php?q=R39H2C3'
);

checkR39(
    $aBeforeTimeout['status'] === 200
    && str_contains(
        $aBeforeTimeout['body'],
        $accounts['a']['marker']
    ),
    'A_ACTIVE_SESSION_BEFORE_FUTURE_TIMESTAMP_TEST'
);

// Idle timeout: 30 minutes + a safety margin.

warpSessionR39(
    $b,
    $accounts['b']['id'],
    'auth_last_seen',
    time() - 1900
);

checkR39(
    true,
    'B_IDLE_TIMESTAMP_EXPIRED_IN_TMPFS'
);

$bExpired = requestR39(
    $b,
    '/api/search.php?q=R39H2C3'
);

checkR39(
    $bExpired['status'] === 401,
    'B_IDLE_TIMEOUT_REJECTED_401'
);

$bExpiredPage = requestR39(
    $b,
    '/tareas.php'
);

checkR39(
    $bExpiredPage['status'] === 303,
    'B_IDLE_TIMEOUT_PRIVATE_PAGE_REJECTED'
);

$adminStillActive = requestR39(
    $admin,
    '/api/search.php?q=R39H2C3'
);

checkR39(
    $adminStillActive['status'] === 200,
    'ADMIN_SESSION_UNAFFECTED_BY_B_TIMEOUT'
);

// Reject timestamps in the future.

warpSessionR39(
    $a,
    $accounts['a']['id'],
    'auth_last_seen',
    time() + 120
);

checkR39(
    true,
    'A_FUTURE_TIMESTAMP_INJECTED_IN_TMPFS'
);

$aFuture = requestR39(
    $a,
    '/api/search.php?q=R39H2C3'
);

checkR39(
    $aFuture['status'] === 401,
    'A_FUTURE_TIMESTAMP_REJECTED_401'
);

// Absolute session lifetime: 12 hours + margin.

warpSessionR39(
    $admin,
    $accounts['admin']['id'],
    'auth_issued_at',
    time() - 43300
);

checkR39(
    true,
    'ADMIN_ABSOLUTE_TIMESTAMP_EXPIRED_IN_TMPFS'
);

$adminExpired = requestR39(
    $admin,
    '/api/search.php?q=R39H2C3'
);

checkR39(
    $adminExpired['status'] === 401,
    'ADMIN_ABSOLUTE_TIMEOUT_REJECTED_401'
);

$adminExpiredPage = requestR39(
    $admin,
    '/sistema.php'
);

checkR39(
    $adminExpiredPage['status'] === 303,
    'ADMIN_ABSOLUTE_TIMEOUT_PRIVATE_PAGE_REJECTED'
);

checkR39(
    $checks === 59,
    'TIMEOUT_ASSERTION_COUNT_CONTRACT'
);

// End of R39-H2D2 timeout characterization.


// R39_H2E1_ADMIN_MFA_TESTS -- disposable MariaDB only.
require_once '/var/www/app/mfa_auth.php';
require_once '/var/www/app/mfa_storage.php';
require_once '/var/www/app/mfa_totp.php';

function mfaStepR39(int $id): int {
    global $db;

    $q = $db->prepare(
        'SELECT last_used_step FROM usuario_mfa '
        . 'WHERE user_id = :id'
    );

    $q->execute(['id' => $id]);
    $value = $q->fetchColumn();

    if ($value === false) {
        throw new RuntimeException(
            'Synthetic MFA record unavailable.'
        );
    }

    return (int)$value;
}

function mfaPendingLoginR39(
    CurlHandle $client,
    array $account
): array {
    $form = requestR39($client, '/login.php');
    $token = csrfR39($form['body']);

    if (
        $form['status'] !== 200
        || !is_string($token)
    ) {
        throw new RuntimeException(
            'MFA login form failed.'
        );
    }

    return requestR39(
        $client,
        '/login.php',
        [
            'username' => $account['username'],
            'password' => $account['password'],
            'csrf_token' => $token,
        ]
    );
}

// Reauthenticate synthetic ADMIN before activating MFA.

$adminFreshForm = requestR39(
    $admin,
    '/login.php'
);

$adminFreshToken = csrfR39(
    $adminFreshForm['body']
);

checkR39(
    $adminFreshForm['status'] === 200
    && $adminFreshToken !== null,
    'MFA_ADMIN_PREACTIVATION_FORM_READY'
);

$adminFresh = requestR39(
    $admin,
    '/login.php',
    [
        'username' => $accounts['admin']['username'],
        'password' => $newPassword,
        'csrf_token' => $adminFreshToken,
    ]
);

checkR39(
    $adminFresh['status'] === 303
    && stripos(
        $adminFresh['headers'],
        'Location: /'
    ) !== false,
    'MFA_ADMIN_PREACTIVATION_LOGIN_ACCEPTED'
);

$adminBefore = requestR39(
    $admin,
    '/api/search.php?q=R39H2C3'
);

checkR39(
    $adminBefore['status'] === 200,
    'MFA_ADMIN_ACCESS_BEFORE_ACTIVATION'
);

checkR39(
    extension_loaded('sodium')
    && strlen(agendaMfaEncryptionKey()) === 32,
    'MFA_SYNTHETIC_ENCRYPTION_KEY_AVAILABLE'
);

// Enable MFA exclusively for the synthetic ADMIN.

$secret = agendaTotpBase32Encode(
    random_bytes(20)
);

$sealed = agendaMfaEncryptSecret(
    $secret
);

$ins = $db->prepare(
    'INSERT INTO usuario_mfa '
    . '(user_id,secret_nonce,secret_cipher,'
    . 'enabled_at,last_used_step) '
    . 'VALUES (:uid,:nonce,:cipher,NOW(),-1)'
);

$ins->bindValue(
    ':uid',
    $accounts['admin']['id'],
    PDO::PARAM_INT
);

$ins->bindValue(
    ':nonce',
    $sealed['nonce'],
    PDO::PARAM_LOB
);

$ins->bindValue(
    ':cipher',
    $sealed['cipher'],
    PDO::PARAM_LOB
);

$ins->execute();

checkR39(
    $ins->rowCount() === 1
    && agendaMfaEnabled(
        $accounts['admin']['id']
    ),
    'MFA_ENABLED_FOR_SYNTHETIC_ADMIN'
);

$oldAdmin = requestR39(
    $admin,
    '/api/search.php?q=R39H2C3'
);

checkR39(
    $oldAdmin['status'] === 401,
    'MFA_ACTIVATION_REVOKES_PREVIOUS_SESSION'
);

// Password must create an MFA-pending session.

$adminMfaForm = requestR39(
    $admin,
    '/login.php'
);

$adminMfaToken = csrfR39(
    $adminMfaForm['body']
);

checkR39(
    $adminMfaForm['status'] === 200
    && $adminMfaToken !== null,
    'MFA_PASSWORD_LOGIN_FORM_READY'
);

$pending = requestR39(
    $admin,
    '/login.php',
    [
        'username' => $accounts['admin']['username'],
        'password' => $newPassword,
        'csrf_token' => $adminMfaToken,
    ]
);

checkR39(
    $pending['status'] === 303
    && stripos(
        $pending['headers'],
        'Location: /mfa-verificar.php'
    ) !== false,
    'MFA_PASSWORD_ONLY_REDIRECTS_TO_CHALLENGE'
);

$pendingApi = requestR39(
    $admin,
    '/api/search.php?q=R39H2C3'
);

checkR39(
    $pendingApi['status'] === 401,
    'MFA_PENDING_API_DENIED'
);

$pendingAdmin = requestR39(
    $admin,
    '/sistema.php'
);

checkR39(
    $pendingAdmin['status'] === 303,
    'MFA_PENDING_ADMIN_DENIED'
);

$challenge = requestR39(
    $admin,
    '/mfa-verificar.php'
);

$challengeToken = csrfR39(
    $challenge['body']
);

checkR39(
    $challenge['status'] === 200
    && $challengeToken !== null,
    'MFA_CHALLENGE_FORM_READY'
);

$step = intdiv(time(), 30);

$validCode = agendaTotpCode(
    $secret,
    $step
);

$crossCsrf = requestR39(
    $admin,
    '/mfa-verificar.php',
    [
        'csrf_token' => $tokenB,
        'code' => $validCode,
    ]
);

checkR39(
    $crossCsrf['status'] === 200
    && mfaStepR39(
        $accounts['admin']['id']
    ) === -1,
    'MFA_CROSS_SESSION_CSRF_REJECTED_NO_CODE_CONSUMED'
);

$invalid = requestR39(
    $admin,
    '/mfa-verificar.php',
    [
        'csrf_token' => $challengeToken,
        'code' => 'INVALID_TOTP',
    ]
);

checkR39(
    $invalid['status'] === 200
    && mfaStepR39(
        $accounts['admin']['id']
    ) === -1,
    'MFA_INVALID_CODE_REJECTED'
);

$valid = requestR39(
    $admin,
    '/mfa-verificar.php',
    [
        'csrf_token' => $challengeToken,
        'code' => $validCode,
    ]
);

checkR39(
    $valid['status'] === 303
    && stripos(
        $valid['headers'],
        'Location: /'
    ) !== false,
    'MFA_VALID_TOTP_AUTHENTICATES'
);

$verifiedAdmin = requestR39(
    $admin,
    '/api/search.php?q=R39H2C3'
);

checkR39(
    $verifiedAdmin['status'] === 200,
    'MFA_VERIFIED_SESSION_CAN_ACCESS_API'
);

checkR39(
    mfaStepR39(
        $accounts['admin']['id']
    ) === $step,
    'MFA_TOTP_LAST_USED_STEP_PERSISTED'
);

// A second login cannot reuse the consumed TOTP step.

$second = clientR39();

$pendingAgain = mfaPendingLoginR39(
    $second,
    [
        'username' => $accounts['admin']['username'],
        'password' => $newPassword,
    ]
);

checkR39(
    $pendingAgain['status'] === 303
    && stripos(
        $pendingAgain['headers'],
        'Location: /mfa-verificar.php'
    ) !== false,
    'MFA_SECOND_LOGIN_REQUIRES_CHALLENGE'
);

$secondForm = requestR39(
    $second,
    '/mfa-verificar.php'
);

$secondToken = csrfR39(
    $secondForm['body']
);

if (
    $secondForm['status'] !== 200
    || $secondToken === null
) {
    throw new RuntimeException(
        'Second challenge unavailable.'
    );
}

$replay = requestR39(
    $second,
    '/mfa-verificar.php',
    [
        'csrf_token' => $secondToken,
        'code' => $validCode,
    ]
);

checkR39(
    $replay['status'] === 200
    && mfaStepR39(
        $accounts['admin']['id']
    ) === $step,
    'MFA_TOTP_REPLAY_REJECTED'
);

// Create a disposable recovery code, storing only its hash.

$recovery = implode(
    '-',
    str_split(
        strtoupper(
            bin2hex(random_bytes(16))
        ),
        4
    )
);

$addRecovery = $db->prepare(
    'INSERT INTO usuario_mfa_recuperacion '
    . '(user_id,code_hash) VALUES (:uid,:hash)'
);

$addRecovery->execute([
    'uid' => $accounts['admin']['id'],
    'hash' => agendaMfaRecoveryHash($recovery),
]);

$recovered = requestR39(
    $second,
    '/mfa-verificar.php',
    [
        'csrf_token' => $secondToken,
        'code' => $recovery,
    ]
);

checkR39(
    $recovered['status'] === 303
    && stripos(
        $recovered['headers'],
        'Location: /'
    ) !== false,
    'MFA_RECOVERY_CODE_AUTHENTICATES_ONCE'
);

$usedRecovery = $db->prepare(
    'SELECT used_at FROM usuario_mfa_recuperacion '
    . 'WHERE user_id=:uid AND code_hash=:hash'
);

$usedRecovery->execute([
    'uid' => $accounts['admin']['id'],
    'hash' => agendaMfaRecoveryHash($recovery),
]);

$usedAt = $usedRecovery->fetchColumn();

checkR39(
    is_string($usedAt) && $usedAt !== '',
    'MFA_RECOVERY_CODE_MARKED_USED'
);

// A third login cannot reuse the same recovery code.

$third = clientR39();

$pendingThird = mfaPendingLoginR39(
    $third,
    [
        'username' => $accounts['admin']['username'],
        'password' => $newPassword,
    ]
);

if ($pendingThird['status'] !== 303) {
    throw new RuntimeException(
        'Third MFA login did not become pending.'
    );
}

$thirdForm = requestR39(
    $third,
    '/mfa-verificar.php'
);

$thirdToken = csrfR39(
    $thirdForm['body']
);

if (
    $thirdForm['status'] !== 200
    || $thirdToken === null
) {
    throw new RuntimeException(
        'Third challenge unavailable.'
    );
}

$recoveryReplay = requestR39(
    $third,
    '/mfa-verificar.php',
    [
        'csrf_token' => $thirdToken,
        'code' => $recovery,
    ]
);

checkR39(
    $recoveryReplay['status'] === 200,
    'MFA_RECOVERY_REPLAY_REJECTED'
);

checkR39(
    mfaStepR39(
        $accounts['admin']['id']
    ) === $step,
    'MFA_REPLAYS_DO_NOT_CHANGE_TOTP_STEP'
);

curl_close($second);
curl_close($third);

// END_R39_H2E1_ADMIN_MFA_TESTS


// R39_H2E2A_TESTS: disposable MFA database only.

function changePendingTimestampR39(
    CurlHandle $client,
    int $uid,
    int $value
): void {
    global $db;

    if (
        $uid !== 91003
        || $value <= 0
        || $db->query('SELECT DATABASE()')->fetchColumn()
            !== TEST_DB_R39
    ) {
        throw new RuntimeException(
            'Unsafe MFA pending test environment.'
        );
    }

    $cookies = curl_getinfo(
        $client,
        CURLINFO_COOKIELIST
    );

    if (!is_array($cookies)) {
        throw new RuntimeException(
            'No test cookie jar.'
        );
    }

    $ids = [];

    foreach ($cookies as $cookie) {
        if (!is_string($cookie)) {
            continue;
        }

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
        || preg_match(
            '/\A[A-Za-z0-9,-]{16,128}\z/D',
            $ids[0]
        ) !== 1
    ) {
        throw new RuntimeException(
            'Unexpected pending session cookie.'
        );
    }

    $folder = '/tmp/r39-sessions';
    $file = $folder . '/sess_' . $ids[0];

    if (
        realpath($folder) !== $folder
        || is_link($folder)
        || !is_file($file)
        || is_link($file)
        || realpath($file) !== $file
    ) {
        throw new RuntimeException(
            'Pending session file unavailable.'
        );
    }

    $raw = file_get_contents($file);

    if (
        !is_string($raw)
        || strlen($raw) > 8192
        || substr_count(
            $raw,
            'mfa_pending_user_id|i:' . $uid . ';'
        ) !== 1
        || str_contains($raw, 'auth_user_id|i:')
        || preg_match_all(
            '/mfa_pending_since\|i:[0-9]+;/',
            $raw
        ) !== 1
    ) {
        throw new RuntimeException(
            'Pending session format changed.'
        );
    }

    $updated = preg_replace(
        '/mfa_pending_since\|i:[0-9]+;/',
        'mfa_pending_since|i:' . $value . ';',
        $raw,
        1
    );

    if (
        !is_string($updated)
        || $updated === $raw
        || file_put_contents(
            $file,
            $updated,
            LOCK_EX
        ) !== strlen($updated)
        || file_get_contents($file) !== $updated
    ) {
        throw new RuntimeException(
            'Pending timestamp mutation failed.'
        );
    }
}

$adminAccountR39 = [
    'username' => $accounts['admin']['username'],
    'password' => $newPassword,
];

$beforeR39 = requestR39(
    $admin,
    '/api/search.php?q=R39H2C3'
);

checkR39(
    $beforeR39['status'] === 200,
    'MFA_EXISTING_ADMIN_SESSION_VALID'
);

// Pending challenge expiration.

$expiredR39 = clientR39();

$startExpiredR39 = mfaPendingLoginR39(
    $expiredR39,
    $adminAccountR39
);

checkR39(
    $startExpiredR39['status'] === 303
    && str_contains(
        $startExpiredR39['headers'],
        '/mfa-verificar.php'
    ),
    'MFA_EXPIRY_PENDING_LOGIN_CREATED'
);

$expFormR39 = requestR39(
    $expiredR39,
    '/mfa-verificar.php'
);

checkR39(
    $expFormR39['status'] === 200
    && csrfR39($expFormR39['body']) !== null,
    'MFA_EXPIRY_CHALLENGE_AVAILABLE'
);

changePendingTimestampR39(
    $expiredR39,
    $accounts['admin']['id'],
    time() - 360
);

checkR39(
    true,
    'MFA_PENDING_TIMESTAMP_EXPIRED_IN_TMPFS'
);

$expDeniedR39 = requestR39(
    $expiredR39,
    '/mfa-verificar.php'
);

checkR39(
    $expDeniedR39['status'] === 303
    && str_contains(
        $expDeniedR39['headers'],
        '/login.php'
    ),
    'MFA_PENDING_OVER_FIVE_MINUTES_EXPIRES'
);

$expApiR39 = requestR39(
    $expiredR39,
    '/api/search.php?q=R39H2C3'
);

checkR39(
    $expApiR39['status'] === 401,
    'MFA_EXPIRED_SESSION_API_DENIED'
);

// Reject future pending timestamps.

$futureR39 = clientR39();

$startFutureR39 = mfaPendingLoginR39(
    $futureR39,
    $adminAccountR39
);

checkR39(
    $startFutureR39['status'] === 303,
    'MFA_FUTURE_TIMESTAMP_PENDING_LOGIN_CREATED'
);

changePendingTimestampR39(
    $futureR39,
    $accounts['admin']['id'],
    time() + 180
);

checkR39(
    true,
    'MFA_FUTURE_TIMESTAMP_INJECTED_IN_TMPFS'
);

$futureDeniedR39 = requestR39(
    $futureR39,
    '/mfa-verificar.php'
);

checkR39(
    $futureDeniedR39['status'] === 303,
    'MFA_FUTURE_PENDING_TIMESTAMP_REJECTED'
);

// Five invalid MFA attempts.

// R39_H2E2A_DETERMINISTIC_LOCKOUT_BASELINE
// H2E1 deliberately tests replaying a consumed recovery
// code. That rejection leaves failed_count = 1.
// A fresh five-attempt scenario must begin at zero.
//
// Only the synthetic database and synthetic ADMIN may
// be modified. Never reset counters in production.

if (
    $db->query('SELECT DATABASE()')->fetchColumn()
        !== TEST_DB_R39
    || $accounts['admin']['id'] !== 91003
) {
    throw new RuntimeException(
        'Unsafe MFA lockout baseline environment.'
    );
}

$baselineQueryR39 = $db->prepare(
    'SELECT failed_count, blocked_until '
    . 'FROM usuario_mfa WHERE user_id = :uid'
);

$baselineQueryR39->execute([
    'uid' => $accounts['admin']['id'],
]);

$baselineRowR39 = $baselineQueryR39->fetch(
    PDO::FETCH_ASSOC
);

if (
    !is_array($baselineRowR39)
    || (int)$baselineRowR39['failed_count'] !== 1
    || $baselineRowR39['blocked_until'] !== null
) {
    throw new RuntimeException(
        'Unexpected MFA pre-lockout counter state.'
    );
}

echo "MFA_PRELOCKOUT_FAILED_COUNT=1\n";

$resetBaselineR39 = $db->prepare(
    'UPDATE usuario_mfa '
    . 'SET failed_count = 0, blocked_until = NULL '
    . 'WHERE user_id = :uid '
    . 'AND failed_count = 1 '
    . 'AND blocked_until IS NULL'
);

$resetBaselineR39->execute([
    'uid' => $accounts['admin']['id'],
]);

if ($resetBaselineR39->rowCount() !== 1) {
    throw new RuntimeException(
        'Synthetic MFA counter reset failed.'
    );
}

$baselineQueryR39->execute([
    'uid' => $accounts['admin']['id'],
]);

$zeroRowR39 = $baselineQueryR39->fetch(
    PDO::FETCH_ASSOC
);

if (
    !is_array($zeroRowR39)
    || (int)$zeroRowR39['failed_count'] !== 0
    || $zeroRowR39['blocked_until'] !== null
) {
    throw new RuntimeException(
        'Synthetic MFA counter reset not persisted.'
    );
}

echo "MFA_PRELOCKOUT_BASELINE=ZERO_VERIFIED\n";

$limiterR39 = clientR39();

$limiterStartR39 = mfaPendingLoginR39(
    $limiterR39,
    $adminAccountR39
);

checkR39(
    $limiterStartR39['status'] === 303,
    'MFA_WRONG_CODE_CHALLENGE_CREATED'
);

$limiterFormR39 = requestR39(
    $limiterR39,
    '/mfa-verificar.php'
);

$limiterCsrfR39 = csrfR39(
    $limiterFormR39['body']
);

checkR39(
    $limiterFormR39['status'] === 200
    && $limiterCsrfR39 !== null,
    'MFA_WRONG_CODE_CHALLENGE_READY'
);

$wrongR39 = [
    'csrf_token' => $limiterCsrfR39,
    'code' => 'INVALID_TOTP',
];

$r1R39 = requestR39(
    $limiterR39,
    '/mfa-verificar.php',
    $wrongR39
);

checkR39(
    $r1R39['status'] === 200,
    'MFA_WRONG_CODE_ATTEMPT_1_DENIED'
);

$r2R39 = requestR39(
    $limiterR39,
    '/mfa-verificar.php',
    $wrongR39
);

checkR39(
    $r2R39['status'] === 200,
    'MFA_WRONG_CODE_ATTEMPT_2_DENIED'
);

$r3R39 = requestR39(
    $limiterR39,
    '/mfa-verificar.php',
    $wrongR39
);

checkR39(
    $r3R39['status'] === 200,
    'MFA_WRONG_CODE_ATTEMPT_3_DENIED'
);

$r4R39 = requestR39(
    $limiterR39,
    '/mfa-verificar.php',
    $wrongR39
);

checkR39(
    $r4R39['status'] === 200,
    'MFA_WRONG_CODE_ATTEMPT_4_DENIED'
);

$r5R39 = requestR39(
    $limiterR39,
    '/mfa-verificar.php',
    $wrongR39
);

checkR39(
    $r5R39['status'] === 303
    && str_contains(
        $r5R39['headers'],
        '/login.php'
    ),
    'MFA_FIFTH_WRONG_CODE_ENDS_PENDING_SESSION'
);

$limitQ = $db->prepare(
    'SELECT failed_count, '
    . '(blocked_until > NOW()) AS locked '
    . 'FROM usuario_mfa WHERE user_id = :uid'
);

$limitQ->execute([
    'uid' => $accounts['admin']['id'],
]);

$limitRowR39 = $limitQ->fetch(PDO::FETCH_ASSOC);

checkR39(
    is_array($limitRowR39)
    && (int)$limitRowR39['failed_count'] === 5
    && (int)$limitRowR39['locked'] === 1,
    'MFA_DATABASE_LOCKOUT_AFTER_FIVE_FAILURES'
);

// Test a valid recovery code while locked.

$blockR39 = clientR39();

$blockStartR39 = mfaPendingLoginR39(
    $blockR39,
    $adminAccountR39
);

checkR39(
    $blockStartR39['status'] === 303,
    'MFA_LOCKED_ACCOUNT_PASSWORD_STILL_PENDING'
);

$blockFormR39 = requestR39(
    $blockR39,
    '/mfa-verificar.php'
);

$blockCsrfR39 = csrfR39(
    $blockFormR39['body']
);

checkR39(
    $blockFormR39['status'] === 200
    && $blockCsrfR39 !== null,
    'MFA_LOCKED_CHALLENGE_READY'
);

$unusedRecoveryR39 = implode(
    '-',
    str_split(
        strtoupper(
            bin2hex(random_bytes(16))
        ),
        4
    )
);

$unusedRecoveryHashR39 = agendaMfaRecoveryHash(
    $unusedRecoveryR39
);

$recoveryInsertR39 = $db->prepare(
    'INSERT INTO usuario_mfa_recuperacion '
    . '(user_id,code_hash) VALUES (:uid,:hash)'
);

$recoveryInsertR39->execute([
    'uid' => $accounts['admin']['id'],
    'hash' => $unusedRecoveryHashR39,
]);

$blockedValidR39 = requestR39(
    $blockR39,
    '/mfa-verificar.php',
    [
        'csrf_token' => $blockCsrfR39,
        'code' => $unusedRecoveryR39,
    ]
);

checkR39(
    $blockedValidR39['status'] === 200,
    'MFA_VALID_RECOVERY_REJECTED_DURING_LOCKOUT'
);

$recoveryQ = $db->prepare(
    'SELECT used_at FROM usuario_mfa_recuperacion '
    . 'WHERE user_id=:uid AND code_hash=:hash'
);

$recoveryQ->execute([
    'uid' => $accounts['admin']['id'],
    'hash' => $unusedRecoveryHashR39,
]);

checkR39(
    $recoveryQ->fetchColumn() === null,
    'MFA_LOCKOUT_DOES_NOT_CONSUME_RECOVERY_CODE'
);

// Unlock only the disposable synthetic database.

$unlockR39 = $db->prepare(
    'UPDATE usuario_mfa SET failed_count=0, '
    . 'blocked_until=NULL '
    . 'WHERE user_id=:uid AND blocked_until > NOW()'
);

$unlockR39->execute([
    'uid' => $accounts['admin']['id'],
]);

checkR39(
    $unlockR39->rowCount() === 1,
    'MFA_SYNTHETIC_LOCKOUT_RESET'
);

$unlockedR39 = requestR39(
    $blockR39,
    '/mfa-verificar.php',
    [
        'csrf_token' => $blockCsrfR39,
        'code' => $unusedRecoveryR39,
    ]
);

checkR39(
    $unlockedR39['status'] === 303
    && str_contains(
        $unlockedR39['headers'],
        'Location: /'
    ),
    'MFA_RECOVERY_SUCCEEDS_AFTER_UNLOCK'
);

$recoveryQ->execute([
    'uid' => $accounts['admin']['id'],
    'hash' => $unusedRecoveryHashR39,
]);

checkR39(
    is_string($recoveryQ->fetchColumn()),
    'MFA_RECOVERY_CODE_USED_AFTER_UNLOCK'
);

$adminAfterR39 = requestR39(
    $admin,
    '/api/search.php?q=R39H2C3'
);

checkR39(
    $adminAfterR39['status'] === 200,
    'MFA_OTHER_VERIFIED_SESSION_UNAFFECTED'
);

foreach (
    [
        $expiredR39,
        $futureR39,
        $limiterR39,
        $blockR39,
    ] as $tempClientR39
) {
    curl_close($tempClientR39);
}

// END_R39_H2E2A_TESTS

require __DIR__ . '/https_tenant_read_probe.php';

if ($checks !== 139) {
    fwrite(
        STDERR,
        "FAIL: ASSERTION_COUNT: actual={$checks}, expected=139\n"
    );
    exit(1);
}

echo "R39_HTTPS_AUTHENTICATED=PASS_139_TESTS\n";

curl_close($a);
curl_close($b);
curl_close($admin);
