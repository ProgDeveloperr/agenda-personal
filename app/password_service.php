<?php
declare(strict_types=1);

const AGENDA_PASSWORD_MIN_CHARS = 15;
const AGENDA_PASSWORD_MAX_CHARS = 128;
const AGENDA_PASSWORD_MAX_BYTES = 512;

const AGENDA_PASSWORD_OPTIONS = [
    'memory_cost' => 32768,
    'time_cost' => 3,
    'threads' => 1,
];

function agendaPasswordValidateNew(
    string $password
): void {
    if (
        strlen($password) > AGENDA_PASSWORD_MAX_BYTES
        || !mb_check_encoding($password, 'UTF-8')
        || str_contains($password, "\0")
        || str_contains($password, "\r")
        || str_contains($password, "\n")
    ) {
        throw new DomainException(
            'Contraseña no válida.'
        );
    }

    $length = mb_strlen($password, 'UTF-8');

    if (
        $length < AGENDA_PASSWORD_MIN_CHARS
        || $length > AGENDA_PASSWORD_MAX_CHARS
    ) {
        throw new DomainException(
            'La contraseña debe tener entre 15 y 128 caracteres.'
        );
    }
}

function agendaPasswordHashNew(
    string $password
): string {
    agendaPasswordValidateNew($password);

    if (
        !defined('PASSWORD_ARGON2ID')
        || !in_array(
            'argon2id',
            password_algos(),
            true
        )
    ) {
        throw new RuntimeException(
            'Algoritmo de contraseñas no disponible.'
        );
    }

    return password_hash(
        $password,
        PASSWORD_ARGON2ID,
        AGENDA_PASSWORD_OPTIONS
    );
}

function agendaPasswordVerify(
    string $password,
    string $hash
): bool {
    // No aplicar la nueva longitud mínima
    // a credenciales históricas.
    if (
        $password === ''
        || strlen($password) > 4096
        || str_contains($password, "\0")
    ) {
        return false;
    }

    return password_verify(
        $password,
        $hash
    );
}
