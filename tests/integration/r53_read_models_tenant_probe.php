<?php

if (
    $db->query('SELECT DATABASE()')->fetchColumn()
        !== 'agenda_r39_staging'
    || (int)$accounts['a']['id'] !== 91001
    || (int)$accounts['b']['id'] !== 91002
) {
    throw new RuntimeException('Unsafe read model fixture');
}

$uid = ['a' => 91001, 'b' => 91002];

$clients = [
    'a' => clientR39(),
    'b' => clientR39(),
];

$tokens = [];
$subjects = [];
$subjectIds = [];
$tasks = [];
$events = [];
$futureEvents = [];
$eventIds = [];

function readAuditSnapshot(PDO $db, int $uid): array {
    $result = [];

    foreach (['materias', 'tareas', 'eventos_academicos'] as $table) {
        $q = $db->prepare(
            "SELECT * FROM `$table` "
            . 'WHERE user_id=:uid ORDER BY id'
        );

        $q->execute(['uid' => $uid]);
        $result[$table] = $q->fetchAll();
    }

    return $result;
}

function readAuditContains(
    array $response,
    array $expected,
    array $forbidden
): bool {
    if ($response['status'] !== 200 || $response['verify'] !== 0) {
        return false;
    }

    foreach ($expected as $marker) {
        if (!str_contains($response['body'], $marker)) {
            return false;
        }
    }

    foreach ($forbidden as $marker) {
        if (str_contains($response['body'], $marker)) {
            return false;
        }
    }

    return true;
}

function readAuditAverage(PDO $db, int $uid): string {
    $q = $db->prepare(
        'SELECT AVG(nota) FROM eventos_academicos '
        . 'WHERE user_id=:uid AND nota IS NOT NULL'
    );

    $q->execute(['uid' => $uid]);

    $value = $q->fetchColumn();

    if ($value === null || $value === false) {
        return '—';
    }

    return preg_replace(
        '/,00$/',
        '',
        number_format((float)$value, 2, ',', '.')
    );
}

function readAuditRenderedAverage(
    string $html,
    string $label
): ?string {
    $pattern =
        '~<span>\s*'
        . preg_quote($label, '~')
        . '\s*</span>\s*<strong>\s*(.*?)\s*</strong>~su';

    if (preg_match($pattern, $html, $m) !== 1) {
        return null;
    }

    return trim(
        html_entity_decode(
            strip_tags($m[1]),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        )
    );
}

function readAuditSample(string $html): ?array {
    $pattern =
        '~<span>\s*MUESTRA ACTUAL\s*</span>'
        . '\s*<strong>\s*(\d+)\s*/\s*(\d+)'
        . '\s*</strong>~u';

    if (preg_match($pattern, $html, $m) !== 1) {
        return null;
    }

    return [(int)$m[1], (int)$m[2]];
}

function readAuditExpectedSample(PDO $db, int $uid): array {
    $q = $db->prepare(
        'SELECT COUNT(nota) AS graded, COUNT(*) AS total '
        . 'FROM eventos_academicos WHERE user_id=:uid'
    );

    $q->execute(['uid' => $uid]);

    $row = $q->fetch();

    return [(int)$row['graded'], (int)$row['total']];
}

echo "\n[AUTHENTICATED SESSIONS]\n";

foreach (['a', 'b'] as $side) {
    $form = requestR39($clients[$side], '/login.php');
    $token = csrfR39($form['body']);

    checkR39(
        $form['status'] === 200
        && $form['verify'] === 0
        && is_string($token),
        "READ_{$side}_LOGIN_FORM"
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
        "READ_{$side}_LOGIN_ACCEPTED"
    );

    $r = requestR39(
        $clients[$side],
        '/api/quick-add.php'
    );

    $payload = json_decode(
        $r['body'],
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    $tokens[$side] = $payload['csrf_token'] ?? null;

    checkR39(
        $r['status'] === 200
        && is_string($tokens[$side])
        && strlen($tokens[$side]) === 64,
        "READ_{$side}_AUTHENTICATED"
    );
}

checkR39(
    $tokens['a'] !== $tokens['b'],
    'READ_CSRF_SESSIONS_ISOLATED'
);

echo "\n[SYNTHETIC FIXTURES]\n";

$today = new DateTimeImmutable(
    'today',
    new DateTimeZone('America/Argentina/Buenos_Aires')
);

$day = $today->format('Y-m-d');
$month = $today->format('Y-m');

$future = $today->modify('+45 days');
$futureDay = $future->format('Y-m-d');
$futureMonth = $future->format('Y-m');

$insertSubject = $db->prepare(
    'INSERT INTO materias '
    . '(user_id,nombre,codigo,color,activa) '
    . 'VALUES (:uid,:name,NULL,:color,1)'
);

$insertTask = $db->prepare(
    'INSERT INTO tareas '
    . '(user_id,materia_id,titulo,prioridad,estado,fecha_limite) '
    . "VALUES (:uid,:mid,:title,'URGENTE','PENDIENTE',:day)"
);

$insertEvent = $db->prepare(
    'INSERT INTO eventos_academicos '
    . '(user_id,materia_id,titulo,tipo,fecha,estado,nota) '
    . "VALUES (:uid,:mid,:title,'PARCIAL',:day,:state,:grade)"
);

foreach (['a', 'b'] as $side) {
    $suffix =
        strtoupper($side)
        . '_' . bin2hex(random_bytes(6));

    $subjects[$side] = 'R53_SUBJECT_' . $suffix;
    $tasks[$side] = 'R53_TASK_' . $suffix;
    $events[$side] = 'R53_EVENT_' . $suffix;
    $futureEvents[$side] = 'R53_FUTURE_' . $suffix;

    $insertSubject->execute([
        'uid' => $uid[$side],
        'name' => $subjects[$side],
        'color' => '#395a93',
    ]);

    $subjectIds[$side] = (int)$db->lastInsertId();

    $insertTask->execute([
        'uid' => $uid[$side],
        'mid' => $subjectIds[$side],
        'title' => $tasks[$side],
        'day' => $day,
    ]);

    $insertEvent->execute([
        'uid' => $uid[$side],
        'mid' => $subjectIds[$side],
        'title' => $events[$side],
        'day' => $day,
        'state' => 'APROBADO',
        'grade' => $side === 'a' ? 9 : 6,
    ]);

    $eventIds[$side] = (int)$db->lastInsertId();

    $insertEvent->execute([
        'uid' => $uid[$side],
        'mid' => $subjectIds[$side],
        'title' => $futureEvents[$side],
        'day' => $futureDay,
        'state' => 'PENDIENTE',
        'grade' => null,
    ]);

    checkR39(
        $subjectIds[$side] > 0
        && $eventIds[$side] > 0,
        "READ_{$side}_FIXTURES_CREATED"
    );
}

$beforeA = readAuditSnapshot($db, $uid['a']);
$beforeB = readAuditSnapshot($db, $uid['b']);

echo "\n[READ MODEL ISOLATION]\n";

foreach (['a', 'b'] as $side) {
    $other = $side === 'a' ? 'b' : 'a';

    $foreignMarkers = [
        $subjects[$other],
        $tasks[$other],
        $events[$other],
        $futureEvents[$other],
    ];

    $routes = [
        'DASHBOARD' => [
            '/index.php',
            [$subjects[$side], $tasks[$side], $events[$side]],
            $foreignMarkers,
        ],
        'WEEK' => [
            '/semana.php?week=' . $day,
            [$tasks[$side], $events[$side]],
            array_merge($foreignMarkers, [$futureEvents[$side]]),
        ],
        'CALENDAR' => [
            '/calendario.php?mes=' . $month,
            [$events[$side], $subjects[$side]],
            array_merge($foreignMarkers, [$futureEvents[$side]]),
        ],
        'PERFORMANCE' => [
            '/rendimiento.php',
            [$subjects[$side], $events[$side]],
            $foreignMarkers,
        ],
    ];

    foreach ($routes as $name => [$path, $expected, $forbidden]) {
        $r = requestR39($clients[$side], $path);

        checkR39(
            readAuditContains($r, $expected, $forbidden),
            "READ_{$side}_{$name}_ISOLATED"
        );

        $separator = str_contains($path, '?') ? '&' : '?';

        $r = requestR39(
            $clients[$side],
            $path . $separator . 'user_id=' . $uid[$other]
        );

        checkR39(
            readAuditContains($r, $expected, $forbidden),
            "READ_{$side}_{$name}_OWNER_PARAMETER_IGNORED"
        );
    }

    $r = requestR39(
        $clients[$side],
        '/semana.php?week=' . $futureDay
    );

    checkR39(
        readAuditContains(
            $r,
            [$futureEvents[$side]],
            array_merge(
                $foreignMarkers,
                [$events[$side], $tasks[$side]]
            )
        ),
        "READ_{$side}_WEEK_RANGE_ISOLATED"
    );

    $r = requestR39(
        $clients[$side],
        '/calendario.php?mes=' . $futureMonth
    );

    checkR39(
        readAuditContains(
            $r,
            [$futureEvents[$side]],
            array_merge(
                $foreignMarkers,
                [$events[$side]]
            )
        ),
        "READ_{$side}_MONTH_RANGE_ISOLATED"
    );

    $r = requestR39(
        $clients[$side],
        '/semana.php?week=INVALID'
    );

    checkR39(
        readAuditContains(
            $r,
            [$events[$side], $tasks[$side]],
            $foreignMarkers
        ),
        "READ_{$side}_INVALID_WEEK_SAFE_FALLBACK"
    );

    $r = requestR39(
        $clients[$side],
        '/calendario.php?mes=2026-99'
    );

    checkR39(
        readAuditContains(
            $r,
            [$events[$side]],
            $foreignMarkers
        ),
        "READ_{$side}_INVALID_MONTH_SAFE_FALLBACK"
    );
}

echo "\n[AGGREGATE ISOLATION]\n";

$averages = [];
$samples = [];

foreach (['a', 'b'] as $side) {
    $averages[$side] = readAuditAverage($db, $uid[$side]);
    $samples[$side] = readAuditExpectedSample($db, $uid[$side]);

    $home = requestR39($clients[$side], '/index.php');
    $performance = requestR39($clients[$side], '/rendimiento.php');

    checkR39(
        $home['status'] === 200
        && readAuditRenderedAverage(
            $home['body'], 'Promedio'
        ) === $averages[$side],
        "READ_{$side}_DASHBOARD_AVERAGE_CORRECT"
    );

    checkR39(
        $performance['status'] === 200
        && readAuditRenderedAverage(
            $performance['body'], 'Promedio general'
        ) === $averages[$side],
        "READ_{$side}_PERFORMANCE_AVERAGE_CORRECT"
    );

    checkR39(
        readAuditSample($performance['body']) === $samples[$side],
        "READ_{$side}_PERFORMANCE_SAMPLE_CORRECT"
    );
}

checkR39(
    readAuditSnapshot($db, $uid['a']) === $beforeA
    && readAuditSnapshot($db, $uid['b']) === $beforeB,
    'READ_GET_REQUESTS_PRESERVE_DOMAIN_DATA'
);

echo "\n[FOREIGN DATA CHANGE INVARIANCE]\n";

$update = $db->prepare(
    'UPDATE eventos_academicos SET nota=:grade '
    . 'WHERE id=:id AND user_id=:uid'
);

$update->execute([
    'grade' => 10,
    'id' => $eventIds['b'],
    'uid' => $uid['b'],
]);

checkR39(
    $update->rowCount() === 1
    && readAuditAverage($db, $uid['b']) !== $averages['b'],
    'READ_B_SYNTHETIC_GRADE_CHANGED'
);

$extraMarker = 'R53_EXTRA_B_' . bin2hex(random_bytes(6));

$insertEvent->execute([
    'uid' => $uid['b'],
    'mid' => $subjectIds['b'],
    'title' => $extraMarker,
    'day' => $day,
    'state' => 'APROBADO',
    'grade' => 10,
]);

checkR39(
    readAuditExpectedSample($db, $uid['b']) === [
        $samples['b'][0] + 1,
        $samples['b'][1] + 1,
    ],
    'READ_B_SYNTHETIC_SAMPLE_CHANGED'
);

$changedB = readAuditSnapshot($db, $uid['b']);

foreach (['a', 'b'] as $side) {
    $home = requestR39($clients[$side], '/index.php');
    $performance = requestR39($clients[$side], '/rendimiento.php');

    $expectedAverage = readAuditAverage($db, $uid[$side]);
    $expectedSample = readAuditExpectedSample($db, $uid[$side]);

    checkR39(
        $home['status'] === 200
        && readAuditRenderedAverage(
            $home['body'], 'Promedio'
        ) === $expectedAverage,
        "READ_{$side}_DASHBOARD_AFTER_CHANGE"
    );

    checkR39(
        $performance['status'] === 200
        && readAuditRenderedAverage(
            $performance['body'], 'Promedio general'
        ) === $expectedAverage,
        "READ_{$side}_PERFORMANCE_AFTER_CHANGE"
    );

    checkR39(
        readAuditSample($performance['body']) === $expectedSample,
        "READ_{$side}_SAMPLE_AFTER_CHANGE"
    );
}

checkR39(
    readAuditAverage($db, $uid['a']) === $averages['a']
    && readAuditExpectedSample($db, $uid['a']) === $samples['a']
    && readAuditSnapshot($db, $uid['a']) === $beforeA,
    'READ_A_UNAFFECTED_BY_B_DATA_CHANGE'
);

foreach ([
    '/index.php',
    '/semana.php?week=' . $day,
    '/calendario.php?mes=' . $month,
    '/rendimiento.php',
] as $path) {
    $ra = requestR39($clients['a'], $path);
    $rb = requestR39($clients['b'], $path);

    checkR39(
        $ra['status'] === 200
        && $rb['status'] === 200
        && !str_contains($ra['body'], $extraMarker)
        && str_contains($rb['body'], $extraMarker),
        'READ_NEW_B_EVENT_OWNER_ONLY_' . $path
    );
}

checkR39(
    readAuditSnapshot($db, $uid['a']) === $beforeA
    && readAuditSnapshot($db, $uid['b']) === $changedB,
    'READ_FINAL_BOTH_TENANTS_VERIFIED'
);

foreach ($clients as $client) {
    curl_close($client);
}

echo "R53_READ_MODELS_ASSERTIONS=PASS_{$checks}_TESTS\n";
echo "R53_READ_MODELS_TENANT_ISOLATION=PASS\n";
