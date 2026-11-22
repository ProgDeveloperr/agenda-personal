<?php

declare(strict_types=1);

require_once __DIR__ . '/DeletionPolicy.php';

require_once dirname(__DIR__, 2) . '/database.php';

// ARK3360_R36F_TASK_DELETE_PILOT_REPOSITORY
function tareasEliminarIndividualR39(int $userId, int $id): void
{
    \Agenda\Modules\Tareas\DeletionPolicy::assertIdentifiers($userId, $id);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $consulta = $pdo->prepare(
            'SELECT serie_id FROM tareas '
            . 'WHERE id = :id AND user_id = :user_id FOR UPDATE'
        );
        $consulta->execute(['id' => $id, 'user_id' => $userId]);
        $fila = $consulta->fetch(PDO::FETCH_ASSOC);

        \Agenda\Modules\Tareas\DeletionPolicy::assertTaskFound($fila);
        \Agenda\Modules\Tareas\DeletionPolicy::assertNonRecurring(
            $fila['serie_id']
        );

        $eliminar = $pdo->prepare(
            'DELETE FROM tareas '
            . 'WHERE id = :id AND user_id = :user_id AND serie_id IS NULL'
        );
        $eliminar->execute(['id' => $id, 'user_id' => $userId]);
        \Agenda\Modules\Tareas\DeletionPolicy::assertOneDeleted(
            $eliminar->rowCount()
        );
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
