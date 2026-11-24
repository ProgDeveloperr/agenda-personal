<?php
declare(strict_types=1);

// ARK3360-R39-H3B2E3
// Existing task HTTP behavior characterization.
// Isolated synthetic database only.

if (
    !isset($db, $accounts, $h3A, $h3B, $h3Ids)
    || !$db instanceof PDO
    || !$h3A instanceof CurlHandle
    || !$h3B instanceof CurlHandle
    || !defined('TEST_DB_R39')
    || TEST_DB_R39 !== 'agenda_r39_staging'
    || $db->query('SELECT DATABASE()')->fetchColumn() !== TEST_DB_R39
    || !function_exists('requestR39')
    || !function_exists('csrfR39')
) {
    throw new RuntimeException(
        'Unsafe R39 task mutation test environment.'
    );
}

$r39H3EChecks = 0;

function r39H3ECheck(bool $condition, string $label): void
{
    global $r39H3EChecks;

    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }

    ++$r39H3EChecks;
    echo "PASS: {$label}\n";
}

function r39H3ECount(int $uid): int
{
    global $db;

    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM tareas WHERE user_id=:uid'
    );
    $stmt->execute(['uid' => $uid]);

    return (int)$stmt->fetchColumn();
}

function r39H3ERow(int $id): ?array
{
    global $db;

    $stmt = $db->prepare(
        'SELECT * FROM tareas WHERE id=:id'
    );
    $stmt->execute(['id' => $id]);

    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? $row : null;
}

function r39H3EFind(int $uid, string $title): ?array
{
    global $db;

    $stmt = $db->prepare(
        'SELECT * FROM tareas '
        . 'WHERE user_id=:uid AND titulo=:title LIMIT 2'
    );

    $stmt->execute([
        'uid' => $uid,
        'title' => $title,
    ]);

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return count($rows) === 1 ? $rows[0] : null;
}

function r39H3ERedirect(array $response): bool
{
    return (int)$response['status'] === 303
        && preg_match(
            '/^Location:\s*\/tareas\.php(?:[?#][^\r\n]*)?\s*$/mi',
            (string)$response['headers']
        ) === 1;
}

function r39H3EPayload(int $materia, string $title): array
{
    return [
        'frecuencia' => 'UNA_VEZ',
        'titulo' => $title,
        'descripcion' => '',
        'prioridad' => 'MEDIA',
        'estado' => 'PENDIENTE',
        'fecha_limite' => '',
        'hora_limite' => '',
        'materia_id' => (string)$materia,
        'evento_id' => '',
    ];
}

function r39H3EPost(
    CurlHandle $client,
    string $csrf,
    string $action,
    int $materia,
    string $title,
    array $extra = []
): array {
    return requestR39(
        $client,
        '/tareas.php',
        array_merge(
            r39H3EPayload($materia, $title),
            [
                'accion' => $action,
                'csrf_token' => $csrf,
            ],
            $extra
        )
    );
}

function r39H3EState(
    CurlHandle $client,
    int $id,
    string $state,
    ?string $csrf
): array {
    $payload = [
        'accion' => 'estado',
        'id' => (string)$id,
        'estado' => $state,
    ];

    if ($csrf !== null) {
        $payload['csrf_token'] = $csrf;
    }

    return requestR39($client, '/tareas.php', $payload);
}

$eUidA = (int)($accounts['a']['id'] ?? 0);
$eUidB = (int)($accounts['b']['id'] ?? 0);
$eMateriaA = (int)($h3Ids['a'] ?? 0);
$eMateriaB = (int)($h3Ids['b'] ?? 0);

$ePageA = requestR39($h3A, '/tareas.php');
$ePageB = requestR39($h3B, '/tareas.php');

$eCsrfA = csrfR39($ePageA['body']);
$eCsrfB = csrfR39($ePageB['body']);

$eOwnership = $db->prepare(
    'SELECT COUNT(*) FROM materias '
    . 'WHERE (id=:a AND user_id=:ua) '
    . 'OR (id=:b AND user_id=:ub)'
);

$eOwnership->execute([
    'a' => $eMateriaA,
    'ua' => $eUidA,
    'b' => $eMateriaB,
    'ub' => $eUidB,
]);

r39H3ECheck(
    $eUidA > 0
    && $eUidB > 0
    && $eUidA !== $eUidB
    && $eMateriaA > 0
    && $eMateriaB > 0
    && (int)$eOwnership->fetchColumn() === 2
    && $ePageA['status'] === 200
    && $ePageB['status'] === 200
    && is_string($eCsrfA)
    && is_string($eCsrfB)
    && $eCsrfA !== $eCsrfB,
    'H3B2E3_SESSIONS_AND_FIXTURES'
);

$eCountA = r39H3ECount($eUidA);
$eCountB = r39H3ECount($eUidB);

$eSuffix = strtoupper(bin2hex(random_bytes(7)));
$eTitleA = 'R39H3E3_A_' . $eSuffix;
$eTitleB = 'R39H3E3_B_' . $eSuffix;
$eBadA = 'R39H3E3_BAD_A_' . $eSuffix;
$eBadB = 'R39H3E3_BAD_B_' . $eSuffix;

// Existing task creation by its owner.

$eResponse = r39H3EPost(
    $h3A, $eCsrfA, 'crear', $eMateriaA, $eTitleA
);
$eTaskA = r39H3EFind($eUidA, $eTitleA);

r39H3ECheck(
    r39H3ERedirect($eResponse)
    && is_array($eTaskA)
    && (int)$eTaskA['user_id'] === $eUidA
    && (int)$eTaskA['materia_id'] === $eMateriaA
    && $eTaskA['serie_id'] === null
    && r39H3ECount($eUidA) === $eCountA + 1,
    'H3B2E3_A_OWN_CREATE'
);

$eResponse = r39H3EPost(
    $h3B, $eCsrfB, 'crear', $eMateriaB, $eTitleB
);
$eTaskB = r39H3EFind($eUidB, $eTitleB);

r39H3ECheck(
    r39H3ERedirect($eResponse)
    && is_array($eTaskB)
    && (int)$eTaskB['user_id'] === $eUidB
    && (int)$eTaskB['materia_id'] === $eMateriaB
    && $eTaskB['serie_id'] === null
    && r39H3ECount($eUidB) === $eCountB + 1,
    'H3B2E3_B_OWN_CREATE'
);

$eIdA = (int)$eTaskA['id'];
$eIdB = (int)$eTaskB['id'];

$eSnapshotA = r39H3ERow($eIdA);
$eSnapshotB = r39H3ERow($eIdB);

// Foreign subject references must be rejected.

$eResponse = r39H3EPost(
    $h3A, $eCsrfA, 'crear', $eMateriaB, $eBadA
);

r39H3ECheck(
    r39H3ERedirect($eResponse)
    && r39H3EFind($eUidA, $eBadA) === null
    && r39H3ECount($eUidA) === $eCountA + 1,
    'H3B2E3_A_FOREIGN_MATERIA_CREATE_DENIED'
);

$eResponse = r39H3EPost(
    $h3B, $eCsrfB, 'crear', $eMateriaA, $eBadB
);

r39H3ECheck(
    r39H3ERedirect($eResponse)
    && r39H3EFind($eUidB, $eBadB) === null
    && r39H3ECount($eUidB) === $eCountB + 1,
    'H3B2E3_B_FOREIGN_MATERIA_CREATE_DENIED'
);

// Cross-tenant updates must preserve both tasks.

$eResponse = r39H3EPost(
    $h3A, $eCsrfA, 'actualizar', $eMateriaA,
    $eTitleA . '_FOREIGN', ['id' => (string)$eIdB]
);

r39H3ECheck(
    r39H3ERedirect($eResponse)
    && r39H3ERow($eIdA) === $eSnapshotA
    && r39H3ERow($eIdB) === $eSnapshotB,
    'H3B2E3_A_FOREIGN_UPDATE_DENIED'
);

$eResponse = r39H3EPost(
    $h3B, $eCsrfB, 'actualizar', $eMateriaB,
    $eTitleB . '_FOREIGN', ['id' => (string)$eIdA]
);

r39H3ECheck(
    r39H3ERedirect($eResponse)
    && r39H3ERow($eIdA) === $eSnapshotA
    && r39H3ERow($eIdB) === $eSnapshotB,
    'H3B2E3_B_FOREIGN_UPDATE_DENIED'
);

// Authorized updates must persist.

$eUpdatedTitleA = $eTitleA . '_UPDATED';

$eResponse = r39H3EPost(
    $h3A, $eCsrfA, 'actualizar', $eMateriaA,
    $eUpdatedTitleA, ['id' => (string)$eIdA]
);

$eUpdatedA = r39H3ERow($eIdA);

r39H3ECheck(
    r39H3ERedirect($eResponse)
    && is_array($eUpdatedA)
    && $eUpdatedA['titulo'] === $eUpdatedTitleA
    && (int)$eUpdatedA['user_id'] === $eUidA
    && (int)$eUpdatedA['materia_id'] === $eMateriaA
    && r39H3ERow($eIdB) === $eSnapshotB,
    'H3B2E3_A_OWN_UPDATE_PERSISTED'
);

$eUpdatedTitleB = $eTitleB . '_UPDATED';

$eResponse = r39H3EPost(
    $h3B, $eCsrfB, 'actualizar', $eMateriaB,
    $eUpdatedTitleB, ['id' => (string)$eIdB]
);

$eUpdatedB = r39H3ERow($eIdB);

r39H3ECheck(
    r39H3ERedirect($eResponse)
    && is_array($eUpdatedB)
    && $eUpdatedB['titulo'] === $eUpdatedTitleB
    && (int)$eUpdatedB['user_id'] === $eUidB
    && (int)$eUpdatedB['materia_id'] === $eMateriaB
    && r39H3ERow($eIdA) === $eUpdatedA,
    'H3B2E3_B_OWN_UPDATE_PERSISTED'
);

// Own task must not be relinked to another user's subject.

$eResponse = r39H3EPost(
    $h3A, $eCsrfA, 'actualizar', $eMateriaB,
    $eUpdatedTitleA . '_BADLINK',
    ['id' => (string)$eIdA]
);

r39H3ECheck(
    r39H3ERedirect($eResponse)
    && r39H3ERow($eIdA) === $eUpdatedA
    && r39H3ERow($eIdB) === $eUpdatedB,
    'H3B2E3_A_FOREIGN_LINK_DENIED'
);

$eResponse = r39H3EPost(
    $h3B, $eCsrfB, 'actualizar', $eMateriaA,
    $eUpdatedTitleB . '_BADLINK',
    ['id' => (string)$eIdB]
);

r39H3ECheck(
    r39H3ERedirect($eResponse)
    && r39H3ERow($eIdA) === $eUpdatedA
    && r39H3ERow($eIdB) === $eUpdatedB,
    'H3B2E3_B_FOREIGN_LINK_DENIED'
);

// Cross-tenant state changes must be denied.

$eResponse = r39H3EState(
    $h3A, $eIdB, 'COMPLETADA', $eCsrfA
);

r39H3ECheck(
    r39H3ERedirect($eResponse)
    && r39H3ERow($eIdA) === $eUpdatedA
    && r39H3ERow($eIdB) === $eUpdatedB,
    'H3B2E3_A_FOREIGN_STATE_DENIED'
);

$eResponse = r39H3EState(
    $h3B, $eIdA, 'COMPLETADA', $eCsrfB
);

r39H3ECheck(
    r39H3ERedirect($eResponse)
    && r39H3ERow($eIdA) === $eUpdatedA
    && r39H3ERow($eIdB) === $eUpdatedB,
    'H3B2E3_B_FOREIGN_STATE_DENIED'
);

// Completing and reopening owned tasks.

$eResponse = r39H3EState(
    $h3A, $eIdA, 'COMPLETADA', $eCsrfA
);
$eCompletedA = r39H3ERow($eIdA);

r39H3ECheck(
    r39H3ERedirect($eResponse)
    && is_array($eCompletedA)
    && $eCompletedA['estado'] === 'COMPLETADA'
    && $eCompletedA['completada_at'] !== null
    && r39H3ERow($eIdB) === $eUpdatedB,
    'H3B2E3_A_OWN_COMPLETE'
);

$eResponse = r39H3EState(
    $h3B, $eIdB, 'COMPLETADA', $eCsrfB
);
$eCompletedB = r39H3ERow($eIdB);

r39H3ECheck(
    r39H3ERedirect($eResponse)
    && is_array($eCompletedB)
    && $eCompletedB['estado'] === 'COMPLETADA'
    && $eCompletedB['completada_at'] !== null
    && r39H3ERow($eIdA) === $eCompletedA,
    'H3B2E3_B_OWN_COMPLETE'
);

$eResponse = r39H3EState(
    $h3A, $eIdA, 'PENDIENTE', $eCsrfA
);
$eReopenedA = r39H3ERow($eIdA);

r39H3ECheck(
    r39H3ERedirect($eResponse)
    && is_array($eReopenedA)
    && $eReopenedA['estado'] === 'PENDIENTE'
    && $eReopenedA['completada_at'] === null
    && r39H3ERow($eIdB) === $eCompletedB,
    'H3B2E3_A_OWN_REOPEN'
);

$eResponse = r39H3EState(
    $h3B, $eIdB, 'PENDIENTE', $eCsrfB
);
$eReopenedB = r39H3ERow($eIdB);

r39H3ECheck(
    r39H3ERedirect($eResponse)
    && is_array($eReopenedB)
    && $eReopenedB['estado'] === 'PENDIENTE'
    && $eReopenedB['completada_at'] === null
    && r39H3ERow($eIdA) === $eReopenedA,
    'H3B2E3_B_OWN_REOPEN'
);

// CSRF isolation on the existing state endpoint.

$eResponse = r39H3EState(
    $h3A, $eIdA, 'COMPLETADA', null
);

r39H3ECheck(
    $eResponse['status'] === 403
    && r39H3ERow($eIdA) === $eReopenedA,
    'H3B2E3_MISSING_CSRF_DENIED'
);

$eResponse = r39H3EState(
    $h3A, $eIdA, 'COMPLETADA', $eCsrfB
);

r39H3ECheck(
    $eResponse['status'] === 403
    && r39H3ERow($eIdA) === $eReopenedA,
    'H3B2E3_FOREIGN_CSRF_DENIED'
);

// Invalid states must preserve the existing record.

$eResponse = r39H3EState(
    $h3A, $eIdA, 'INVALID_R39_STATE', $eCsrfA
);

r39H3ECheck(
    r39H3ERedirect($eResponse)
    && r39H3ERow($eIdA) === $eReopenedA
    && r39H3ERow($eIdB) === $eReopenedB,
    'H3B2E3_INVALID_STATE_DENIED'
);

// Remove only the synthetic tasks created above.

$eDelete = [
    'accion' => 'r36f_eliminar_tarea',
    'confirmacion' => 'ELIMINAR_DEFINITIVAMENTE',
];

$eResponse = requestR39(
    $h3A,
    '/tareas.php',
    $eDelete + [
        'id' => (string)$eIdA,
        'csrf_token' => $eCsrfA,
    ]
);

r39H3ECheck(
    r39H3ERedirect($eResponse)
    && r39H3ERow($eIdA) === null
    && r39H3ERow($eIdB) === $eReopenedB
    && r39H3ECount($eUidA) === $eCountA,
    'H3B2E3_A_OWN_DELETE'
);

$eResponse = requestR39(
    $h3B,
    '/tareas.php',
    $eDelete + [
        'id' => (string)$eIdB,
        'csrf_token' => $eCsrfB,
    ]
);

r39H3ECheck(
    r39H3ERedirect($eResponse)
    && r39H3ERow($eIdB) === null
    && r39H3ECount($eUidB) === $eCountB,
    'H3B2E3_B_OWN_DELETE'
);

// Restore the synthetic database's original task counts.

r39H3ECheck(
    r39H3ECount($eUidA) === $eCountA
    && r39H3ECount($eUidB) === $eCountB
    && r39H3EFind($eUidA, $eBadA) === null
    && r39H3EFind($eUidB, $eBadB) === null
    && r39H3ERow($eIdA) === null
    && r39H3ERow($eIdB) === null,
    'H3B2E3_FINAL_FIXTURES_PRESERVED'
);

if ($r39H3EChecks !== 23) {
    throw new RuntimeException(
        'Unexpected R39 task HTTP assertion count.'
    );
}

echo "R39_H3B2E3_TASKS=PASS_23_ASSERTIONS\n";
