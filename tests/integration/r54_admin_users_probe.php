<?php

require_once '/var/www/app/admin_users_service.php';
require_once '/var/www/app/mfa_totp.php';

checkR39(
    $db->query('SELECT DATABASE()')->fetchColumn()
        === 'agenda_r39_staging',
    'R54_DATABASE_ISOLATION'
);

function loginR54(string $label): array
{
    global $accounts;

    $client = clientR39();
    $form = requestR39($client, '/login.php');
    $token = csrfR39($form['body']);

    if ($form['status'] !== 200 || $token === null) {
        throw new RuntimeException('LOGIN_FORM_FAILED');
    }

    $result = requestR39($client, '/login.php', [
        'username' => $accounts[$label]['username'],
        'password' => $accounts[$label]['password'],
        'csrf_token' => $token,
    ]);

    if ($result['status'] !== 303 || $result['verify'] !== 0) {
        throw new RuntimeException('LOGIN_FAILED');
    }

    return [$client, $result];
}

function setupR54(CurlHandle $client, array $data): array
{
    $form = requestR39($client, '/mfa-configurar.php');
    $token = csrfR39($form['body']);

    if ($form['status'] !== 200 || $token === null) {
        throw new RuntimeException('MFA_SETUP_FORM_FAILED');
    }

    return requestR39(
        $client,
        '/mfa-configurar.php',
        $data + ['csrf_token' => $token]
    );
}

$route = '/admin-usuarios.php';

$anonymous = clientR39();

checkR39(
    requestR39($anonymous, $route)['status'] === 303,
    'ANONYMOUS_DENIED'
);

[$ordinary] = loginR54('a');
[$admin] = loginR54('admin');

checkR39(
    requestR39($ordinary, $route)['status'] === 403,
    'ORDINARY_USER_DENIED'
);

checkR39(
    requestR39($admin, $route)['status'] === 403,
    'ADMIN_WITHOUT_MFA_DENIED'
);

$password = $accounts['admin']['password'];

$start = setupR54($admin, [
    'action' => 'start',
    'password' => $password,
]);

checkR39(
    $start['status'] === 200
    && preg_match(
        '/<pre class="mfa-secret">([A-Z2-7]{32})<\/pre>/',
        $start['body'],
        $secret
    ) === 1,
    'REAL_MFA_SETUP_STARTED'
);

$verified = setupR54($admin, [
    'action' => 'verify',
    'code' => agendaTotpCode(
        $secret[1],
        intdiv(time(), 30)
    ),
]);

checkR39(
    $verified['status'] === 200
    && preg_match(
        '/<pre class="mfa-secret mfa-recovery">([^<]+)<\/pre>/',
        $verified['body'],
        $recovery
    ) === 1,
    'REAL_MFA_SETUP_VERIFIED'
);

$codes = preg_split('/\s+/', trim($recovery[1]));

checkR39(
    count($codes) === 10,
    'RECOVERY_CODES_GENERATED'
);

$activated = setupR54($admin, [
    'action' => 'activate',
    'saved' => '1',
    'password' => $password,
]);

checkR39(
    $activated['status'] === 200
    && str_contains(
        $activated['body'],
        'MFA activado para tu cuenta ADMIN.'
    ),
    'MFA_ACTIVATED'
);

[$fresh, $pending] = loginR54('admin');

checkR39(
    stripos(
        $pending['headers'],
        'Location: /mfa-verificar.php'
    ) !== false
    && requestR39($fresh, $route)['status'] === 303,
    'PENDING_MFA_DENIED'
);

$challenge = requestR39($fresh, '/mfa-verificar.php');
$token = csrfR39($challenge['body']);

checkR39(
    $challenge['status'] === 200 && $token !== null,
    'MFA_CHALLENGE_READY'
);

$accepted = requestR39($fresh, '/mfa-verificar.php', [
    'csrf_token' => $token,
    'code' => $codes[0],
]);

checkR39(
    $accepted['status'] === 303
    && requestR39($fresh, $route)['status'] === 200,
    'VERIFIED_MFA_ADMIN_ALLOWED'
);

unset($secret, $codes, $password, $recovery);

$insert = $db->prepare(
    "INSERT INTO usuarios
     (username,nombre,password_hash,rol,activo)
     VALUES (?,?,'SYNTHETIC_NO_LOGIN','USER',?)"
);

for ($i = 1; $i <= 27; $i++) {
    $name = sprintf('R54 Directory %02d', $i);

    if ($i === 1) {
        $name = 'R54 100% <script>r54x</script>';
    }

    if ($i === 2) {
        $name = 'R54 100X literal';
    }

    $insert->execute([
        sprintf('r54_dir_%02d', $i),
        $name,
        $i === 27 ? 0 : 1
    ]);
}

$stateSql = 'SELECT id,activo,rol,auth_version
             FROM usuarios ORDER BY id';

$before = $db->query($stateSql)->fetchAll();

$data = adminUsersList($db, '', 'all', 1);

checkR39(
    (int)$data['summary']['total'] === 30
    && (int)$data['summary']['active'] === 29
    && (int)$data['summary']['inactive'] === 1
    && (int)$data['summary']['admins'] === 1,
    'DIRECTORY_STATISTICS'
);

checkR39(
    count($data['items']) === 25
    && $data['pages'] === 2,
    'FIRST_PAGE_LIMIT'
);

$page2 = adminUsersList($db, '', 'all', 2);

checkR39(
    count($page2['items']) === 5
    && !array_intersect(
        array_column($data['items'], 'id'),
        array_column($page2['items'], 'id')
    ),
    'SECOND_PAGE_NO_DUPLICATES'
);

$inactive = adminUsersList($db, '', 'inactive', 1);

checkR39(
    $inactive['filtered'] === 1
    && $inactive['items'][0]['username'] === 'r54_dir_27',
    'INACTIVE_FILTER'
);

$active = adminUsersList($db, '', 'active', 1);

checkR39(
    $active['filtered'] === 29,
    'ACTIVE_FILTER'
);

$literal = adminUsersList($db, '100%', 'all', 1);

checkR39(
    $literal['filtered'] === 1
    && $literal['items'][0]['username'] === 'r54_dir_01',
    'LITERAL_WILDCARD_SEARCH'
);

$missing = adminUsersList(
    $db, 'R54_NO_SUCH_ACCOUNT', 'all', 1
);

checkR39(
    $missing['filtered'] === 0
    && $missing['items'] === [],
    'EMPTY_SEARCH_RESULTS'
);

$bounded = adminUsersList($db, '', 'all', 99999);

checkR39(
    $bounded['page'] === 2,
    'OUT_OF_RANGE_PAGE_BOUNDED'
);

$allowedFields = [
    'id', 'username', 'nombre', 'rol',
    'activo', 'ultimo_login_at', 'created_at'
];

checkR39(
    array_keys($data['items'][0]) === $allowedFields,
    'SENSITIVE_FIELDS_NOT_SELECTED'
);

$html = requestR39(
    $fresh,
    $route . '?' . http_build_query(['q' => '100%'])
);

checkR39(
    $html['status'] === 200
    && str_contains($html['body'], 'r54_dir_01')
    && !str_contains($html['body'], 'r54_dir_02')
    && str_contains(
        $html['body'],
        '&lt;script&gt;r54x&lt;/script&gt;'
    )
    && !str_contains(
        $html['body'],
        '<script>r54x</script>'
    ),
    'HTTP_SEARCH_AND_XSS_ESCAPE'
);

checkR39(
    stripos($html['headers'], 'Cache-Control: no-store') !== false
    && stripos($html['headers'], 'X-Frame-Options: DENY') !== false
    && stripos($html['headers'], 'Referrer-Policy: no-referrer') !== false
    && stripos($html['headers'], 'Content-Security-Policy:') !== false,
    'PRIVATE_RESPONSE_SECURITY_HEADERS'
);

$second = requestR39($fresh, $route . '?page=2');

checkR39(
    $second['status'] === 200
    && str_contains($second['body'], 'Página 2 de 2'),
    'HTTP_PAGINATION'
);

$deniedPost = requestR39($fresh, $route, [
    'accion' => 'suspender',
    'user_id' => '91001'
]);

checkR39(
    $deniedPost['status'] === 403,
    'POST_WITHOUT_CSRF_DENIED'
);

checkR39(
    $db->query($stateSql)->fetchAll() === $before,
    'USER_STATES_AND_AUTH_VERSIONS_UNCHANGED'
);

checkR39(
    requestR39($ordinary, $route)['status'] === 403,
    'ORDINARY_USER_STILL_DENIED'
);


echo "\n[R54 ADMIN ACCOUNT LIFECYCLE]\n";

function accountR54(int $id): array
{
    global $db;

    $q = $db->prepare(
        'SELECT id,rol,activo,auth_version,password_hash
         FROM usuarios WHERE id=?'
    );
    $q->execute([$id]);

    return $q->fetch(PDO::FETCH_ASSOC);
}

function changeR54(
    CurlHandle $client,
    int $id,
    string $action,
    string $csrf,
    string $confirm = '1'
): array {
    return requestR39($client, '/admin-usuarios.php', [
        'user_id' => (string)$id,
        'accion' => $action,
        'csrf_token' => $csrf,
        'confirm' => $confirm,
    ]);
}

function userApiR54(CurlHandle $client): int
{
    return requestR39(
        $client, '/api/search.php?q=R39H2C3'
    )['status'];
}

[$other] = loginR54('b');

$target = 91001;
$otherId = 91002;
$adminId = 91003;

$initial = accountR54($target);
$otherBefore = accountR54($otherId);
$adminBefore = accountR54($adminId);

$directory = requestR39($fresh, $route);
$adminCsrf = csrfR39($directory['body']);

checkR39(
    $directory['status'] === 200
    && is_string($adminCsrf)
    && userApiR54($ordinary) === 200
    && userApiR54($other) === 200,
    'LIFECYCLE_SESSIONS_READY'
);

checkR39(
    changeR54(
        $ordinary, $target, 'suspend', $adminCsrf
    )['status'] === 403,
    'USER_CANNOT_SUSPEND_ACCOUNTS'
);

checkR39(
    changeR54(
        $fresh, $target, 'suspend', 'invalid'
    )['status'] === 403,
    'INVALID_CSRF_REJECTED'
);

checkR39(
    changeR54(
        $fresh, $target, 'suspend', $adminCsrf, '0'
    )['status'] === 400,
    'EXPLICIT_CONFIRMATION_REQUIRED'
);

checkR39(
    changeR54(
        $fresh, $adminId, 'suspend', $adminCsrf
    )['status'] === 409,
    'ADMIN_SELF_SUSPENSION_DENIED'
);

checkR39(
    changeR54(
        $fresh, $target, 'delete', $adminCsrf
    )['status'] === 400,
    'DESTRUCTIVE_ACTION_NOT_SUPPORTED'
);

checkR39(
    accountR54($target) === $initial
    && accountR54($adminId) === $adminBefore,
    'REJECTED_ACTIONS_PRESERVE_ACCOUNTS'
);

$suspended = changeR54(
    $fresh, $target, 'suspend', $adminCsrf
);

$afterSuspend = accountR54($target);

checkR39(
    $suspended['status'] === 303
    && (int)$afterSuspend['activo'] === 0
    && (int)$afterSuspend['auth_version']
        === (int)$initial['auth_version'] + 1,
    'SUSPENSION_PERSISTED_VERSION_INCREMENTED'
);

checkR39(
    userApiR54($ordinary) === 401,
    'SUSPENSION_REVOKES_EXISTING_SESSION'
);

$disabledLogin = clientR39();
$disabledForm = requestR39($disabledLogin, '/login.php');

$deniedLogin = requestR39(
    $disabledLogin, '/login.php', [
        'username' => $accounts['a']['username'],
        'password' => $accounts['a']['password'],
        'csrf_token' => csrfR39($disabledForm['body']),
    ]
);

checkR39(
    $deniedLogin['status'] === 200
    && userApiR54($disabledLogin) === 401,
    'DISABLED_ACCOUNT_CANNOT_LOGIN'
);

checkR39(
    changeR54(
        $fresh, $target, 'suspend', $adminCsrf
    )['status'] === 409
    && accountR54($target) === $afterSuspend,
    'DUPLICATE_SUSPENSION_REJECTED'
);

$reactivated = changeR54(
    $fresh, $target, 'reactivate', $adminCsrf
);

$afterReactivate = accountR54($target);

checkR39(
    $reactivated['status'] === 303
    && (int)$afterReactivate['activo'] === 1
    && (int)$afterReactivate['auth_version']
        === (int)$afterSuspend['auth_version'] + 1,
    'REACTIVATION_PERSISTED_VERSION_INCREMENTED'
);

checkR39(
    userApiR54($ordinary) === 401,
    'OLD_SESSION_NOT_RESURRECTED'
);

[$newSession] = loginR54('a');
[$secondSession] = loginR54('a');

checkR39(
    userApiR54($newSession) === 200
    && userApiR54($secondSession) === 200,
    'FRESH_LOGIN_AFTER_REACTIVATION'
);

$revoked = changeR54(
    $fresh, $target, 'revoke', $adminCsrf
);

$afterRevoke = accountR54($target);

checkR39(
    $revoked['status'] === 303
    && (int)$afterRevoke['activo'] === 1
    && (int)$afterRevoke['auth_version']
        === (int)$afterReactivate['auth_version'] + 1,
    'EXPLICIT_SESSION_REVOCATION_PERSISTED'
);

checkR39(
    userApiR54($newSession) === 401
    && userApiR54($secondSession) === 401,
    'ALL_PREVIOUS_SESSIONS_REVOKED'
);

[$finalSession] = loginR54('a');

checkR39(
    userApiR54($finalSession) === 200,
    'REVOKED_USER_CAN_AUTHENTICATE_AGAIN'
);

checkR39(
    userApiR54($other) === 200
    && accountR54($otherId) === $otherBefore
    && accountR54($adminId) === $adminBefore
    && requestR39($fresh, $route)['status'] === 200,
    'OTHER_USER_AND_ADMIN_UNAFFECTED'
);

checkR39(
    taskExistsR39($accounts['a']['task_id'], $target)
    && taskExistsR39($accounts['b']['task_id'], $otherId)
    && $afterRevoke['password_hash']
        === $initial['password_hash'],
    'TASKS_AND_CREDENTIALS_PRESERVED'
);

$staleDenied = false;
$beforeStale = accountR54($target);

try {
    adminUsersMutate(
        $db,
        $adminId,
        '1',
        $target,
        'suspend'
    );
} catch (DomainException $e) {
    $staleDenied = true;
}

checkR39(
    $staleDenied
    && accountR54($target) === $beforeStale
    && !$db->inTransaction(),
    'STALE_ADMIN_VERSION_DENIED_AT_TRANSACTION'
);

foreach ([
    $other, $disabledLogin, $newSession,
    $secondSession, $finalSession
] as $client) {
    curl_close($client);
}

echo "R54_ADMIN_MUTATIONS=PASS\n";

echo "\n[R54 ADMINISTRATIVE AUDIT]\n";

$events = adminUsersRecentAudit($db);

checkR39(
    count($events) === 3,
    'EXACTLY_THREE_SUCCESSFUL_ACTIONS_AUDITED'
);

checkR39(
    array_column($events, 'action_name') === [
        'revoke', 'reactivate', 'suspend'
    ],
    'AUDIT_ACTIONS_AND_ORDER'
);

$expectedTransitions = [
    [1, 1, $afterReactivate, $afterRevoke],
    [0, 1, $afterSuspend, $afterReactivate],
    [1, 0, $initial, $afterSuspend]
];

$valid = true;

foreach ($events as $i => $event) {
    [$oldActive, $newActive, $oldRow, $newRow] =
        $expectedTransitions[$i];

    $valid = $valid
        && (int)$event['actor_user_id'] === $adminId
        && (int)$event['target_user_id'] === $target
        && (int)$event['active_before'] === $oldActive
        && (int)$event['active_after'] === $newActive
        && (string)$event['version_before']
            === (string)$oldRow['auth_version']
        && (string)$event['version_after']
            === (string)$newRow['auth_version']
        && !empty($event['created_at_utc']);
}

checkR39(
    $valid,
    'AUDIT_ACTOR_TARGET_AND_TRANSITIONS_VERIFIED'
);

$history = requestR39($fresh, $route);

checkR39(
    $history['status'] === 200
    && str_contains(
        $history['body'],
        'Actividad administrativa'
    )
    && str_contains(
        $history['body'],
        'Revocación de sesiones'
    ),
    'AUDIT_HISTORY_RENDERED'
);

$faultId = (int)$db->query(
    "SELECT id FROM usuarios
     WHERE username='r54_dir_26'"
)->fetchColumn();

checkR39(
    $faultId > 0,
    'ATOMIC_ROLLBACK_FIXTURE_READY'
);

$faultBefore = accountR54($faultId);

// El laboratorio contiene un trigger sintetico
// que rechaza exclusivamente esta insercion de auditoria.
$failure = changeR54(
    $fresh, $faultId, 'revoke', $adminCsrf
);

checkR39(
    $failure['status'] === 503
    && accountR54($faultId) === $faultBefore
    && adminUsersRecentAudit($db) === $events,
    'AUDIT_FAILURE_ROLLS_BACK_ACCOUNT_MUTATION'
);

echo "\n[R54 CONCURRENT ADMINISTRATIVE ACTIONS]\n";

$concurrentId = (int)$db->query(
    "SELECT id FROM usuarios
     WHERE username='r54_dir_25'"
)->fetchColumn();

$concurrentBefore = accountR54($concurrentId);

checkR39(
    $concurrentId > 0
    && (int)$concurrentBefore['activo'] === 1,
    'CONCURRENT_TARGET_READY'
);

$workerCode = <<<'WORKER'
require_once '/var/www/app/database.php';
require_once '/var/www/app/admin_users_service.php';

$pdo = db();

if (
    $pdo->query('SELECT DATABASE()')->fetchColumn()
        !== 'agenda_r39_staging'
) {
    exit(1);
}

$pdo->exec('SET SESSION innodb_lock_wait_timeout=5');

echo "READY\n";
flush();

try {
    adminUsersMutate(
        $pdo,
        (int)$argv[1],
        $argv[2],
        (int)$argv[3],
        'suspend'
    );

    echo "SUCCESS\n";

} catch (DomainException $e) {
    echo "DENIED\n";

} catch (Throwable $e) {
    echo "ERROR\n";
    exit(1);
}
WORKER;

$workers = [];
$outcomes = [];

try {
    $db->beginTransaction();

    $lock = $db->prepare(
        'SELECT id FROM usuarios WHERE id=? FOR UPDATE'
    );

    $lock->execute([$adminId]);
    $lock->fetchColumn();
    $lock->closeCursor();

    for ($i = 0; $i < 2; $i++) {
        $pipes = [];

        $process = proc_open(
            [
                PHP_BINARY, '-r', $workerCode,
                (string)$adminId,
                (string)$adminBefore['auth_version'],
                (string)$concurrentId
            ],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w']
            ],
            $pipes
        );

        if (!is_resource($process)) {
            throw new RuntimeException(
                'CONCURRENT_WORKER_START_FAILED'
            );
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);

        $workers[] = [
            'process' => $process,
            'stdout' => $pipes[1],
            'stderr' => $pipes[2],
            'output' => ''
        ];
    }

    $deadline = microtime(true) + 3;
    $ready = false;

    do {
        $ready = true;

        foreach ($workers as &$worker) {
            $worker['output'] .= stream_get_contents(
                $worker['stdout']
            );

            $ready = $ready
                && $worker['output'] === "READY\n";
        }

        unset($worker);

        if (!$ready) {
            usleep(10000);
        }

    } while (!$ready && microtime(true) < $deadline);

    if (!$ready) {
        throw new RuntimeException(
            'CONCURRENT_WORKERS_NOT_READY'
        );
    }

    usleep(150000);

    foreach ($workers as &$worker) {
        $worker['output'] .= stream_get_contents(
            $worker['stdout']
        );

        if (
            $worker['output'] !== "READY\n"
            || !proc_get_status(
                $worker['process']
            )['running']
        ) {
            throw new RuntimeException(
                'WORKER_NOT_WAITING_ON_LOCK'
            );
        }
    }

    unset($worker);

    echo "CONCURRENT_WORKERS_WAITING=2_OF_2\n";

    $db->commit();

    foreach ($workers as &$worker) {
        stream_set_blocking($worker['stdout'], true);

        $worker['output'] .= stream_get_contents(
            $worker['stdout']
        );

        $stderr = stream_get_contents(
            $worker['stderr']
        );

        fclose($worker['stdout']);
        fclose($worker['stderr']);

        $rc = proc_close($worker['process']);

        if ($rc !== 0 || $stderr !== '') {
            throw new RuntimeException(
                'CONCURRENT_WORKER_FAILED'
            );
        }

        $outcomes[] = trim(
            substr($worker['output'], strlen("READY\n"))
        );
    }

    unset($worker);

} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }

    foreach ($workers as $worker) {
        foreach (['stdout', 'stderr'] as $key) {
            if (is_resource($worker[$key])) {
                fclose($worker[$key]);
            }
        }

        if (is_resource($worker['process'])) {
            proc_terminate($worker['process']);
            proc_close($worker['process']);
        }
    }
}

sort($outcomes);

checkR39(
    $outcomes === ['DENIED', 'SUCCESS'],
    'CONCURRENT_DUPLICATE_ACTION_SERIALIZED'
);

$concurrentAfter = accountR54($concurrentId);
$finalEvents = adminUsersRecentAudit($db);

checkR39(
    (int)$concurrentAfter['activo'] === 0
    && (int)$concurrentAfter['auth_version']
        === (int)$concurrentBefore['auth_version'] + 1,
    'CONCURRENT_MUTATION_APPLIED_EXACTLY_ONCE'
);

checkR39(
    count($finalEvents) === 4
    && (int)$finalEvents[0]['target_user_id']
        === $concurrentId
    && $finalEvents[0]['action_name'] === 'suspend'
    && array_slice($finalEvents, 1) === $events,
    'CONCURRENT_ACTION_AUDITED_EXACTLY_ONCE'
);

checkR39(
    accountR54($target) === $afterRevoke
    && accountR54($otherId) === $otherBefore
    && accountR54($adminId) === $adminBefore
    && accountR54($faultId) === $faultBefore,
    'FINAL_UNRELATED_ACCOUNTS_PRESERVED'
);

echo "R54_ADMIN_AUDIT=PASS\n";
echo "R54_ADMIN_ATOMIC_ROLLBACK=PASS\n";
echo "R54_ADMIN_CONCURRENCY=PASS\n";





echo "\n[R54 PREMIUM UI CONTRACT]\n";

$visual = requestR39($fresh, $route);

checkR39(
    $visual['status'] === 200
    && str_contains(
        $visual['body'],
        '/assets/css/r54-admin-users.css?v='
    )
    && str_contains(
        $visual['body'],
        '/assets/img/zygy-logo-definitivo-r49.webp?v=1'
    )
    && stripos(
        $visual['headers'],
        "img-src 'self'"
    ) !== false,
    'PREMIUM_BRAND_AND_CSP_CONTRACT'
);

checkR39(
    str_contains(
        $visual['body'],
        '<option value="" selected disabled>Elegir acción</option>'
    ),
    'ADMIN_ACTION_NOT_PRESELECTED'
);

$stylesheet = requestR39(
    $fresh,
    '/assets/css/r54-admin-users.css'
);

$r54StylesheetPath = '/var/www/public/assets/css/r54-admin-users.css';
$r54StylesheetBytes = file_get_contents($r54StylesheetPath);
$r54StylesheetDigest = is_string($r54StylesheetBytes) ? hash('sha256', $r54StylesheetBytes) : '';
$r54StylesheetUrl = '/assets/css/r54-admin-users.css?v=' . $r54StylesheetDigest;
$r54StylesheetPage = requestR39($fresh, $route);
$r54StylesheetResponse = requestR39($fresh, $r54StylesheetUrl);
checkR39(
    is_string($r54StylesheetBytes) && $r54StylesheetBytes !== ''
    && $r54StylesheetPage['status'] === 200
    && str_contains($r54StylesheetPage['body'], 'href="' . $r54StylesheetUrl . '"')
    && $r54StylesheetResponse['status'] === 200
    && stripos($r54StylesheetResponse['headers'], 'Content-Type: text/css') !== false
    && $r54StylesheetResponse['body'] === $r54StylesheetBytes,
    'PREMIUM_STYLESHEET_AVAILABLE'
);

echo "R54_PREMIUM_UI_CONTRACT=PASS\n";

echo "\n[R54 DESIGNER UI CONTRACT]\n";
$designer = requestR39($fresh, $route);
$htmlDesigner = $designer['body'];

checkR39(
    $designer['status'] === 200
    && str_contains($htmlDesigner, 'class="hero-saturn"')
    && str_contains($htmlDesigner, 'class="topbar"')
    && str_contains($htmlDesigner, 'class="feed"')
    && !str_contains($htmlDesigner, 'PREVIEW_DISABLED')
    && !str_contains($htmlDesigner, 'form inert')
    && preg_match('/<[^>]+\sstyle\s*=/i', $htmlDesigner) === 0
    && preg_match_all('/<script\b/i', $htmlDesigner) === 2
    && str_contains($htmlDesigner, '<script src="/assets/js/theme-bootstrap.js?v=5b56c5cc8a12a91a068034df8f330da514aa9b6fb46c6e1552f10f18ee0b3ea3" integrity="sha256-W1bFzIoSqRoGgDTfjzMNpRSqm2+0bG4VUvEPGO4LPqM="></script>')
    && str_contains($htmlDesigner, '<script src="/assets/js/theme-switcher.js?v=44bdd90b911d331fe184c029e8a099bf25b8e4e4a295029dae24538df6d0febd" integrity="sha256-RL3ZC5EdMx/hhMAp6KCZvyW45OSilQKdriRTjfbQ/r0=" defer></script>')
    && str_contains($htmlDesigner, 'data-theme="light"')
    && str_contains($htmlDesigner, 'class="app-header-status"')
    && stripos($designer['headers'], "script-src 'sha256-W1bFzIoSqRoGgDTfjzMNpRSqm2+0bG4VUvEPGO4LPqM=' 'sha256-RL3ZC5EdMx/hhMAp6KCZvyW45OSilQKdriRTjfbQ/r0='; script-src-attr 'none';") !== false
    && stripos($designer['headers'], 'unsafe-eval') === false
    && str_contains($htmlDesigner, 'href="/assets/css/r54-admin-users.css?v=' . hash_file('sha256', '/var/www/public/assets/css/r54-admin-users.css') . '"')
    && stripos($designer['headers'], "style-src 'self'") !== false
    && stripos($designer['headers'], "img-src 'self'") !== false
    && stripos($designer['headers'], 'unsafe-inline') === false,
    'DESIGNER_LAYOUT_WITH_STRICT_CSP'
);
checkR39(
    preg_match_all('/<div class="stat stat--[a-z]+">.*?<strong>([0-9]+)<\/strong>/s', $htmlDesigner, $metricValues) === 4
    && $metricValues[1] === ['30','28','2','1']
    && str_contains($htmlDesigner, '<progress max="30" value="28">'),
    'DESIGNER_DYNAMIC_METRICS'
);
$planetResponse = requestR39($fresh, '/assets/img/r54-admin-saturn.webp');
checkR39(
    $planetResponse['status'] === 200
    && substr($planetResponse['body'],0,4) === 'RIFF'
    && substr($planetResponse['body'],8,4) === 'WEBP',
    'DESIGNER_SATURN_LOCAL_ASSET'
);
$adminPage = requestR39($fresh, $route . '?page=2');
checkR39(
    $adminPage['status'] === 200
    && str_contains($adminPage['body'], 'class="protected"')
    && !str_contains($adminPage['body'], 'name="user_id" value="91003"'),
    'DESIGNER_PROTECTED_ADMIN_NO_ACTION_FORM'
);
$emptyPage = requestR39($fresh, $route . '?q=R54_NO_SUCH_ACCOUNT');
checkR39(
    $emptyPage['status'] === 200
    && str_contains($emptyPage['body'], 'No se encontraron usuarios.')
    && !str_contains($emptyPage['body'], 'class="emit-form account-action"'),
    'DESIGNER_EMPTY_SEARCH_SAFE'
);
echo "R54_DESIGNER_UI_CONTRACT=PASS\n";



foreach ([$anonymous, $ordinary, $admin, $fresh] as $client) {
    curl_close($client);
}

echo "R54_ADMIN_USERS_ASSERTIONS=PASS_{$checks}_TESTS\n";
echo "R54_ADMIN_USERS_REGRESSION=PASS\n";
