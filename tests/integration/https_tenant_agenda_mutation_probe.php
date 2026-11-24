<?php
declare(strict_types=1);

// ARK3360-R39-H3B2D2
// Characterization of existing Agenda HTTP mutations.
// Runs only inside the isolated HTTPS test harness.

if (
    !isset($db, $accounts, $h3A, $h3B, $h3Ids)
    || !$db instanceof PDO
    || !$h3A instanceof CurlHandle
    || !$h3B instanceof CurlHandle
    || !defined('TEST_DB_R39')
    || TEST_DB_R39 !== 'agenda_r39_staging'
    || $db->query('SELECT DATABASE()')->fetchColumn() !== TEST_DB_R39
    || (int)($accounts['a']['id'] ?? 0) <= 0
    || (int)($accounts['b']['id'] ?? 0) <= 0
    || (int)$accounts['a']['id'] === (int)$accounts['b']['id']
    || (int)($h3Ids['a'] ?? 0) <= 0
    || (int)($h3Ids['b'] ?? 0) <= 0
    || !function_exists('requestR39')
    || !function_exists('csrfR39')
) {
    throw new RuntimeException(
        'Unsafe Agenda mutation test environment.'
    );
}

$r39AgendaChecks = 0;

function r39AgendaCheck(bool $ok, string $label): void
{
    global $r39AgendaChecks;

    if (!$ok) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }

    ++$r39AgendaChecks;
    echo "PASS: {$label}\n";
}

function r39AgendaCount(int $userId): int
{
    global $db;

    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM eventos_academicos WHERE user_id=:uid'
    );

    $stmt->execute(['uid' => $userId]);

    return (int)$stmt->fetchColumn();
}

function r39AgendaRow(int $id): ?array
{
    global $db;

    $stmt = $db->prepare(
        'SELECT * FROM eventos_academicos WHERE id=:id'
    );

    $stmt->execute(['id' => $id]);

    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? $row : null;
}

function r39AgendaFindTitle(int $userId, string $title): ?array
{
    global $db;

    $stmt = $db->prepare(
        'SELECT * FROM eventos_academicos '
        . 'WHERE user_id=:uid AND titulo=:title LIMIT 2'
    );

    $stmt->execute([
        'uid' => $userId,
        'title' => $title,
    ]);

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return count($rows) === 1 ? $rows[0] : null;
}

function r39AgendaRedirect(array $response): bool
{
    return in_array(
        (int)$response['status'],
        [302, 303],
        true
    ) && preg_match(
        '/^Location:\s*\/agenda\.php(?:[?#][^\r\n]*)?\s*$/mi',
        (string)$response['headers']
    ) === 1;
}

function r39AgendaPayload(int $subjectId, string $title): array
{
    return [
        'materia_id' => (string)$subjectId,
        'titulo' => $title,
        'tipo' => 'PARCIAL',
        'fecha' => '2026-12-15',
        'hora' => '',
        'lugar' => '',
        'descripcion' => '',
        'estado' => 'PENDIENTE',
        'nota' => '',
    ];
}

function r39AgendaPost(
    CurlHandle $client,
    string $token,
    string $action,
    int $subjectId,
    string $title,
    array $extra = []
): array {
    return requestR39(
        $client,
        '/agenda.php',
        array_merge(
            r39AgendaPayload($subjectId, $title),
            [
                'accion' => $action,
                'csrf_token' => $token,
            ],
            $extra
        )
    );
}

// Existing synthetic users and owned subjects.

$agendaUidA = (int)$accounts['a']['id'];
$agendaUidB = (int)$accounts['b']['id'];

$agendaSubjectA = (int)$h3Ids['a'];
$agendaSubjectB = (int)$h3Ids['b'];

$agendaCountBeforeA = r39AgendaCount($agendaUidA);
$agendaCountBeforeB = r39AgendaCount($agendaUidB);

// Validate current HTTPS sessions.

$agendaPageA = requestR39($h3A, '/agenda.php');
$agendaPageB = requestR39($h3B, '/agenda.php');

$agendaTokenA = csrfR39($agendaPageA['body']);
$agendaTokenB = csrfR39($agendaPageB['body']);

r39AgendaCheck(
    $agendaPageA['status'] === 200
    && $agendaPageB['status'] === 200
    && is_string($agendaTokenA)
    && is_string($agendaTokenB)
    && $agendaTokenA !== $agendaTokenB,
    'H3B2D2_FIXTURE_AND_HTTPS_SESSIONS'
);

$agendaSuffix = strtoupper(bin2hex(random_bytes(7)));

$agendaTitleA = 'R39H3B2D2_A_' . $agendaSuffix;
$agendaTitleB = 'R39H3B2D2_B_' . $agendaSuffix;

$agendaBadTitleA = 'R39H3B2D2_BAD_A_' . $agendaSuffix;
$agendaBadTitleB = 'R39H3B2D2_BAD_B_' . $agendaSuffix;

// Authorized creation: user A.

$agendaResponse = r39AgendaPost(
    $h3A,
    $agendaTokenA,
    'crear',
    $agendaSubjectA,
    $agendaTitleA
);

$agendaEventA = r39AgendaFindTitle(
    $agendaUidA,
    $agendaTitleA
);

r39AgendaCheck(
    r39AgendaRedirect($agendaResponse)
    && is_array($agendaEventA)
    && (int)$agendaEventA['materia_id'] === $agendaSubjectA
    && (int)$agendaEventA['user_id'] === $agendaUidA
    && r39AgendaCount($agendaUidA) === $agendaCountBeforeA + 1
    && r39AgendaCount($agendaUidB) === $agendaCountBeforeB,
    'H3B2D2_A_OWN_CREATE'
);

// Authorized creation: user B.

$agendaResponse = r39AgendaPost(
    $h3B,
    $agendaTokenB,
    'crear',
    $agendaSubjectB,
    $agendaTitleB
);

$agendaEventB = r39AgendaFindTitle(
    $agendaUidB,
    $agendaTitleB
);

r39AgendaCheck(
    r39AgendaRedirect($agendaResponse)
    && is_array($agendaEventB)
    && (int)$agendaEventB['materia_id'] === $agendaSubjectB
    && (int)$agendaEventB['user_id'] === $agendaUidB
    && r39AgendaCount($agendaUidB) === $agendaCountBeforeB + 1
    && r39AgendaCount($agendaUidA) === $agendaCountBeforeA + 1,
    'H3B2D2_B_OWN_CREATE'
);

$agendaIdA = (int)$agendaEventA['id'];
$agendaIdB = (int)$agendaEventB['id'];

$agendaSnapshotA = r39AgendaRow($agendaIdA);
$agendaSnapshotB = r39AgendaRow($agendaIdB);

// A must not create an event linked to B's subject.

$agendaResponse = r39AgendaPost(
    $h3A,
    $agendaTokenA,
    'crear',
    $agendaSubjectB,
    $agendaBadTitleA
);

r39AgendaCheck(
    r39AgendaRedirect($agendaResponse)
    && r39AgendaFindTitle($agendaUidA, $agendaBadTitleA) === null
    && r39AgendaCount($agendaUidA) === $agendaCountBeforeA + 1
    && r39AgendaCount($agendaUidB) === $agendaCountBeforeB + 1,
    'H3B2D2_A_CANNOT_CREATE_WITH_B_SUBJECT'
);

// B must not create an event linked to A's subject.

$agendaResponse = r39AgendaPost(
    $h3B,
    $agendaTokenB,
    'crear',
    $agendaSubjectA,
    $agendaBadTitleB
);

r39AgendaCheck(
    r39AgendaRedirect($agendaResponse)
    && r39AgendaFindTitle($agendaUidB, $agendaBadTitleB) === null
    && r39AgendaCount($agendaUidA) === $agendaCountBeforeA + 1
    && r39AgendaCount($agendaUidB) === $agendaCountBeforeB + 1,
    'H3B2D2_B_CANNOT_CREATE_WITH_A_SUBJECT'
);

// Cross-tenant updates using valid CSRF.

$agendaResponse = r39AgendaPost(
    $h3A,
    $agendaTokenA,
    'actualizar',
    $agendaSubjectA,
    $agendaTitleA . '_FOREIGN',
    ['id' => (string)$agendaIdB]
);

r39AgendaCheck(
    r39AgendaRedirect($agendaResponse)
    && r39AgendaRow($agendaIdA) === $agendaSnapshotA
    && r39AgendaRow($agendaIdB) === $agendaSnapshotB,
    'H3B2D2_A_CANNOT_UPDATE_B_EVENT'
);

$agendaResponse = r39AgendaPost(
    $h3B,
    $agendaTokenB,
    'actualizar',
    $agendaSubjectB,
    $agendaTitleB . '_FOREIGN',
    ['id' => (string)$agendaIdA]
);

r39AgendaCheck(
    r39AgendaRedirect($agendaResponse)
    && r39AgendaRow($agendaIdA) === $agendaSnapshotA
    && r39AgendaRow($agendaIdB) === $agendaSnapshotB,
    'H3B2D2_B_CANNOT_UPDATE_A_EVENT'
);

// Authorized updates.

$agendaUpdatedTitleA = $agendaTitleA . '_UPDATED';

$agendaResponse = r39AgendaPost(
    $h3A,
    $agendaTokenA,
    'actualizar',
    $agendaSubjectA,
    $agendaUpdatedTitleA,
    ['id' => (string)$agendaIdA]
);

$agendaUpdatedA = r39AgendaRow($agendaIdA);

r39AgendaCheck(
    r39AgendaRedirect($agendaResponse)
    && is_array($agendaUpdatedA)
    && $agendaUpdatedA['titulo'] === $agendaUpdatedTitleA
    && (int)$agendaUpdatedA['user_id'] === $agendaUidA
    && (int)$agendaUpdatedA['materia_id'] === $agendaSubjectA
    && r39AgendaRow($agendaIdB) === $agendaSnapshotB,
    'H3B2D2_A_OWN_UPDATE_PERSISTED'
);

$agendaUpdatedTitleB = $agendaTitleB . '_UPDATED';

$agendaResponse = r39AgendaPost(
    $h3B,
    $agendaTokenB,
    'actualizar',
    $agendaSubjectB,
    $agendaUpdatedTitleB,
    ['id' => (string)$agendaIdB]
);

$agendaUpdatedB = r39AgendaRow($agendaIdB);

r39AgendaCheck(
    r39AgendaRedirect($agendaResponse)
    && is_array($agendaUpdatedB)
    && $agendaUpdatedB['titulo'] === $agendaUpdatedTitleB
    && (int)$agendaUpdatedB['user_id'] === $agendaUidB
    && (int)$agendaUpdatedB['materia_id'] === $agendaSubjectB
    && r39AgendaRow($agendaIdA) === $agendaUpdatedA,
    'H3B2D2_B_OWN_UPDATE_PERSISTED'
);

// Own event must not be linked to foreign subject.

$agendaResponse = r39AgendaPost(
    $h3A,
    $agendaTokenA,
    'actualizar',
    $agendaSubjectB,
    $agendaUpdatedTitleA . '_BADLINK',
    ['id' => (string)$agendaIdA]
);

r39AgendaCheck(
    r39AgendaRedirect($agendaResponse)
    && r39AgendaRow($agendaIdA) === $agendaUpdatedA
    && r39AgendaRow($agendaIdB) === $agendaUpdatedB,
    'H3B2D2_A_CANNOT_LINK_B_SUBJECT'
);

$agendaResponse = r39AgendaPost(
    $h3B,
    $agendaTokenB,
    'actualizar',
    $agendaSubjectA,
    $agendaUpdatedTitleB . '_BADLINK',
    ['id' => (string)$agendaIdB]
);

r39AgendaCheck(
    r39AgendaRedirect($agendaResponse)
    && r39AgendaRow($agendaIdB) === $agendaUpdatedB
    && r39AgendaRow($agendaIdA) === $agendaUpdatedA,
    'H3B2D2_B_CANNOT_LINK_A_SUBJECT'
);

// Existing R36G permanent deletion contract.

$agendaDelete = [
    'accion' => 'r36g_eliminar_evento',
    'confirmacion' => 'ELIMINAR_DEFINITIVAMENTE',
];

// Cross-user deletion A -> B.

$agendaResponse = requestR39(
    $h3A,
    '/agenda.php',
    $agendaDelete + [
        'id' => (string)$agendaIdB,
        'csrf_token' => $agendaTokenA,
    ]
);

r39AgendaCheck(
    r39AgendaRedirect($agendaResponse)
    && r39AgendaRow($agendaIdA) === $agendaUpdatedA
    && r39AgendaRow($agendaIdB) === $agendaUpdatedB,
    'H3B2D2_A_CANNOT_DELETE_B_EVENT'
);

// Cross-user deletion B -> A.

$agendaResponse = requestR39(
    $h3B,
    '/agenda.php',
    $agendaDelete + [
        'id' => (string)$agendaIdA,
        'csrf_token' => $agendaTokenB,
    ]
);

r39AgendaCheck(
    r39AgendaRedirect($agendaResponse)
    && r39AgendaRow($agendaIdB) === $agendaUpdatedB
    && r39AgendaRow($agendaIdA) === $agendaUpdatedA,
    'H3B2D2_B_CANNOT_DELETE_A_EVENT'
);

// Missing CSRF must preserve A's event.

$agendaResponse = requestR39(
    $h3A,
    '/agenda.php',
    $agendaDelete + [
        'id' => (string)$agendaIdA,
    ]
);

r39AgendaCheck(
    $agendaResponse['status'] === 403
    && r39AgendaRow($agendaIdA) === $agendaUpdatedA,
    'H3B2D2_MISSING_CSRF_DELETE_DENIED'
);

// Foreign session CSRF must also be denied.

$agendaResponse = requestR39(
    $h3A,
    '/agenda.php',
    $agendaDelete + [
        'id' => (string)$agendaIdA,
        'csrf_token' => $agendaTokenB,
    ]
);

r39AgendaCheck(
    $agendaResponse['status'] === 403
    && r39AgendaRow($agendaIdA) === $agendaUpdatedA,
    'H3B2D2_FOREIGN_CSRF_DELETE_DENIED'
);

// Authorized deletion by A.

$agendaResponse = requestR39(
    $h3A,
    '/agenda.php',
    $agendaDelete + [
        'id' => (string)$agendaIdA,
        'csrf_token' => $agendaTokenA,
    ]
);

r39AgendaCheck(
    r39AgendaRedirect($agendaResponse)
    && r39AgendaRow($agendaIdA) === null
    && r39AgendaRow($agendaIdB) === $agendaUpdatedB
    && r39AgendaCount($agendaUidA) === $agendaCountBeforeA,
    'H3B2D2_A_OWN_DELETE_PERSISTED'
);

// Authorized deletion by B.

$agendaResponse = requestR39(
    $h3B,
    '/agenda.php',
    $agendaDelete + [
        'id' => (string)$agendaIdB,
        'csrf_token' => $agendaTokenB,
    ]
);

r39AgendaCheck(
    r39AgendaRedirect($agendaResponse)
    && r39AgendaRow($agendaIdB) === null
    && r39AgendaCount($agendaUidB) === $agendaCountBeforeB,
    'H3B2D2_B_OWN_DELETE_PERSISTED'
);

// Verify database ownership and baseline counts.

r39AgendaCheck(
    r39AgendaCount($agendaUidA) === $agendaCountBeforeA
    && r39AgendaCount($agendaUidB) === $agendaCountBeforeB
    && r39AgendaFindTitle($agendaUidA, $agendaBadTitleA) === null
    && r39AgendaFindTitle($agendaUidB, $agendaBadTitleB) === null,
    'H3B2D2_FINAL_COUNTS_AND_OWNERS_PRESERVED'
);

if ($r39AgendaChecks !== 18) {
    throw new RuntimeException(
        'Unexpected Agenda assertion count.'
    );
}

echo "R39_H3B2D2_AGENDA=PASS_18_ASSERTIONS\n";
