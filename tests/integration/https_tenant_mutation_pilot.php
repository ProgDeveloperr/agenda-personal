<?php
declare(strict_types=1);

// ARK3360-R39-H3B2B2B
// Test-only pilot, included before H3B1 clients close.
// Never intended for production execution.

if (
    !isset($db, $accounts, $h3Ids, $h3Names, $h3A, $h3B)
    || !$db instanceof PDO
    || !$h3A instanceof CurlHandle
    || !$h3B instanceof CurlHandle
    || !defined('TEST_DB_R39')
    || TEST_DB_R39 !== 'agenda_r39_staging'
    || $db->query('SELECT DATABASE()')->fetchColumn() !== TEST_DB_R39
    || (int)($accounts['a']['id'] ?? 0) <= 0
    || (int)($accounts['b']['id'] ?? 0) <= 0
    || (int)$accounts['a']['id'] === (int)$accounts['b']['id']
) {
    throw new RuntimeException('Unsafe mutation pilot environment.');
}

$r39MutationChecks = 0;

function r39MutationCheck(bool $ok, string $label): void
{
    global $r39MutationChecks;

    if (!$ok) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }

    $r39MutationChecks++;
    echo "PASS: {$label}\n";
}

function r39MutationMateriaRow(int $id): ?array
{
    global $db;

    $stmt = $db->prepare(
        'SELECT * FROM materias WHERE id = :id'
    );
    $stmt->execute(['id' => $id]);

    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? $row : null;
}

function r39MutationRedirect(array $response): bool
{
    return in_array($response['status'], [302, 303], true)
        && preg_match(
            '/^Location:\s*\/?materias\.php(?:[?#][^\r\n]*)?\s*$/mi',
            $response['headers']
        ) === 1;
}

function r39MutationPost(
    CurlHandle $client,
    string $csrf,
    string $accion,
    int $id,
    array $extra = []
): array {
    return requestR39(
        $client,
        '/materias.php',
        array_merge(
            [
                'accion' => $accion,
                'id' => (string)$id,
                'csrf_token' => $csrf,
            ],
            $extra
        )
    );
}

$idA = (int)$h3Ids['a'];
$idB = (int)$h3Ids['b'];

$beforeA = r39MutationMateriaRow($idA);
$beforeB = r39MutationMateriaRow($idB);

r39MutationCheck(
    $idA > 0
    && $idB > 0
    && $idA !== $idB
    && is_array($beforeA)
    && is_array($beforeB)
    && (int)$beforeA['user_id'] === (int)$accounts['a']['id']
    && (int)$beforeB['user_id'] === (int)$accounts['b']['id']
    && $beforeA['nombre'] === $h3Names['a']
    && $beforeB['nombre'] === $h3Names['b']
    && (int)$beforeA['activa'] === 1
    && (int)$beforeB['activa'] === 1,
    'H3B2B_FIXTURES_BOTH_ACTIVE_AND_OWNED'
);

$pageA = requestR39($h3A, '/materias.php');
$pageB = requestR39($h3B, '/materias.php');

$csrfA = csrfR39($pageA['body']);
$csrfB = csrfR39($pageB['body']);

r39MutationCheck(
    $pageA['status'] === 200
    && $pageB['status'] === 200
    && is_string($csrfA)
    && is_string($csrfB)
    && $csrfA !== $csrfB,
    'H3B2B_ACTIVE_SESSIONS_AND_ISOLATED_CSRF'
);

// A tries to modify B's subject using A's valid CSRF.

$result = r39MutationPost(
    $h3A,
    $csrfA,
    'cambiar_estado',
    $idB,
    ['activa' => '0']
);

r39MutationCheck(
    r39MutationRedirect($result)
    && r39MutationMateriaRow($idB) === $beforeB,
    'H3B2B_A_CANNOT_CHANGE_B_STATE'
);

// B tries to modify A's subject using B's valid CSRF.

$result = r39MutationPost(
    $h3B,
    $csrfB,
    'cambiar_estado',
    $idA,
    ['activa' => '0']
);

r39MutationCheck(
    r39MutationRedirect($result)
    && r39MutationMateriaRow($idA) === $beforeA,
    'H3B2B_B_CANNOT_CHANGE_A_STATE'
);

// Cross-tenant permanent deletion attempts.

$result = r39MutationPost(
    $h3A,
    $csrfA,
    'r36h_eliminar_materia',
    $idB,
    ['confirmacion' => 'ELIMINAR_DEFINITIVAMENTE']
);

r39MutationCheck(
    r39MutationRedirect($result)
    && r39MutationMateriaRow($idB) === $beforeB,
    'H3B2B_A_CANNOT_DELETE_B_SUBJECT'
);

$result = r39MutationPost(
    $h3B,
    $csrfB,
    'r36h_eliminar_materia',
    $idA,
    ['confirmacion' => 'ELIMINAR_DEFINITIVAMENTE']
);

r39MutationCheck(
    r39MutationRedirect($result)
    && r39MutationMateriaRow($idA) === $beforeA,
    'H3B2B_B_CANNOT_DELETE_A_SUBJECT'
);

// Positive control: A changes its own subject.

$result = r39MutationPost(
    $h3A,
    $csrfA,
    'cambiar_estado',
    $idA,
    ['activa' => '0']
);

$currentA = r39MutationMateriaRow($idA);

r39MutationCheck(
    r39MutationRedirect($result)
    && is_array($currentA)
    && (int)$currentA['activa'] === 0
    && r39MutationMateriaRow($idB) === $beforeB,
    'H3B2B_A_OWN_STATE_UPDATE_WORKS'
);

// Restore A's initial active state.

$result = r39MutationPost(
    $h3A,
    $csrfA,
    'cambiar_estado',
    $idA,
    ['activa' => '1']
);

$currentA = r39MutationMateriaRow($idA);

r39MutationCheck(
    r39MutationRedirect($result)
    && is_array($currentA)
    && (int)$currentA['activa'] === 1,
    'H3B2B_A_OWN_STATE_RESTORED'
);

// Positive control: B changes its own subject.

$result = r39MutationPost(
    $h3B,
    $csrfB,
    'cambiar_estado',
    $idB,
    ['activa' => '0']
);

$currentB = r39MutationMateriaRow($idB);
$currentA = r39MutationMateriaRow($idA);

r39MutationCheck(
    r39MutationRedirect($result)
    && is_array($currentB)
    && is_array($currentA)
    && (int)$currentB['activa'] === 0
    && (int)$currentA['activa'] === 1,
    'H3B2B_B_OWN_STATE_UPDATE_WORKS'
);

// Restore B's initial active state.

$result = r39MutationPost(
    $h3B,
    $csrfB,
    'cambiar_estado',
    $idB,
    ['activa' => '1']
);

$currentB = r39MutationMateriaRow($idB);

r39MutationCheck(
    r39MutationRedirect($result)
    && is_array($currentB)
    && (int)$currentB['activa'] === 1,
    'H3B2B_B_OWN_STATE_RESTORED'
);

// Verify ownership, titles, and initial state.
// updated_at is deliberately excluded because own
// authorized updates may legitimately refresh it.

$finalA = r39MutationMateriaRow($idA);
$finalB = r39MutationMateriaRow($idB);

r39MutationCheck(
    is_array($finalA)
    && is_array($finalB)
    && (int)$finalA['user_id'] === (int)$beforeA['user_id']
    && (int)$finalB['user_id'] === (int)$beforeB['user_id']
    && $finalA['nombre'] === $beforeA['nombre']
    && $finalB['nombre'] === $beforeB['nombre']
    && (int)$finalA['activa'] === 1
    && (int)$finalB['activa'] === 1,
    'H3B2B_FINAL_OWNERSHIP_AND_STATE_PRESERVED'
);

if ($r39MutationChecks !== 11) {
    throw new RuntimeException(
        'Unexpected R39 mutation assertion count.'
    );
}

echo "R39_H3B2B2B_PILOT=PASS_11_ASSERTIONS\n";
