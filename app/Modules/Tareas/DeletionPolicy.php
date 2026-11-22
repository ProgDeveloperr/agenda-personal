<?php
declare(strict_types=1);

namespace Agenda\Modules\Tareas;

use InvalidArgumentException;
use RuntimeException;

/**
 * Reglas puras de eliminacion individual de tareas.
 *
 * No accede a PDO ni ejecuta consultas SQL.
 */
final class DeletionPolicy
{
    public static function assertIdentifiers(
        int $userId,
        int $id
    ): void {
        if ($userId <= 0 || $id <= 0) {
            throw new InvalidArgumentException(
                'Identificador inválido.'
            );
        }
    }

    public static function assertTaskFound(
        mixed $row
    ): void {
        if (!is_array($row)) {
            throw new InvalidArgumentException(
                'La tarea no existe o no te pertenece.'
            );
        }
    }

    public static function assertNonRecurring(
        mixed $seriesId
    ): void {
        if ($seriesId !== null) {
            throw new InvalidArgumentException(
                'La eliminación de tareas recurrentes todavía no está habilitada.'
            );
        }
    }

    public static function assertOneDeleted(
        int $affectedRows
    ): void {
        if ($affectedRows !== 1) {
            throw new RuntimeException(
                'No se pudo verificar la eliminación.'
            );
        }
    }
}
