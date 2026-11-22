<?php

declare(strict_types=1);

require_once __DIR__ . '/DeletionPolicy.php';

// ARK3360_R36H_MATERIA_DELETE_REPOSITORY
function materiasEliminarSeguraR39(int $userId, int $id, callable $pdoProvider): array
{
    \Agenda\Modules\Materias\DeletionPolicy::assertIdentifiers($userId, $id);

    $pdo = $pdoProvider();
    if ($pdo->inTransaction()) {
        throw new RuntimeException('No se admite una eliminación anidada.');
    }

    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare(
            'SELECT id FROM materias '
            . 'WHERE id=:id AND user_id=:user_id FOR UPDATE'
        );
        $lock->execute(['id' => $id, 'user_id' => $userId]);

        if ($lock->fetchColumn() === false) {
            throw new InvalidArgumentException(
                'La materia no existe o no te pertenece.'
            );
        }

        $contar = static function (string $tabla) use ($pdo, $id, $userId): int {
            if (!in_array(
                $tabla,
                ['eventos_academicos', 'tareas', 'series_tareas'],
                true
            )) {
                throw new LogicException('Tabla no autorizada.');
            }

            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM ' . $tabla
                . ' WHERE materia_id=:id AND user_id=:user_id'
            );
            $stmt->execute(['id' => $id, 'user_id' => $userId]);
            return (int) $stmt->fetchColumn();
        };

        // Fail closed ante vinculaciones incorrectas entre usuarios.
        foreach (['eventos_academicos', 'tareas', 'series_tareas'] as $tabla) {
            $cruce = $pdo->prepare(
                'SELECT COUNT(*) FROM ' . $tabla
                . ' WHERE materia_id=:id AND user_id<>:user_id'
            );
            $cruce->execute(['id' => $id, 'user_id' => $userId]);

            \Agenda\Modules\Materias\DeletionPolicy::assertNoCrossTenantReferences(
                (int) $cruce->fetchColumn()
            );
        }

        $eventos = $contar('eventos_academicos');

        \Agenda\Modules\Materias\DeletionPolicy::assertNoLinkedEvents($eventos);

        $tareas = $contar('tareas');
        $series = $contar('series_tareas');

        $borrar = $pdo->prepare(
            'DELETE FROM materias WHERE id=:id AND user_id=:user_id'
        );
        $borrar->execute(['id' => $id, 'user_id' => $userId]);

        if ($borrar->rowCount() !== 1) {
            throw new RuntimeException('No se pudo verificar la eliminación.');
        }

        // MariaDB aplica SET NULL a tareas y series relacionadas.
        $pdo->commit();
        return ['tareas' => $tareas, 'series' => $series];

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
