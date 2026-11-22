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

echo "R39_PHP_TENANT_REPOSITORIES=PASS_13_TESTS\n";
