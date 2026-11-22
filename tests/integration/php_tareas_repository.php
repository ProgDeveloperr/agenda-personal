<?php
declare(strict_types=1);

/*
 * R39-G1: pruebas del repositorio real de Tareas.
 * Solo ejecutable contra MariaDB efimera R39.
 */

require_once dirname(__DIR__, 2)
    . '/app/tareas_repository.php';

$GLOBALS['r39_tasks_assertions'] = 0;

function checkTasksR39(
    bool $condition,
    string $label
): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }

    $GLOBALS['r39_tasks_assertions']++;
    echo "PASS: {$label}\n";
}

function rejectTasksR39(
    callable $operation,
    string $label
): void {
    try {
        $operation();
    } catch (InvalidArgumentException $error) {
        checkTasksR39(true, $label);
        return;
    }

    checkTasksR39(false, $label);
}

$pdo = db();

$a = 91001;
$b = 91002;
$subjectA = 92001;
$subjectB = 92002;
$taskA = 93001;
$taskB = 93002;

checkTasksR39(
    $pdo->query('SELECT DATABASE()')->fetchColumn()
        === 'agenda_r39_staging',
    'STAGING_DATABASE_CONFIRMED'
);

checkTasksR39(
    buscarTarea($a, $taskA) !== null
    && buscarTarea($b, $taskB) !== null,
    'OWN_FIXTURE_TASKS_VISIBLE'
);

checkTasksR39(
    buscarTarea($a, $taskB) === null
    && buscarTarea($b, $taskA) === null,
    'CROSS_USER_TASK_READ_DENIED'
);

$listA = array_map(
    'intval',
    array_column(listarTareas($a), 'id')
);

$listB = array_map(
    'intval',
    array_column(listarTareas($b), 'id')
);

checkTasksR39(
    in_array($taskA, $listA, true)
    && !in_array($taskB, $listA, true)
    && in_array($taskB, $listB, true)
    && !in_array($taskA, $listB, true),
    'TASK_LISTS_FILTERED_BY_OWNER'
);

$crossUpdate = actualizarTarea(
    $a,
    $taskB,
    'R39 unauthorized edit',
    null,
    'MEDIA',
    'COMPLETADA',
    null,
    null,
    $subjectA,
    null
);

checkTasksR39(
    $crossUpdate === false,
    'CROSS_USER_UPDATE_DENIED'
);

checkTasksR39(
    cambiarEstadoTarea(
        $a, $taskB, 'COMPLETADA'
    ) === false,
    'CROSS_USER_STATUS_DENIED'
);

rejectTasksR39(
    fn() => eliminarTareaIndividualR36F(
        $a, $taskB
    ),
    'CROSS_USER_DELETE_DENIED'
);

$foreign = buscarTarea($b, $taskB);

checkTasksR39(
    $foreign !== null
    && $foreign['titulo'] === 'Tarea ficticia B'
    && $foreign['estado'] === 'PENDIENTE',
    'FOREIGN_TASK_UNCHANGED'
);

rejectTasksR39(
    fn() => crearTarea(
        $a,
        'R39 forbidden link',
        null,
        'MEDIA',
        'PENDIENTE',
        null,
        null,
        $subjectB,
        null
    ),
    'FOREIGN_SUBJECT_LINK_DENIED'
);

rejectTasksR39(
    fn() => crearTarea(
        $a,
        'R39 invalid date',
        null,
        'MEDIA',
        'PENDIENTE',
        '2026-02-30',
        null,
        $subjectA,
        null
    ),
    'INVALID_DATE_REJECTED'
);

rejectTasksR39(
    fn() => crearTarea(
        $a,
        'R39 orphan time',
        null,
        'MEDIA',
        'PENDIENTE',
        null,
        '12:45',
        $subjectA,
        null
    ),
    'TIME_WITHOUT_DATE_REJECTED'
);

$newTask = crearTarea(
    $a,
    'R39 G1 propia',
    null,
    'MEDIA',
    'PENDIENTE',
    '2026-12-08',
    null,
    $subjectA,
    null
);

checkTasksR39(
    $newTask > 0
    && buscarTarea($a, $newTask) !== null,
    'OWN_TASK_CREATE'
);

checkTasksR39(
    buscarTarea($b, $newTask) === null,
    'NEW_TASK_PRIVATE'
);

$updated = actualizarTarea(
    $a,
    $newTask,
    'R39 G1 actualizada',
    null,
    'ALTA',
    'PENDIENTE',
    '2026-12-09',
    null,
    $subjectA,
    null
);

checkTasksR39(
    $updated === true,
    'OWN_TASK_UPDATE'
);

$updatedRow = buscarTarea($a, $newTask);

checkTasksR39(
    $updatedRow !== null
    && $updatedRow['titulo'] === 'R39 G1 actualizada'
    && $updatedRow['prioridad'] === 'ALTA',
    'OWN_TASK_UPDATE_PERSISTED'
);

checkTasksR39(
    actualizarTarea(
        $b,
        $newTask,
        'R39 forbidden edit',
        null,
        'MEDIA',
        'COMPLETADA',
        null,
        null,
        $subjectB,
        null
    ) === false,
    'CROSS_USER_NEW_TASK_UPDATE_DENIED'
);

checkTasksR39(
    cambiarEstadoTarea(
        $a, $newTask, 'COMPLETADA'
    ) === true,
    'COMPLETE_OWN_TASK'
);

$completed = buscarTarea($a, $newTask);

checkTasksR39(
    $completed !== null
    && $completed['estado'] === 'COMPLETADA'
    && $completed['completada_at'] !== null,
    'COMPLETION_TIMESTAMP_PERSISTED'
);

checkTasksR39(
    cambiarEstadoTarea(
        $a, $newTask, 'PENDIENTE'
    ) === true,
    'REOPEN_OWN_TASK'
);

$reopened = buscarTarea($a, $newTask);

checkTasksR39(
    $reopened !== null
    && $reopened['estado'] === 'PENDIENTE'
    && $reopened['completada_at'] === null,
    'REOPEN_CLEARS_COMPLETION_TIMESTAMP'
);

rejectTasksR39(
    fn() => cambiarEstadoTarea(
        $a, $newTask, 'INVALID'
    ),
    'INVALID_STATE_REJECTED'
);

eliminarTareaIndividualR36F(
    $a, $newTask
);

checkTasksR39(
    buscarTarea($a, $newTask) === null
    && buscarTarea($b, $taskB) !== null,
    'OWN_DELETE_PRESERVES_FOREIGN_TASK'
);

// La eliminacion recurrente continua prohibida.
// Creamos exclusivamente una serie ficticia.

$seriesInsert = $pdo->prepare(
    'INSERT INTO series_tareas '
    . '(user_id, titulo, frecuencia, fecha_inicio) '
    . 'VALUES (:owner, :title, :frequency, :start)'
);

$seriesInsert->execute([
    'owner' => $a,
    'title' => 'R39 serie ficticia',
    'frequency' => 'SEMANAL',
    'start' => '2026-11-01',
]);

$seriesId = (int) $pdo->lastInsertId();

$recurrentInsert = $pdo->prepare(
    'INSERT INTO tareas '
    . '(user_id, serie_id, titulo, fecha_ocurrencia) '
    . 'VALUES (:owner, :series, :title, :date)'
);

$recurrentInsert->execute([
    'owner' => $a,
    'series' => $seriesId,
    'title' => 'R39 recurrente ficticia',
    'date' => '2026-11-29',
]);

$recurrentId = (int) $pdo->lastInsertId();

checkTasksR39(
    $seriesId > 0
    && $recurrentId > 0
    && buscarTarea($a, $recurrentId) !== null,
    'RECURRENT_TEST_FIXTURE_CREATED'
);

rejectTasksR39(
    fn() => eliminarTareaIndividualR36F(
        $a, $recurrentId
    ),
    'RECURRENT_TASK_DELETE_BLOCKED'
);

checkTasksR39(
    buscarTarea($a, $recurrentId) !== null,
    'RECURRENT_TASK_PRESERVED'
);

$range = array_map(
    'intval',
    array_column(
        listarTareasPorRango(
            $a, '2026-12-01', '2026-12-03'
        ),
        'id'
    )
);

checkTasksR39(
    in_array($taskA, $range, true)
    && !in_array($taskB, $range, true),
    'DATE_RANGE_IS_TENANT_SCOPED'
);

// 26 comprobaciones anteriores y una de integridad.
$count = (int) $GLOBALS['r39_tasks_assertions'];

checkTasksR39(
    $count === 26,
    'ASSERTION_COUNT_CONTRACT'
);


// R39-G3: service compatibility.

$publicDelete = new ReflectionFunction(
    'eliminarTareaIndividualR36F'
);

checkTasksR39(
    $publicDelete->getNumberOfRequiredParameters() === 2
    && (string) $publicDelete->getReturnType() === 'void',
    'PUBLIC_DELETE_SIGNATURE_PRESERVED'
);

$internalDelete = new ReflectionFunction(
    'tareasEliminarIndividualR39'
);

checkTasksR39(
    $internalDelete->getNumberOfRequiredParameters() === 2
    && (string) $internalDelete->getReturnType() === 'void',
    'INTERNAL_DELETE_SERVICE_SIGNATURE'
);

rejectTasksR39(
    fn() => tareasEliminarIndividualR39(
        0, $taskA
    ),
    'SERVICE_INVALID_OWNER_REJECTED'
);

rejectTasksR39(
    fn() => tareasEliminarIndividualR39(
        $a, $taskB
    ),
    'SERVICE_CROSS_TENANT_DELETE_REJECTED'
);

rejectTasksR39(
    fn() => tareasEliminarIndividualR39(
        $a, $recurrentId
    ),
    'SERVICE_RECURRENT_DELETE_REJECTED'
);

$directTask = crearTarea(
    $a,
    'R39 G3 direct deletion test'
);

tareasEliminarIndividualR39(
    $a, $directTask
);

checkTasksR39(
    $directTask > 0
    && buscarTarea($a, $directTask) === null
    && buscarTarea($b, $taskB) !== null,
    'DIRECT_SERVICE_DELETE_PRESERVES_OTHER_USER'
);

echo "R39_TASKS_REPOSITORY=PASS_"
    . $GLOBALS['r39_tasks_assertions']
    . "_TESTS\n";
