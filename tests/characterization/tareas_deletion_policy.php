<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2)
    . '/app/Modules/Tareas/DeletionPolicy.php';

use Agenda\Modules\Tareas\DeletionPolicy;

$GLOBALS['r39_task_policy_checks'] = 0;

function checkTaskPolicy(
    bool $condition,
    string $label
): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }

    $GLOBALS['r39_task_policy_checks']++;
    echo "PASS: {$label}\n";
}

function rejectTaskPolicy(
    callable $action,
    string $class,
    string $message,
    string $label
): void {
    try {
        $action();
    } catch (Throwable $error) {
        checkTaskPolicy(
            get_class($error) === $class
            && $error->getMessage() === $message,
            $label
        );
        return;
    }

    checkTaskPolicy(false, $label);
}

$invalidId = 'Identificador inválido.';

DeletionPolicy::assertIdentifiers(1, 1);
checkTaskPolicy(true, 'VALID_IDENTIFIERS');

rejectTaskPolicy(
    fn() => DeletionPolicy::assertIdentifiers(0, 1),
    InvalidArgumentException::class,
    $invalidId,
    'INVALID_OWNER_REJECTED'
);

rejectTaskPolicy(
    fn() => DeletionPolicy::assertIdentifiers(1, 0),
    InvalidArgumentException::class,
    $invalidId,
    'INVALID_TASK_ID_REJECTED'
);

rejectTaskPolicy(
    fn() => DeletionPolicy::assertIdentifiers(1, -1),
    InvalidArgumentException::class,
    $invalidId,
    'NEGATIVE_TASK_ID_REJECTED'
);

$notFound = 'La tarea no existe o no te pertenece.';

rejectTaskPolicy(
    fn() => DeletionPolicy::assertTaskFound(false),
    InvalidArgumentException::class,
    $notFound,
    'MISSING_TASK_REJECTED'
);

rejectTaskPolicy(
    fn() => DeletionPolicy::assertTaskFound(null),
    InvalidArgumentException::class,
    $notFound,
    'INVALID_TASK_ROW_REJECTED'
);

DeletionPolicy::assertTaskFound(['serie_id' => null]);
checkTaskPolicy(true, 'FOUND_TASK_ACCEPTED');

DeletionPolicy::assertNonRecurring(null);
checkTaskPolicy(true, 'NON_RECURRING_TASK_ACCEPTED');

$recurrenceMessage =
    'La eliminación de tareas recurrentes todavía no está habilitada.';

rejectTaskPolicy(
    fn() => DeletionPolicy::assertNonRecurring(1),
    InvalidArgumentException::class,
    $recurrenceMessage,
    'RECURRENT_TASK_REJECTED'
);

rejectTaskPolicy(
    fn() => DeletionPolicy::assertNonRecurring('1'),
    InvalidArgumentException::class,
    $recurrenceMessage,
    'RECURRENT_STRING_ID_REJECTED'
);

DeletionPolicy::assertOneDeleted(1);
checkTaskPolicy(true, 'ONE_DELETED_ROW_ACCEPTED');

$deleteMessage = 'No se pudo verificar la eliminación.';

rejectTaskPolicy(
    fn() => DeletionPolicy::assertOneDeleted(0),
    RuntimeException::class,
    $deleteMessage,
    'ZERO_DELETED_ROWS_REJECTED'
);

rejectTaskPolicy(
    fn() => DeletionPolicy::assertOneDeleted(2),
    RuntimeException::class,
    $deleteMessage,
    'MULTIPLE_DELETED_ROWS_REJECTED'
);

echo "R39_TAREAS_DELETE_POLICY=PASS_"
    . $GLOBALS['r39_task_policy_checks']
    . "_TESTS\n";
