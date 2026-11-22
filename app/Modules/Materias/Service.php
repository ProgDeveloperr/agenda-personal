<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';

// ARK3360_R36H_MATERIA_DELETE_REPOSITORY
function materiasEliminarSeguraR39(int $userId, int $id): array
{
    if ($userId <= 0 || $id <= 0) {
        throw new InvalidArgumentException('Identificador inválido.');
    }

    $pdo = db();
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

            if ((int) $cruce->fetchColumn() !== 0) {
                throw new RuntimeException(
                    'Se detectaron referencias de otros usuarios. '
                    . 'El borrado fue bloqueado por seguridad.'
                );
            }
        }

        $eventos = $contar('eventos_academicos');

        if ($eventos > 0) {
            throw new InvalidArgumentException(
                'No se puede eliminar esta materia: tiene ' . $eventos
                . ' evento(s) académico(s) asociado(s). '
                . 'Eliminá primero esos eventos desde Agenda, '
                . 'o conservá la materia desactivada.'
            );
        }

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
