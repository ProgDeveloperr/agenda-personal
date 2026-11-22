<?php
declare(strict_types=1);

/*
 * R39 - Pruebas de integracion PHP/MariaDB.
 * Utilizar exclusivamente con la base efimera R39.
 */

require_once dirname(__DIR__, 2)
    . '/app/materias_repository.php';

require_once dirname(__DIR__, 2)
    . '/app/tareas_repository.php';

function checkTenantR39(
    bool $condition,
    string $label
): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }

    $GLOBALS['r39_assertions'] = (int) ($GLOBALS['r39_assertions'] ?? 0) + 1;
    echo "PASS: {$label}\n";
}

function rejectTenantR39(
    callable $operation,
    string $label
): void {
    $rejected = false;

    try {
        $operation();
    } catch (InvalidArgumentException $e) {
        $rejected = true;
    }

    checkTenantR39($rejected, $label);
}

$pdo = db();

checkTenantR39(
    $pdo instanceof PDO
    && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)
        === 'mysql',
    'PDO_MYSQL_CONNECTED'
);

$dbName = $pdo->query('SELECT DATABASE()')->fetchColumn();

checkTenantR39(
    $dbName === 'agenda_r39_staging',
    'ISOLATED_DATABASE_CONFIRMED'
);

$a = 91001;
$b = 91002;
$subjectA = 92001;
$subjectB = 92002;
$taskA = 93001;
$taskB = 93002;

checkTenantR39(
    count(listarMaterias($a)) === 1
    && count(listarMaterias($b)) === 1,
    'SUBJECT_LISTS_ISOLATED'
);

checkTenantR39(
    buscarMateria($a, $subjectA) !== null
    && buscarMateria($b, $subjectB) !== null,
    'OWN_SUBJECTS_VISIBLE'
);

checkTenantR39(
    buscarMateria($a, $subjectB) === null
    && buscarMateria($b, $subjectA) === null,
    'CROSS_USER_SUBJECT_READ_DENIED'
);

checkTenantR39(
    actualizarMateria(
        $a, $subjectB,
        'Unauthorized change',
        'R39-DEMO',
        null, null, null, null,
        '#39d353'
    ) === false,
    'CROSS_USER_SUBJECT_UPDATE_DENIED'
);

checkTenantR39(
    cambiarEstadoMateria(
        $a, $subjectB, false
    ) === false,
    'CROSS_USER_SUBJECT_STATUS_DENIED'
);

rejectTenantR39(
    fn() => eliminarMateriaSeguraR36H(
        $a, $subjectB
    ),
    'CROSS_USER_SUBJECT_DELETE_DENIED'
);

checkTenantR39(
    buscarMateria($b, $subjectB)['nombre']
        === 'Materia ficticia B',
    'FOREIGN_SUBJECT_UNCHANGED'
);

checkTenantR39(
    count(listarTareas($a)) === 1
    && count(listarTareas($b)) === 1,
    'TASK_LISTS_ISOLATED'
);

checkTenantR39(
    buscarTarea($a, $taskA) !== null
    && buscarTarea($b, $taskB) !== null,
    'OWN_TASKS_VISIBLE'
);

checkTenantR39(
    buscarTarea($a, $taskB) === null
    && buscarTarea($b, $taskA) === null,
    'CROSS_USER_TASK_READ_DENIED'
);

rejectTenantR39(
    fn() => crearTarea(
        $a,
        'Unauthorized linked task',
        null,
        'MEDIA',
        'PENDIENTE',
        null,
        null,
        $subjectB,
        null
    ),
    'CROSS_USER_SUBJECT_LINK_DENIED'
);

$newId = crearTarea(
    $a,
    'R39 valid own task',
    null,
    'MEDIA',
    'PENDIENTE',
    null,
    null,
    $subjectA,
    null
);

checkTenantR39(
    $newId > 0
    && buscarTarea($a, $newId) !== null
    && buscarTarea($b, $newId) === null,
    'OWN_TASK_CREATE_AND_ISOLATION'
);

checkTenantR39(
    count(listarTareas($a)) === 2
    && count(listarTareas($b)) === 1,
    'TASK_COUNTS_AFTER_CREATE'
);


// R39-F2: caminos legitimos del repositorio Materias.
// Solo se utilizan datos ficticios de la base efimera.

$newSubjectId = crearMateria(
    $a,
    'Materia nueva A',
    'R39-OWN-NEW',
    null,
    null,
    null,
    null,
    '#39d353'
);

checkTenantR39(
    $newSubjectId > 0
    && buscarMateria($a, $newSubjectId) !== null,
    'OWN_SUBJECT_CREATE'
);

checkTenantR39(
    buscarMateria($b, $newSubjectId) === null,
    'NEW_SUBJECT_HIDDEN_FROM_OTHER_USER'
);

checkTenantR39(
    actualizarMateria(
        $a,
        $newSubjectId,
        'Materia actualizada A',
        'R39-OWN-NEW',
        null,
        null,
        null,
        null,
        '#39d353'
    ) === true,
    'OWN_SUBJECT_UPDATE'
);

checkTenantR39(
    buscarMateria($a, $newSubjectId)['nombre']
        === 'Materia actualizada A',
    'OWN_SUBJECT_UPDATE_PERSISTED'
);

checkTenantR39(
    cambiarEstadoMateria(
        $a, $newSubjectId, false
    ) === true,
    'OWN_SUBJECT_DISABLE'
);

checkTenantR39(
    (int) buscarMateria(
        $a, $newSubjectId
    )['activa'] === 0,
    'OWN_SUBJECT_DISABLE_PERSISTED'
);

checkTenantR39(
    cambiarEstadoMateria(
        $a, $newSubjectId, true
    ) === true,
    'OWN_SUBJECT_REENABLE'
);

checkTenantR39(
    (int) buscarMateria(
        $a, $newSubjectId
    )['activa'] === 1,
    'OWN_SUBJECT_REENABLE_PERSISTED'
);

rejectTenantR39(
    fn() => eliminarMateriaSeguraR36H(
        $b, $newSubjectId
    ),
    'CROSS_USER_NEW_SUBJECT_DELETE_DENIED'
);

$deletion = eliminarMateriaSeguraR36H(
    $a, $newSubjectId
);

checkTenantR39(
    $deletion === ['tareas' => 0, 'series' => 0],
    'OWN_EMPTY_SUBJECT_DELETE'
);

checkTenantR39(
    buscarMateria($a, $newSubjectId) === null,
    'OWN_SUBJECT_DELETE_PERSISTED'
);

checkTenantR39(
    buscarMateria($b, $subjectB)['nombre']
        === 'Materia ficticia B',
    'OTHER_USER_SUBJECT_PRESERVED'
);


// R39-F3: linked-record deletion contracts.
// Only synthetic data inside isolated MariaDB.

// CASE 1: subject with an owned task.

$linkedSubject = crearMateria(
    $a,
    'R39 materia con tarea',
    'R39-LINKED',
    null, null, null, null,
    '#39d353'
);

$linkedTask = crearTarea(
    $a,
    'R39 tarea vinculada',
    null,
    'MEDIA',
    'PENDIENTE',
    null,
    null,
    $linkedSubject,
    null
);

checkTenantR39(
    $linkedSubject > 0
    && $linkedTask > 0
    && (int) buscarTarea(
        $a, $linkedTask
    )['materia_id'] === $linkedSubject,
    'SUBJECT_WITH_LINKED_TASK_CREATED'
);

$linkedDeletion = eliminarMateriaSeguraR36H(
    $a, $linkedSubject
);

checkTenantR39(
    $linkedDeletion === [
        'tareas' => 1,
        'series' => 0
    ],
    'SUBJECT_WITH_TASK_DELETE_COUNT'
);

$detachedTask = buscarTarea($a, $linkedTask);

checkTenantR39(
    $detachedTask !== null
    && $detachedTask['materia_id'] === null
    && buscarMateria($a, $linkedSubject) === null,
    'TASK_DETACHED_ON_SUBJECT_DELETE'
);

$otherTenantTask = buscarTarea($b, $taskB);

checkTenantR39(
    $otherTenantTask !== null
    && (int) $otherTenantTask['materia_id']
        === $subjectB,
    'OTHER_TENANT_TASK_UNCHANGED'
);

// CASE 2: subject with an academic event.

$eventSubject = crearMateria(
    $a,
    'R39 materia con evento',
    'R39-EVENT',
    null, null, null, null,
    '#39d353'
);

$insertEvent = $pdo->prepare(
    'INSERT INTO eventos_academicos '
    . '(user_id, materia_id, titulo, tipo, fecha) '
    . 'VALUES (:owner, :subject, :title, :type, :date)'
);

$insertEvent->execute([
    'owner' => $a,
    'subject' => $eventSubject,
    'title' => 'R39 evento ficticio',
    'type' => 'OTRO',
    'date' => '2026-12-03',
]);

$eventId = (int) $pdo->lastInsertId();

checkTenantR39(
    $eventSubject > 0 && $eventId > 0,
    'SUBJECT_WITH_EVENT_FIXTURE_CREATED'
);

rejectTenantR39(
    fn() => eliminarMateriaSeguraR36H(
        $a, $eventSubject
    ),
    'SUBJECT_WITH_EVENT_DELETE_REJECTED'
);

$eventExists = $pdo->prepare(
    'SELECT COUNT(*) FROM eventos_academicos '
    . 'WHERE id = :id AND user_id = :owner'
);

$eventExists->execute([
    'id' => $eventId,
    'owner' => $a,
]);

checkTenantR39(
    buscarMateria($a, $eventSubject) !== null
    && (int) $eventExists->fetchColumn() === 1,
    'SUBJECT_AND_EVENT_PRESERVED_ON_REJECT'
);

$removeEvent = $pdo->prepare(
    'DELETE FROM eventos_academicos '
    . 'WHERE id = :id AND user_id = :owner'
);

$removeEvent->execute([
    'id' => $eventId,
    'owner' => $a,
]);

$eventCleanupCount = $removeEvent->rowCount();

$eventSubjectDeletion = eliminarMateriaSeguraR36H(
    $a, $eventSubject
);

checkTenantR39(
    $eventCleanupCount === 1
    && $eventSubjectDeletion === [
        'tareas' => 0,
        'series' => 0
    ]
    && buscarMateria($a, $eventSubject) === null,
    'SUBJECT_DELETE_AFTER_EVENT_REMOVAL'
);

// CASE 3: deliberately inconsistent cross-tenant FK.
// The database permits this reference, so the
// repository must block the unsafe deletion.

$crossSubject = crearMateria(
    $a,
    'R39 materia referencia cruzada',
    'R39-CROSS',
    null, null, null, null,
    '#39d353'
);

$crossInsert = $pdo->prepare(
    'INSERT INTO tareas (user_id, materia_id, titulo) '
    . 'VALUES (:owner, :subject, :title)'
);

$crossInsert->execute([
    'owner' => $b,
    'subject' => $crossSubject,
    'title' => 'R39 referencia cruzada ficticia',
]);

$crossTask = (int) $pdo->lastInsertId();

checkTenantR39(
    $crossSubject > 0
    && $crossTask > 0
    && buscarTarea($b, $crossTask) !== null,
    'CROSS_TENANT_REFERENCE_FIXTURE_CREATED'
);

$crossRejected = false;

try {
    eliminarMateriaSeguraR36H(
        $a, $crossSubject
    );
} catch (RuntimeException $e) {
    $crossRejected = true;
}

checkTenantR39(
    $crossRejected,
    'CROSS_TENANT_LINK_DELETE_REJECTED'
);

checkTenantR39(
    buscarMateria($a, $crossSubject) !== null
    && buscarTarea($b, $crossTask) !== null,
    'CROSS_TENANT_REFERENCE_PRESERVED'
);

$crossCleanup = $pdo->prepare(
    'DELETE FROM tareas '
    . 'WHERE id = :id AND user_id = :owner'
);

$crossCleanup->execute([
    'id' => $crossTask,
    'owner' => $b,
]);

$crossCleanupCount = $crossCleanup->rowCount();

$crossSubjectDeletion = eliminarMateriaSeguraR36H(
    $a, $crossSubject
);

checkTenantR39(
    $crossCleanupCount === 1
    && $crossSubjectDeletion === [
        'tareas' => 0,
        'series' => 0
    ]
    && buscarMateria($a, $crossSubject) === null
    && buscarMateria($b, $subjectB) !== null,
    'CROSS_TENANT_REFERENCE_CLEANUP'
);


// R39-F5: explicit PDO provider contract.
// Ensures that connection acquisition remains lazy.

$serviceReflection = new ReflectionFunction(
    'materiasEliminarSeguraR39'
);

$serviceParameters = $serviceReflection->getParameters();

checkTenantR39(
    count($serviceParameters) === 3
    && (string) $serviceParameters[2]->getType()
        === 'callable',
    'SERVICE_PROVIDER_SIGNATURE'
);

$provider = static fn(): PDO => $pdo;

$providerCalled = 0;

$unusedProvider = static function ()
    use (&$providerCalled, $pdo): PDO {
    $providerCalled++;
    return $pdo;
};

rejectTenantR39(
    fn() => materiasEliminarSeguraR39(
        0, $subjectA, $unusedProvider
    ),
    'SERVICE_INVALID_OWNER_REJECTED'
);

checkTenantR39(
    $providerCalled === 0,
    'SERVICE_INVALID_INPUT_DOES_NOT_CONNECT'
);

rejectTenantR39(
    fn() => materiasEliminarSeguraR39(
        $a, $subjectB, $provider
    ),
    'DIRECT_SERVICE_CROSS_USER_DENIED'
);

$pdo->beginTransaction();
$nestedRejected = false;

try {
    materiasEliminarSeguraR39(
        $a, $subjectA, $provider
    );
} catch (RuntimeException $exception) {
    $nestedRejected = true;
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

checkTenantR39(
    $nestedRejected && !$pdo->inTransaction(),
    'SERVICE_NESTED_TRANSACTION_REJECTED'
);

checkTenantR39(
    buscarMateria($a, $subjectA) !== null
    && buscarMateria($b, $subjectB) !== null,
    'SERVICE_REJECTIONS_PRESERVE_DATA'
);

echo "R39_PHP_TENANT_REPOSITORIES=PASS_"
    . $GLOBALS['r39_assertions']
    . "_TESTS\n";
