<?php
declare(strict_types=1);

// ARK3360-R39-H3B2B2C1
// HTTPS tenant-owned subject update tests.
// Included after the existing 11-assertion mutation pilot.

if (
    !isset($db, $accounts, $h3A, $h3B, $h3Ids, $beforeA, $beforeB, $csrfA, $csrfB)
    || !$db instanceof PDO
    || !$h3A instanceof CurlHandle
    || !$h3B instanceof CurlHandle
    || !is_array($beforeA)
    || !is_array($beforeB)
    || !is_string($csrfA)
    || !is_string($csrfB)
    || !defined('TEST_DB_R39')
    || TEST_DB_R39 !== 'agenda_r39_staging'
    || $db->query('SELECT DATABASE()')->fetchColumn() !== TEST_DB_R39
    || (int)($accounts['a']['id'] ?? 0) <= 0
    || (int)($accounts['b']['id'] ?? 0) <= 0
    || (int)$accounts['a']['id'] === (int)$accounts['b']['id']
    || !function_exists('r39MutationMateriaRow')
    || !function_exists('r39MutationPost')
    || !function_exists('r39MutationRedirect')
) {
    throw new RuntimeException('Unsafe H3B2B2C1 fixture or test runtime.');
}

$r39SubjectChecks = 0;

function r39SubjectCheck(bool $ok, string $label): void
{
    global $r39SubjectChecks;
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    ++$r39SubjectChecks;
    echo "PASS: {$label}\n";
}

function r39SubjectProjection(array $row): array
{
    $keys = [
        'id', 'user_id', 'nombre', 'codigo', 'cuatrimestre',
        'turno', 'comision', 'docente', 'color', 'activa',
    ];
    $projected = [];
    foreach ($keys as $key) {
        if (!array_key_exists($key, $row)) {
            throw new RuntimeException('Missing subject fixture column.');
        }
        $projected[$key] = $row[$key];
    }
    return $projected;
}

function r39SubjectPayload(array $row, string $name): array
{
    return [
        'nombre' => $name,
        'codigo' => (string)($row['codigo'] ?? ''),
        'cuatrimestre' => (string)($row['cuatrimestre'] ?? ''),
        'turno' => (string)($row['turno'] ?? ''),
        'comision' => (string)($row['comision'] ?? ''),
        'docente' => (string)($row['docente'] ?? ''),
        'color' => (string)$row['color'],
    ];
}

function r39SubjectPost(
    CurlHandle $client,
    string $csrf,
    int $id,
    array $referenceRow,
    string $name
): array {
    return r39MutationPost(
        $client, $csrf, 'actualizar', $id,
        r39SubjectPayload($referenceRow, $name)
    );
}

$c1IdA = (int)$h3Ids['a'];
$c1IdB = (int)$h3Ids['b'];
$c1InitialA = r39SubjectProjection($beforeA);
$c1InitialB = r39SubjectProjection($beforeB);
$c1RowA = r39MutationMateriaRow($c1IdA);
$c1RowB = r39MutationMateriaRow($c1IdB);

r39SubjectCheck(
    $c1IdA > 0 && $c1IdB > 0 && $c1IdA !== $c1IdB
    && is_array($c1RowA) && is_array($c1RowB)
    && r39SubjectProjection($c1RowA) === $c1InitialA
    && r39SubjectProjection($c1RowB) === $c1InitialB
    && (int)$c1RowA['user_id'] === (int)$accounts['a']['id']
    && (int)$c1RowB['user_id'] === (int)$accounts['b']['id'],
    'H3B2C1_INITIAL_OWNER_FIXTURES'
);

$c1NameA = 'R39H3B2C1_A_' . strtoupper(bin2hex(random_bytes(6)));
$c1NameB = 'R39H3B2C1_B_' . strtoupper(bin2hex(random_bytes(6)));

// A cannot update a subject belonging to B.

$c1Result = r39SubjectPost(
    $h3A, $csrfA, $c1IdB, $beforeB, 'R39H3B2C1_FOREIGN_A'
);
r39SubjectCheck(
    r39MutationRedirect($c1Result)
    && r39MutationMateriaRow($c1IdB) === $c1RowB
    && r39MutationMateriaRow($c1IdA) === $c1RowA,
    'H3B2C1_A_FOREIGN_UPDATE_DENIED_AND_PRESERVED'
);

// B cannot update a subject belonging to A.

$c1Result = r39SubjectPost(
    $h3B, $csrfB, $c1IdA, $beforeA, 'R39H3B2C1_FOREIGN_B'
);
r39SubjectCheck(
    r39MutationRedirect($c1Result)
    && r39MutationMateriaRow($c1IdA) === $c1RowA
    && r39MutationMateriaRow($c1IdB) === $c1RowB,
    'H3B2C1_B_FOREIGN_UPDATE_DENIED_AND_PRESERVED'
);

// Another session's CSRF must not authorize an update.

$c1Result = r39SubjectPost(
    $h3A, $csrfB, $c1IdA, $beforeA, $c1NameA
);
r39SubjectCheck(
    $c1Result['status'] === 403
    && r39MutationMateriaRow($c1IdA) === $c1RowA,
    'H3B2C1_CROSS_SESSION_CSRF_DENIED'
);

// Missing CSRF must reject the update.

$c1Missing = array_merge(
    ['accion' => 'actualizar', 'id' => (string)$c1IdB],
    r39SubjectPayload($beforeB, $c1NameB)
);
$c1Result = requestR39($h3B, '/materias.php', $c1Missing);
r39SubjectCheck(
    $c1Result['status'] === 403
    && r39MutationMateriaRow($c1IdB) === $c1RowB,
    'H3B2C1_MISSING_CSRF_DENIED'
);

// Authorized update: user A.

$c1Result = r39SubjectPost(
    $h3A, $csrfA, $c1IdA, $beforeA, $c1NameA
);
$c1UpdatedA = r39MutationMateriaRow($c1IdA);
r39SubjectCheck(
    r39MutationRedirect($c1Result)
    && is_array($c1UpdatedA)
    && $c1UpdatedA['nombre'] === $c1NameA
    && (int)$c1UpdatedA['user_id'] === (int)$accounts['a']['id']
    && r39MutationMateriaRow($c1IdB) === $c1RowB,
    'H3B2C1_A_OWN_UPDATE_PERSISTED'
);

// Authorized update: user B.

$c1Result = r39SubjectPost(
    $h3B, $csrfB, $c1IdB, $beforeB, $c1NameB
);
$c1UpdatedB = r39MutationMateriaRow($c1IdB);
r39SubjectCheck(
    r39MutationRedirect($c1Result)
    && is_array($c1UpdatedB)
    && $c1UpdatedB['nombre'] === $c1NameB
    && (int)$c1UpdatedB['user_id'] === (int)$accounts['b']['id']
    && r39MutationMateriaRow($c1IdA) === $c1UpdatedA,
    'H3B2C1_B_OWN_UPDATE_PERSISTED'
);

// Cross-tenant update after both owners changed their data.

$c1Result = r39SubjectPost(
    $h3A, $csrfA, $c1IdB, $c1UpdatedB, 'R39H3B2C1_SECOND_ATTACK'
);
r39SubjectCheck(
    r39MutationRedirect($c1Result)
    && r39MutationMateriaRow($c1IdB) === $c1UpdatedB,
    'H3B2C1_FOREIGN_UPDATE_AFTER_OWN_CHANGES_DENIED'
);

// Invalid subject name must not persist.

$c1Result = r39SubjectPost(
    $h3A, $csrfA, $c1IdA, $c1UpdatedA, '   '
);
r39SubjectCheck(
    r39MutationRedirect($c1Result)
    && r39MutationMateriaRow($c1IdA) === $c1UpdatedA,
    'H3B2C1_INVALID_NAME_REJECTED_WITHOUT_MUTATION'
);

// Restore synthetic fixture A.

$c1Result = r39SubjectPost(
    $h3A, $csrfA, $c1IdA, $beforeA, (string)$beforeA['nombre']
);
$c1RestoredA = r39MutationMateriaRow($c1IdA);
r39SubjectCheck(
    r39MutationRedirect($c1Result)
    && is_array($c1RestoredA)
    && r39SubjectProjection($c1RestoredA) === $c1InitialA,
    'H3B2C1_A_OWN_UPDATE_RESTORED'
);

// Restore synthetic fixture B.

$c1Result = r39SubjectPost(
    $h3B, $csrfB, $c1IdB, $beforeB, (string)$beforeB['nombre']
);
$c1RestoredB = r39MutationMateriaRow($c1IdB);
r39SubjectCheck(
    r39MutationRedirect($c1Result)
    && is_array($c1RestoredB)
    && r39SubjectProjection($c1RestoredB) === $c1InitialB,
    'H3B2C1_B_OWN_UPDATE_RESTORED'
);

// Final persisted state: exclude timestamp fields that
// may legitimately change during authorized updates.

r39SubjectCheck(
    r39SubjectProjection((array)r39MutationMateriaRow($c1IdA)) === $c1InitialA
    && r39SubjectProjection((array)r39MutationMateriaRow($c1IdB)) === $c1InitialB
    && (int)$c1RestoredA['activa'] === 1
    && (int)$c1RestoredB['activa'] === 1,
    'H3B2C1_FINAL_BOTH_TENANTS_PRESERVED'
);

if ($r39SubjectChecks !== 12) {
    throw new RuntimeException('Unexpected subject-update assertion count.');
}

echo "R39_H3B2B2C1_UPDATE=PASS_12_ASSERTIONS\n";
