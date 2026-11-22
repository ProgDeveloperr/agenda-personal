<?php
declare(strict_types=1);

namespace Agenda\Modules\Materias;

use InvalidArgumentException;
use RuntimeException;

/**
 * Reglas puras de eliminacion de Materias.
 *
 * No consulta bases de datos ni inicia transacciones.
 * El servicio obtiene los datos y aplica estas reglas.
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

    public static function assertNoCrossTenantReferences(
        int $count
    ): void {
        if ($count !== 0) {
            throw new RuntimeException(
                'Se detectaron referencias de otros usuarios. '
                . 'El borrado fue bloqueado por seguridad.'
            );
        }
    }

    public static function assertNoLinkedEvents(
        int $eventos
    ): void {
        if ($eventos > 0) {
            throw new InvalidArgumentException(
                'No se puede eliminar esta materia: tiene ' . $eventos
                . ' evento(s) académico(s) asociado(s). '
                . 'Eliminá primero esos eventos desde Agenda, '
                . 'o conservá la materia desactivada.'
            );
        }
    }
}
