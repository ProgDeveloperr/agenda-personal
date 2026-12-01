<?php

if (
    $db->query('SELECT DATABASE()')->fetchColumn()
        !== 'agenda_r39_staging'
    || (int)$accounts['a']['id'] !== 91001
    || (int)$accounts['b']['id'] !== 91002
) {
    throw new RuntimeException('Unsafe notification fixture');
}

$uid = ['a' => 91001, 'b' => 91002];

$clients = [
    'a' => clientR39(),
    'b' => clientR39(),
];

$tokens = [];
$ids = [];
$keys = [];
$markers = [];

function nJson(array $r): array {
    return json_decode(
        $r['body'],
        true,
        512,
        JSON_THROW_ON_ERROR
    );
}

function nRows(PDO $db, int $uid): array {
    $q = $db->prepare(
        'SELECT * FROM notificaciones '
        . 'WHERE user_id=:uid ORDER BY id'
    );
    $q->execute(['uid' => $uid]);
    return $q->fetchAll();
}

function nExclusions(PDO $db, int $uid): array {
    $q = $db->prepare(
        'SELECT * FROM notificaciones_exclusiones_r36j2 '
        . 'WHERE user_id=:uid ORDER BY clave_hash'
    );
    $q->execute(['uid' => $uid]);
    return $q->fetchAll();
}

function nSnapshot(PDO $db, int $uid): array {
    return [
        nRows($db, $uid),
        nExclusions($db, $uid),
    ];
}

function nRow(PDO $db, int $id): ?array {
    $q = $db->prepare(
        'SELECT * FROM notificaciones WHERE id=:id'
    );
    $q->execute(['id' => $id]);

    $row = $q->fetch();

    return $row === false ? null : $row;
}

function nExcluded(PDO $db, int $uid, string $key): bool {
    $q = $db->prepare(
        'SELECT COUNT(*) '
        . 'FROM notificaciones_exclusiones_r36j2 '
        . 'WHERE user_id=:uid AND clave_hash=:hash'
    );
    $q->execute([
        'uid' => $uid,
        'hash' => hash('sha256', $key),
    ]);
    return (int)$q->fetchColumn() === 1;
}

function nPost(
    CurlHandle $client,
    string $token,
    string $action,
    array $fields = [],
    bool $center = false
): array {
    return requestR39(
        $client,
        $center
            ? '/notificaciones.php'
            : '/api/notifications.php',
        array_merge([
            'csrf_token' => $token,
            'action' => $action,
        ], $fields)
    );
}

foreach (['a', 'b'] as $side) {
    $form = requestR39($clients[$side], '/login.php');
    $token = csrfR39($form['body']);

    checkR39(
        $form['status'] === 200
        && $form['verify'] === 0
        && is_string($token),
        "NOTIF_{$side}_LOGIN_FORM"
    );

    $r = requestR39(
        $clients[$side],
        '/login.php',
        [
            'username' => $accounts[$side]['username'],
            'password' => $accounts[$side]['password'],
            'csrf_token' => $token,
        ]
    );

    checkR39(
        $r['status'] === 303,
        "NOTIF_{$side}_LOGIN_ACCEPTED"
    );

    $r = requestR39(
        $clients[$side],
        '/api/notifications.php'
    );

    $p = nJson($r);
    $tokens[$side] = $p['csrf_token'] ?? null;

    checkR39(
        $r['status'] === 200
        && is_string($tokens[$side])
        && strlen($tokens[$side]) === 64,
        "NOTIF_{$side}_AUTHENTICATED"
    );
}

checkR39(
    $tokens['a'] !== $tokens['b'],
    'NOTIF_CSRF_SESSIONS_ISOLATED'
);

checkR39(
    nSnapshot($db, $uid['a']) === [[], []]
    && nSnapshot($db, $uid['b']) === [[], []],
    'NOTIF_FIXTURES_INITIAL_EMPTY'
);

$insert = $db->prepare(
    'INSERT INTO notificaciones '
    . '(user_id,origen,tarea_id,tipo,clave_unica,'
    . 'titulo,mensaje,fecha_objetivo,descartada_at) '
    . "VALUES (:uid,'TAREA',:tid,'R53_TEST',:key,"
    . ':title,:message,CURDATE(),:dismissed)'
);

foreach (['a', 'b'] as $side) {
    $taskId = (int)$accounts[$side]['task_id'];

    checkR39(
        taskExistsR39($taskId, $uid[$side]),
        "NOTIF_{$side}_SOURCE_TASK_VERIFIED"
    );

    $markers[$side] =
        'R53_NOTIF_' . strtoupper($side)
        . '_' . bin2hex(random_bytes(6));

    foreach (['active1', 'active2', 'history'] as $name) {
        $key = $markers[$side] . '_' . $name;

        $insert->execute([
            'uid' => $uid[$side],
            'tid' => $taskId,
            'key' => $key,
            'title' => $key,
            'message' => 'Synthetic ' . $key,
            'dismissed' => $name === 'history'
                ? '2026-01-01 12:00:00'
                : null,
        ]);

        $ids[$side][$name] = (int)$db->lastInsertId();
        $keys[$side][$name] = $key;
    }
}

checkR39(
    count(nRows($db, $uid['a'])) === 3
    && count(nRows($db, $uid['b'])) === 3,
    'NOTIF_SIX_SYNTHETIC_FIXTURES_CREATED'
);

foreach (['a', 'b'] as $side) {
    $other = $side === 'a' ? 'b' : 'a';

    $r = requestR39(
        $clients[$side],
        '/api/notifications.php'
    );

    $p = nJson($r);

    $actualIds = array_map(
        'intval',
        array_column($p['notifications'] ?? [], 'id')
    );

    $expectedIds = [
        $ids[$side]['active1'],
        $ids[$side]['active2'],
    ];

    sort($actualIds);
    sort($expectedIds);

    checkR39(
        $r['status'] === 200
        && $actualIds === $expectedIds
        && str_contains($r['body'], $markers[$side])
        && !str_contains($r['body'], $markers[$other]),
        "NOTIF_{$side}_API_ISOLATED"
    );

    checkR39(
        (int)($p['active_count'] ?? -1) === 2
        && (int)($p['unread_count'] ?? -1) === 2,
        "NOTIF_{$side}_COUNTERS_ISOLATED"
    );

    $r = requestR39(
        $clients[$side],
        '/notificaciones.php?filtro=todas'
    );

    checkR39(
        $r['status'] === 200
        && str_contains($r['body'], $keys[$side]['history'])
        && !str_contains($r['body'], $markers[$other]),
        "NOTIF_{$side}_CENTER_ISOLATED"
    );
}

echo "\n[CROSS-TENANT MUTATIONS]\n";

foreach (['a', 'b'] as $side) {
    $other = $side === 'a' ? 'b' : 'a';

    $beforeA = nSnapshot($db, $uid['a']);
    $beforeB = nSnapshot($db, $uid['b']);

    $operations = [
        ['mark_read', 'active1', false, 200, []],
        ['dismiss', 'active1', false, 200, []],
        ['mark_read', 'active1', true, 303, []],
        ['dismiss', 'active1', true, 303, []],
        ['restore', 'history', true, 303, []],
        ['open', 'active1', true, 404, []],
        [
            'r36j2_delete_one',
            'active1',
            true,
            422,
            ['confirmacion' => 'ELIMINAR_DEFINITIVAMENTE'],
        ],
    ];

    foreach ($operations as [$action, $target, $center, $status, $extra]) {
        $r = nPost(
            $clients[$side],
            $tokens[$side],
            $action,
            array_merge([
                'id' => $ids[$other][$target],
                'user_id' => $uid[$other],
            ], $extra),
            $center
        );

        $channel = $center ? 'CENTER' : 'API';

        checkR39(
            $r['status'] === $status
            && nSnapshot($db, $uid['a']) === $beforeA
            && nSnapshot($db, $uid['b']) === $beforeB
            && !str_contains($r['body'], $markers[$other]),
            "NOTIF_{$side}_FOREIGN_{$channel}_{$action}_DENIED"
        );
    }
}

echo "\n[INVALID REQUESTS]\n";

$beforeA = nSnapshot($db, $uid['a']);
$beforeB = nSnapshot($db, $uid['b']);

$invalid = [
    ['MISSING_CSRF', '', 'mark_read', false, 403, []],
    ['FOREIGN_CSRF', $tokens['b'], 'dismiss', false, 403, []],
    [
        'INVALID_ID',
        $tokens['a'],
        'mark_read',
        false,
        422,
        ['id' => -1],
    ],
    [
        'INVALID_ACTION',
        $tokens['a'],
        'invalid_action',
        false,
        422,
        [],
    ],
    [
        'DELETE_CONFIRMATION_MISSING',
        $tokens['a'],
        'r36j2_delete_one',
        true,
        422,
        [],
    ],
    [
        'HISTORY_CONFIRMATION_MISSING',
        $tokens['a'],
        'r36j2_clear_history',
        true,
        422,
        [],
    ],
    [
        'CENTER_FOREIGN_CSRF',
        $tokens['b'],
        'r36j2_delete_one',
        true,
        403,
        ['confirmacion' => 'ELIMINAR_DEFINITIVAMENTE'],
    ],
];

foreach ($invalid as [$label, $token, $action, $center, $status, $extra]) {
    $r = nPost(
        $clients['a'],
        $token,
        $action,
        array_merge([
            'id' => $ids['a']['active1'],
        ], $extra),
        $center
    );

    checkR39(
        $r['status'] === $status
        && nSnapshot($db, $uid['a']) === $beforeA
        && nSnapshot($db, $uid['b']) === $beforeB,
        "NOTIF_{$label}_REJECTED_AND_PRESERVED"
    );
}

echo "\n[AUTHORIZED OPERATIONS]\n";

foreach (['a', 'b'] as $side) {
    $other = $side === 'a' ? 'b' : 'a';
    $foreign = nSnapshot($db, $uid[$other]);

    $id1 = $ids[$side]['active1'];
    $id2 = $ids[$side]['active2'];
    $history = $ids[$side]['history'];

    $r = nPost(
        $clients[$side],
        $tokens[$side],
        'mark_read',
        ['id' => $id1]
    );

    checkR39(
        $r['status'] === 200
        && nRow($db, $id1)['leida_at'] !== null
        && nRow($db, $id2)['leida_at'] === null
        && nSnapshot($db, $uid[$other]) === $foreign,
        "NOTIF_{$side}_OWN_MARK_READ"
    );

    $r = nPost(
        $clients[$side],
        $tokens[$side],
        'mark_all_read',
        ['user_id' => $uid[$other]]
    );

    $p = nJson($r);

    checkR39(
        $r['status'] === 200
        && nRow($db, $id2)['leida_at'] !== null
        && (int)($p['unread_count'] ?? -1) === 0
        && nSnapshot($db, $uid[$other]) === $foreign,
        "NOTIF_{$side}_MARK_ALL_ISOLATED"
    );

    $r = nPost(
        $clients[$side],
        $tokens[$side],
        'dismiss',
        ['id' => $id1]
    );

    $p = nJson($r);

    checkR39(
        $r['status'] === 200
        && nRow($db, $id1)['descartada_at'] !== null
        && (int)($p['active_count'] ?? -1) === 1
        && nSnapshot($db, $uid[$other]) === $foreign,
        "NOTIF_{$side}_OWN_DISMISS"
    );

    $r = nPost(
        $clients[$side],
        $tokens[$side],
        'restore',
        ['id' => $id1],
        true
    );

    checkR39(
        $r['status'] === 303
        && nRow($db, $id1) !== null
        && nRow($db, $id1)['descartada_at'] === null
        && nSnapshot($db, $uid[$other]) === $foreign,
        "NOTIF_{$side}_OWN_RESTORE"
    );

    $r = nPost(
        $clients[$side],
        $tokens[$side],
        'open',
        ['id' => $id1],
        true
    );

    $expectedLocation =
        '/tareas.php?editar='
        . (int)$accounts[$side]['task_id']
        . '#task-form';

    checkR39(
        $r['status'] === 303
        && str_contains(
            $r['headers'],
            'Location: ' . $expectedLocation
        )
        && nSnapshot($db, $uid[$other]) === $foreign,
        "NOTIF_{$side}_OWN_OPEN_TARGET"
    );

    $r = nPost(
        $clients[$side],
        $tokens[$side],
        'r36j2_delete_one',
        [
            'id' => $history,
            'confirmacion' => 'ELIMINAR_DEFINITIVAMENTE',
        ],
        true
    );

    checkR39(
        $r['status'] === 303
        && nRow($db, $history) === null
        && nExcluded(
            $db,
            $uid[$side],
            $keys[$side]['history']
        )
        && nSnapshot($db, $uid[$other]) === $foreign,
        "NOTIF_{$side}_OWN_PERMANENT_DELETE"
    );

    $r = nPost(
        $clients[$side],
        $tokens[$side],
        'dismiss',
        ['id' => $id1],
        true
    );

    checkR39(
        $r['status'] === 303
        && nRow($db, $id1)['descartada_at'] !== null
        && nSnapshot($db, $uid[$other]) === $foreign,
        "NOTIF_{$side}_HISTORY_FIXTURE_READY"
    );

    $activeBefore = nRow($db, $id2);

    $r = nPost(
        $clients[$side],
        $tokens[$side],
        'r36j2_clear_history',
        [
            'confirmacion' => 'LIMPIAR_HISTORIAL',
            'user_id' => $uid[$other],
        ],
        true
    );

    checkR39(
        $r['status'] === 303
        && nRow($db, $id1) === null
        && nRow($db, $id2) === $activeBefore
        && nSnapshot($db, $uid[$other]) === $foreign,
        "NOTIF_{$side}_CLEAR_HISTORY_ISOLATED"
    );

    checkR39(
        nExcluded($db, $uid[$side], $keys[$side]['active1'])
        && nExcluded($db, $uid[$side], $keys[$side]['history'])
        && !nExcluded(
            $db,
            $uid[$other],
            $keys[$side]['active1']
        )
        && !nExcluded(
            $db,
            $uid[$other],
            $keys[$side]['history']
        ),
        "NOTIF_{$side}_EXCLUSIONS_OWNER_SCOPED"
    );

    checkR39(
        count(nRows($db, $uid[$side])) === 1
        && count(nExclusions($db, $uid[$side])) === 2
        && taskExistsR39(
            (int)$accounts[$side]['task_id'],
            $uid[$side]
        ),
        "NOTIF_{$side}_FINAL_STATE_VERIFIED"
    );
}

checkR39(
    count(nRows($db, $uid['a'])) === 1
    && count(nRows($db, $uid['b'])) === 1
    && count(nExclusions($db, $uid['a'])) === 2
    && count(nExclusions($db, $uid['b'])) === 2,
    'NOTIF_FINAL_BOTH_TENANTS_ISOLATED'
);

foreach ($clients as $client) {
    curl_close($client);
}

echo "R53_NOTIFICATIONS_ASSERTIONS=PASS_{$checks}_TESTS\n";
echo "R53_NOTIFICATIONS_TENANT_ISOLATION=PASS\n";
