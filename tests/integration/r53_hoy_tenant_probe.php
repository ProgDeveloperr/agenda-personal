<?php

if (
    $db->query('SELECT DATABASE()')->fetchColumn()
        !== 'agenda_r39_staging'
    || (int)$accounts['a']['id'] !== 91001
    || (int)$accounts['b']['id'] !== 91002
) {
    throw new RuntimeException('Unsafe Hoy fixture');
}

$uid = ['a' => 91001, 'b' => 91002];

$clients = [
    'a' => clientR39(),
    'b' => clientR39(),
];

$tokens = [];
$taskIds = [];
$eventIds = [];
$taskMarkers = [];
$eventMarkers = [];

function hoyAuditSnapshot(PDO $db, int $uid): array {
    $q = $db->prepare(
        'SELECT * FROM tareas '
        . 'WHERE user_id=:uid ORDER BY id'
    );

    $q->execute(['uid' => $uid]);
    $tasks = $q->fetchAll();

    $q = $db->prepare(
        'SELECT * FROM eventos_academicos '
        . 'WHERE user_id=:uid ORDER BY id'
    );

    $q->execute(['uid' => $uid]);

    return [$tasks, $q->fetchAll()];
}

function hoyAuditTask(PDO $db, int $id): array {
    $q = $db->prepare(
        'SELECT * FROM tareas WHERE id=:id'
    );

    $q->execute(['id' => $id]);

    $row = $q->fetch();

    if ($row === false) {
        throw new RuntimeException('Missing synthetic task');
    }

    return $row;
}

function hoyAuditPost(
    CurlHandle $client,
    string $token,
    array $fields
): array {
    return requestR39(
        $client,
        '/hoy.php',
        array_merge([
            'csrf_token' => $token,
            'accion' => 'estado',
        ], $fields)
    );
}

function hoyAuditRedirect(array $r): bool {
    return $r['status'] === 303
        && preg_match(
            '/^Location:\s*\/hoy\.php\s*$/mi',
            $r['headers']
        ) === 1;
}

foreach (['a', 'b'] as $side) {
    $form = requestR39($clients[$side], '/login.php');
    $token = csrfR39($form['body']);

    checkR39(
        $form['status'] === 200
        && $form['verify'] === 0
        && is_string($token),
        "HOY_{$side}_LOGIN_FORM"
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
        "HOY_{$side}_LOGIN_ACCEPTED"
    );

    $r = requestR39(
        $clients[$side],
        '/api/quick-add.php'
    );

    $p = json_decode(
        $r['body'],
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    $tokens[$side] = $p['csrf_token'] ?? null;

    checkR39(
        $r['status'] === 200
        && is_string($tokens[$side])
        && strlen($tokens[$side]) === 64,
        "HOY_{$side}_AUTHENTICATED"
    );
}

checkR39(
    $tokens['a'] !== $tokens['b'],
    'HOY_CSRF_SESSIONS_ISOLATED'
);

echo "\n[SYNTHETIC FIXTURES]\n";

$today = (new DateTimeImmutable(
    'today',
    new DateTimeZone('America/Argentina/Buenos_Aires')
))->format('Y-m-d');

$subjectQuery = $db->prepare(
    'SELECT id FROM materias '
    . 'WHERE user_id=:uid AND activa=1 '
    . 'ORDER BY id LIMIT 1'
);

$insertTask = $db->prepare(
    'INSERT INTO tareas '
    . '(user_id,materia_id,titulo,prioridad,estado,fecha_limite) '
    . "VALUES (:uid,:mid,:title,'URGENTE','PENDIENTE',:day)"
);

$insertEvent = $db->prepare(
    'INSERT INTO eventos_academicos '
    . '(user_id,materia_id,titulo,tipo,fecha,estado) '
    . "VALUES (:uid,:mid,:title,'PARCIAL',:day,'PENDIENTE')"
);

foreach (['a', 'b'] as $side) {
    $subjectQuery->execute(['uid' => $uid[$side]]);
    $mid = (int)$subjectQuery->fetchColumn();

    checkR39(
        $mid > 0,
        "HOY_{$side}_OWN_SUBJECT_AVAILABLE"
    );

    $taskMarkers[$side] =
        'R53_HOY_TASK_' . strtoupper($side)
        . '_' . bin2hex(random_bytes(6));

    $eventMarkers[$side] =
        'R53_HOY_EVENT_' . strtoupper($side)
        . '_' . bin2hex(random_bytes(6));

    $insertTask->execute([
        'uid' => $uid[$side],
        'mid' => $mid,
        'title' => $taskMarkers[$side],
        'day' => $today,
    ]);

    $taskIds[$side] = (int)$db->lastInsertId();

    $insertEvent->execute([
        'uid' => $uid[$side],
        'mid' => $mid,
        'title' => $eventMarkers[$side],
        'day' => $today,
    ]);

    $eventIds[$side] = (int)$db->lastInsertId();

    checkR39(
        $taskIds[$side] > 0
        && $eventIds[$side] > 0
        && (int)hoyAuditTask(
            $db, $taskIds[$side]
        )['user_id'] === $uid[$side],
        "HOY_{$side}_FIXTURES_CREATED"
    );
}

echo "\n[READ ISOLATION]\n";

foreach (['a', 'b'] as $side) {
    $other = $side === 'a' ? 'b' : 'a';

    $r = requestR39(
        $clients[$side],
        '/hoy.php'
    );

    checkR39(
        $r['status'] === 200
        && $r['verify'] === 0
        && str_contains($r['body'], $taskMarkers[$side])
        && !str_contains($r['body'], $taskMarkers[$other]),
        "HOY_{$side}_TASKS_ISOLATED"
    );

    checkR39(
        str_contains($r['body'], $eventMarkers[$side])
        && !str_contains($r['body'], $eventMarkers[$other]),
        "HOY_{$side}_EVENTS_ISOLATED"
    );

    $r = requestR39(
        $clients[$side],
        '/hoy.php?user_id=' . $uid[$other]
    );

    checkR39(
        $r['status'] === 200
        && str_contains($r['body'], $taskMarkers[$side])
        && str_contains($r['body'], $eventMarkers[$side])
        && !str_contains($r['body'], $taskMarkers[$other])
        && !str_contains($r['body'], $eventMarkers[$other]),
        "HOY_{$side}_OWNER_PARAMETER_IGNORED"
    );
}

echo "\n[CROSS-TENANT MUTATIONS]\n";

$beforeA = hoyAuditSnapshot($db, $uid['a']);
$beforeB = hoyAuditSnapshot($db, $uid['b']);

foreach (['a', 'b'] as $side) {
    $other = $side === 'a' ? 'b' : 'a';

    foreach ([
        'EN_PROGRESO',
        'PENDIENTE',
        'COMPLETADA',
    ] as $state) {
        $r = hoyAuditPost(
            $clients[$side],
            $tokens[$side],
            [
                'id' => $taskIds[$other],
                'estado' => $state,
                'user_id' => $uid[$other],
            ]
        );

        checkR39(
            hoyAuditRedirect($r)
            && hoyAuditSnapshot($db, $uid['a']) === $beforeA
            && hoyAuditSnapshot($db, $uid['b']) === $beforeB,
            "HOY_{$side}_FOREIGN_{$state}_DENIED"
        );

        $page = requestR39(
            $clients[$side],
            '/hoy.php'
        );

        checkR39(
            $page['status'] === 200
            && str_contains(
                $page['body'],
                'La tarea ya no existe.'
            )
            && !str_contains(
                $page['body'],
                $taskMarkers[$other]
            ),
            "HOY_{$side}_FOREIGN_{$state}_SAFE_RESPONSE"
        );
    }
}

echo "\n[INVALID REQUESTS]\n";

$invalid = [
    [
        'MISSING_CSRF',
        '',
        [],
        403,
    ],
    [
        'FOREIGN_CSRF',
        $tokens['b'],
        [],
        403,
    ],
    [
        'INVALID_ACTION',
        $tokens['a'],
        ['accion' => 'eliminar'],
        303,
    ],
    [
        'INVALID_STATE',
        $tokens['a'],
        ['estado' => 'INVALIDO'],
        303,
    ],
    [
        'NEGATIVE_ID',
        $tokens['a'],
        ['id' => -1],
        303,
    ],
    [
        'INVALID_ID',
        $tokens['a'],
        ['id' => 'abc'],
        303,
    ],
];

foreach ($invalid as [$label, $token, $fields, $status]) {
    $r = hoyAuditPost(
        $clients['a'],
        $token,
        array_merge([
            'id' => $taskIds['a'],
            'estado' => 'COMPLETADA',
        ], $fields)
    );

    checkR39(
        $r['status'] === $status
        && hoyAuditSnapshot($db, $uid['a']) === $beforeA
        && hoyAuditSnapshot($db, $uid['b']) === $beforeB,
        "HOY_{$label}_REJECTED_AND_PRESERVED"
    );
}

echo "\n[AUTHORIZED STATE TRANSITIONS]\n";

foreach (['a', 'b'] as $side) {
    $other = $side === 'a' ? 'b' : 'a';

    $foreign = hoyAuditSnapshot($db, $uid[$other]);

    $id = $taskIds[$side];

    $initial = hoyAuditTask($db, $id);

    $ownSnapshot = hoyAuditSnapshot($db, $uid[$side]);

    $ownUnrelated = array_values(array_filter(
        $ownSnapshot[0],
        static fn(array $row): bool => (int)$row['id'] !== $id
    ));

    $transitions = [
        ['START', 'EN_PROGRESO', false],
        ['PAUSE', 'PENDIENTE', false],
        ['COMPLETE', 'COMPLETADA', true],
        ['REOPEN', 'PENDIENTE', false],
    ];

    foreach ($transitions as [$label, $state, $completed]) {
        $r = hoyAuditPost(
            $clients[$side],
            $tokens[$side],
            [
                'id' => $id,
                'estado' => $state,
                'user_id' => $uid[$other],
            ]
        );

        $row = hoyAuditTask($db, $id);

        checkR39(
            hoyAuditRedirect($r)
            && $row['estado'] === $state
            && ($row['completada_at'] !== null) === $completed,
            "HOY_{$side}_OWN_{$label}_PERSISTED"
        );

        checkR39(
            hoyAuditSnapshot($db, $uid[$other]) === $foreign,
            "HOY_{$side}_OWN_{$label}_FOREIGN_DATA_PRESERVED"
        );

        $current = hoyAuditSnapshot($db, $uid[$side]);

        $unrelated = array_values(array_filter(
            $current[0],
            static fn(array $otherRow): bool =>
                (int)$otherRow['id'] !== $id
        ));

        checkR39(
            $unrelated === $ownUnrelated
            && $current[1] === $ownSnapshot[1],
            "HOY_{$side}_OWN_{$label}_UNRELATED_DATA_PRESERVED"
        );

        checkR39(
            $row['titulo'] === $initial['titulo']
            && $row['materia_id'] === $initial['materia_id']
            && $row['user_id'] === $initial['user_id'],
            "HOY_{$side}_OWN_{$label}_IDENTITY_PRESERVED"
        );
    }
}

checkR39(
    hoyAuditTask($db, $taskIds['a'])['estado'] === 'PENDIENTE'
    && hoyAuditTask($db, $taskIds['b'])['estado'] === 'PENDIENTE'
    && hoyAuditTask($db, $taskIds['a'])['completada_at'] === null
    && hoyAuditTask($db, $taskIds['b'])['completada_at'] === null,
    'HOY_FINAL_BOTH_TENANTS_VERIFIED'
);

foreach ($clients as $client) {
    curl_close($client);
}

echo "R53_HOY_ASSERTIONS=PASS_{$checks}_TESTS\n";
echo "R53_HOY_TENANT_ISOLATION=PASS\n";
