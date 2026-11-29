<?php
declare(strict_types=1);

// R45: isolated, synthetic recurrence regression.
if (getenv('R45_EPHEMERAL_PROBE') !== '1') {
    fwrite(STDERR, "R45=BLOCKED_EPHEMERAL_GUARD\n");
    exit(20);
}

require_once dirname(__DIR__, 2) . '/app/tareas_recurrencia_materializer.php';

$pdo = db();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'agenda_r39_staging') {
    fwrite(STDERR, "R45=BLOCKED_DATABASE_NAME\n");
    exit(20);
}

$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(21);
    }
    ++$checks;
    echo "PASS: $label\n";
};

$count = static function (string $table, int $uid, ?int $sid = null) use ($pdo): int {
    if (!in_array($table, ['tareas', 'series_tareas'], true)) {
        throw new InvalidArgumentException('Unexpected table');
    }
    $sql = "SELECT COUNT(*) FROM $table WHERE user_id=:uid";
    $args = ['uid' => $uid];
    if ($sid !== null && $table === 'tareas') {
        $sql .= ' AND serie_id=:sid';
        $args['sid'] = $sid;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($args);
    return (int) $stmt->fetchColumn();
};

$a = 91101;
$b = 91102;

$check(
    (int) $pdo->query('SELECT COUNT(*) FROM usuarios WHERE id IN (91001,91002)')->fetchColumn() === 2,
    'R39_SYNTHETIC_FIXTURE_PRESENT'
);
if ((int) $pdo->query('SELECT COUNT(*) FROM usuarios WHERE id IN (91101,91102)')->fetchColumn() !== 0) {
    fwrite(STDERR, "R45=BLOCKED_TEST_USERS_ALREADY_PRESENT\n");
    exit(20);
}

$insertUser = $pdo->prepare(
    'INSERT INTO usuarios (id,username,nombre,password_hash,rol) '
    . "VALUES (:id,:username,:nombre,'R45_NOT_A_LOGIN_HASH','USER')"
);
foreach ([$a => 'r45_synthetic_a', $b => 'r45_synthetic_b'] as $uid => $username) {
    $insertUser->execute([
        'id' => $uid,
        'username' => $username,
        'nombre' => $username,
    ]);
}
$check(
    $count('series_tareas', $a) === 0 && $count('series_tareas', $b) === 0
    && $count('tareas', $a) === 0 && $count('tareas', $b) === 0,
    'R45_OWNERS_CREATED_EMPTY'
);

// Reproduce the POST creation transaction, then checks rollback.
$pdo->beginTransaction();
try {
    $rollbackId = crearSerieTarea($a, 'R45 rollback', null, 'MEDIA', 'DIARIA', 1, '2026-11-29');
    $rollbackSeries = buscarSerieTarea($a, $rollbackId);
    $rollbackResult = procesarSerieTareaMaterializador($a, $rollbackSeries);
    $check($rollbackResult['estado'] === 'CREADA', 'TRANSACTION_FIXTURE_CREATED');
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}
$check(
    buscarSerieTarea($a, $rollbackId) === null && $count('tareas', $a, $rollbackId) === 0,
    'ROLLBACK_REMOVES_BOTH_RECORDS'
);

$pdo->beginTransaction();
try {
    $sid = crearSerieTarea($a, 'R45 creation', null, 'MEDIA', 'DIARIA', 1, '2026-11-29');
    $serie = buscarSerieTarea($a, $sid);
    $first = procesarSerieTareaMaterializador($a, $serie);
    $check(
        $first['estado'] === 'CREADA' && $first['fecha_ocurrencia'] === '2026-11-29',
        'CREATE_SERIES_AND_FIRST_OCCURRENCE'
    );
    $firstId = (int) $first['tarea_id'];
    $pdo->commit();
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}
$check($count('tareas', $a, $sid) === 1, 'FIRST_OCCURRENCE_PERSISTED');
$check(buscarSerieTarea($b, $sid) === null, 'FOREIGN_SERIES_HIDDEN');

$denied = false;
try {
    procesarSerieTareaMaterializador($b, $serie);
} catch (RuntimeException $e) {
    $denied = true;
}
$check($denied, 'FOREIGN_MATERIALIZATION_DENIED');

$denied = false;
try {
    crearOcurrenciaSerieTarea($b, $sid, '2026-11-29');
} catch (InvalidArgumentException $e) {
    $denied = true;
}
$check($denied, 'FOREIGN_OCCURRENCE_INSERT_DENIED');

$again = procesarSerieTareaMaterializador($a, $serie);
$check(
    $again['estado'] === 'ABIERTA_EXISTENTE' && (int) $again['tarea_id'] === $firstId,
    'EXISTING_OPEN_OCCURRENCE_REUSED'
);
$check(
    crearOcurrenciaSerieTarea($a, $sid, '2026-11-29') === $firstId,
    'SAME_DATE_IDEMPOTENT'
);
$check($count('tareas', $a, $sid) === 1, 'NO_DUPLICATES_AFTER_REPEAT');

$close = $pdo->prepare(
    "UPDATE tareas SET estado='COMPLETADA', completada_at=NOW() "
    . "WHERE user_id=:uid AND id=:id AND estado='PENDIENTE'"
);
$close->execute(['uid' => $a, 'id' => $firstId]);
$check($close->rowCount() === 1, 'FIRST_OCCURRENCE_COMPLETED');

$updated = actualizarSerieTarea(
    $a, $sid, 'R45 updated', null, 'ALTA', 'SEMANAL', 1, null, null, null, null
);
$serie = buscarSerieTarea($a, $sid);
$check(
    $updated && $serie['frecuencia'] === 'SEMANAL' && $serie['prioridad'] === 'ALTA',
    'ACTIVE_SERIES_UPDATED'
);
$next = procesarSerieTareaMaterializador($a, $serie);
$check(
    $next['estado'] === 'CREADA' && $next['fecha_ocurrencia'] === '2026-12-06',
    'UPDATED_SERIES_NEXT_OCCURRENCE'
);
$secondId = (int) $next['tarea_id'];
$check($count('tareas', $a, $sid) === 2, 'UPDATED_SERIES_HISTORY_PRESERVED');

$original = $pdo->prepare('SELECT titulo,prioridad,estado FROM tareas WHERE id=:id AND user_id=:uid');
$original->execute(['id' => $firstId, 'uid' => $a]);
$historical = $original->fetch(PDO::FETCH_ASSOC);
$check(
    $historical['titulo'] === 'R45 creation' && $historical['prioridad'] === 'MEDIA'
    && $historical['estado'] === 'COMPLETADA',
    'HISTORICAL_OCCURRENCE_UNCHANGED'
);

$close->execute(['uid' => $a, 'id' => $secondId]);
$check($close->rowCount() === 1, 'SECOND_OCCURRENCE_COMPLETED');
$check(cambiarActivaSerieTarea($a, $sid, false), 'SERIES_PAUSED');
$serie = buscarSerieTarea($a, $sid);
$paused = procesarSerieTareaMaterializador($a, $serie);
$check(
    $paused['estado'] === 'INACTIVA' && $count('tareas', $a, $sid) === 2,
    'PAUSED_SERIES_NOT_MATERIALIZED'
);
$check(cambiarActivaSerieTarea($a, $sid, true), 'SERIES_REACTIVATED');
$serie = buscarSerieTarea($a, $sid);
$resumed = procesarSerieTareaMaterializador($a, $serie);
$check(
    $resumed['estado'] === 'CREADA' && $resumed['fecha_ocurrencia'] === '2026-12-13',
    'REACTIVATION_CREATES_NEXT_OCCURRENCE'
);
$check($count('tareas', $a, $sid) === 3, 'REACTIVATION_PRESERVES_HISTORY');

$sidB = crearSerieTarea($b, 'R45 other tenant', null, 'MEDIA', 'MENSUAL', 1, '2026-11-30');
$serieB = buscarSerieTarea($b, $sidB);
$firstB = procesarSerieTareaMaterializador($b, $serieB);
$check(
    $firstB['estado'] === 'CREADA' && $firstB['fecha_ocurrencia'] === '2026-11-30',
    'SECOND_TENANT_SERIES_CREATED'
);
$check(buscarSerieTarea($a, $sidB) === null, 'SECOND_TENANT_SERIES_HIDDEN');
$check(
    $count('tareas', $a, $sid) === 3 && $count('tareas', $b, $sidB) === 1,
    'TWO_TENANTS_ISOLATED'
);

$check(ejecutarMaterializadorRecurrencias() === 0, 'GLOBAL_MATERIALIZER_SUCCESS');
$check(
    $count('tareas', $a, $sid) === 3 && $count('tareas', $b, $sidB) === 1,
    'GLOBAL_RERUN_NO_DUPLICATES'
);
$check(
    $count('series_tareas', $a) === 1 && $count('series_tareas', $b) === 1,
    'R45_SYNTHETIC_SERIES_COUNTS'
);
$check(
    $count('tareas', $a) === 3 && $count('tareas', $b) === 1,
    'R45_SYNTHETIC_TASKS_COUNTS'
);

if ($checks !== 30) {
    fwrite(STDERR, "R45=FAIL_ASSERTION_COUNT_$checks\n");
    exit(22);
}
echo "R45_RECURRENCE_DB_ASSERTIONS=PASS_30_TESTS\n";
echo "R45_RECURRENCE_DB_TEST=PASS\n";
