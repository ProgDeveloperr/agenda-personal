<?php
declare(strict_types=1);

require_once __DIR__ . '/password_service.php';

final class AccountRateLimitException extends RuntimeException {}

function accountReserveAttempt(PDO $pdo, int $id): bool
{
    if ($id <= 0 || $pdo->inTransaction()) {
        throw new LogicException('Invalid account rate-limit context.');
    }
    $key = hash('sha256', 'ZYGY|ACCOUNT|REAUTH|' . $id);
    $slot = intdiv(time(), 900);
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare(
            'INSERT INTO registro_rate_limits (bucket_hash,ventana_slot,intentos) '
            . 'VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE '
            . 'intentos=IF(ventana_slot=VALUES(ventana_slot),LEAST(intentos+1,9),1), '
            . 'ventana_slot=VALUES(ventana_slot)'
        );
        $q->execute([$key, $slot]);
        $q = $pdo->prepare('SELECT intentos FROM registro_rate_limits WHERE bucket_hash=? FOR UPDATE');
        $q->execute([$key]);
        $count = $q->fetchColumn();
        $q->closeCursor();
        if ($count === false) {
            throw new RuntimeException('Account rate counter unavailable.');
        }
        $pdo->commit();
        return (int)$count <= 8;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function accountMutate(
    PDO $pdo,
    int $id,
    string $version,
    string $action,
    string $name = '',
    string $current = '',
    string $new = '',
    string $confirmation = ''
): void {
    if ($id <= 0 || preg_match('/\A[1-9][0-9]*\z/D', $version) !== 1
        || !in_array($action, ['profile', 'password', 'revoke'], true)) {
        throw new DomainException('Solicitud no válida.');
    }
    if ($pdo->inTransaction()) {
        throw new LogicException('Unexpected account transaction.');
    }
    if ($action === 'profile') {
        $name = trim($name);
        if ($name === '' || strlen($name) > 120 || !mb_check_encoding($name, 'UTF-8')
            || preg_match('/[\x00-\x1f\x7f]/', $name)) {
            throw new DomainException('Ingresá un nombre válido de hasta 120 bytes.');
        }
    } else {
        if ($current === '' || strlen($current) > 4096) {
            throw new DomainException('Ingresá tu contraseña actual.');
        }
        if ($action === 'password') {
            agendaPasswordValidateNew($new);
            if (strlen($confirmation) > AGENDA_PASSWORD_MAX_BYTES || !hash_equals($new, $confirmation)) {
                throw new DomainException('Las contraseñas no coinciden.');
            }
        }
        if (!accountReserveAttempt($pdo, $id)) {
            throw new AccountRateLimitException('Account verification rate limit.');
        }
    }
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT activo,auth_version,password_hash FROM usuarios WHERE id=? FOR UPDATE');
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        $q->closeCursor();
        if (!$row || (int)$row['activo'] !== 1 || (string)$row['auth_version'] !== $version) {
            throw new DomainException('Tu sesión ya no es válida. Volvé a ingresar.');
        }
        if ($action === 'profile') {
            $q = $pdo->prepare('UPDATE usuarios SET nombre=? WHERE id=?');
            $q->execute([$name, $id]);
        } else {
            if (!agendaPasswordVerify($current, (string)$row['password_hash'])) {
                throw new DomainException('La contraseña actual no es correcta.');
            }
            if ($action === 'password') {
                if (hash_equals($current, $new)) {
                    throw new DomainException('Elegí una contraseña diferente de la actual.');
                }
                $q = $pdo->prepare('UPDATE usuarios SET password_hash=? WHERE id=?');
                $q->execute([agendaPasswordHashNew($new), $id]);
            } else {
                $q = $pdo->prepare('UPDATE usuarios SET auth_version=auth_version+1 WHERE id=?');
                $q->execute([$id]);
            }
            if ($q->rowCount() !== 1) {
                throw new RuntimeException('Account mutation failed.');
            }
            $q = $pdo->prepare('SELECT COUNT(*) FROM usuarios WHERE id=? AND activo=1 AND auth_version=CAST(? AS DECIMAL(20,0))+1');
            $q->execute([$id, $version]);
            if ((int)$q->fetchColumn() !== 1) {
                throw new RuntimeException('Auth version contract failed.');
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
