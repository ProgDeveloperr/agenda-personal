<?php
declare(strict_types=1);

require_once __DIR__ . '/account_service.php';

function recoveryRequireEnvironment(PDO $pdo): void
{
    if ($pdo->inTransaction()
        || !in_array($pdo->query('SELECT DATABASE()')->fetchColumn(), ['agenda_r39_staging', 'agenda_personal'], true)) {
        throw new LogicException('Password recovery environment unavailable.');
    }
    $pdo->query('SELECT user_id,auth_version,key_hash,created_at_utc FROM usuario_password_recuperacion LIMIT 0')->closeCursor();
}

function recoveryUsernameValid(string $username): bool
{
    return preg_match('/\A[a-z][a-z0-9._-]{2,31}\z/D', $username) === 1;
}

function recoveryReject(): never
{
    throw new DomainException('No se pudo recuperar la cuenta. Revisá los datos.');
}

function recoveryReserveAttempt(PDO $pdo, string $username): bool
{
    recoveryRequireEnvironment($pdo);
    $slot = intdiv(time(), 900);
    $buckets = [
        [hash('sha256', 'ZYGY|PASSWORD_RECOVERY|GLOBAL'), 60],
        [hash('sha256', 'ZYGY|PASSWORD_RECOVERY|ACCOUNT|' . $username), 8],
    ];
    $pdo->beginTransaction();
    try {
        $upsert = $pdo->prepare(
            'INSERT INTO registro_rate_limits (bucket_hash,ventana_slot,intentos) '
            . 'VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE '
            . 'intentos=IF(ventana_slot=VALUES(ventana_slot),LEAST(intentos+1,?),1), '
            . 'ventana_slot=VALUES(ventana_slot)'
        );
        $read = $pdo->prepare('SELECT intentos FROM registro_rate_limits WHERE bucket_hash=? FOR UPDATE');
        $allowed = true;
        foreach ($buckets as [$key, $limit]) {
            $upsert->execute([$key, $slot, $limit + 1]);
            $read->execute([$key]);
            $count = $read->fetchColumn();
            $read->closeCursor();
            if ($count === false) {
                throw new RuntimeException('Recovery rate counter unavailable.');
            }
            if ((int)$count > $limit) {
                $allowed = false;
                break;
            }
        }
        $pdo->commit();
        return $allowed;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function recoveryGenerate(PDO $pdo, int $id, string $version, string $current): string
{
    recoveryRequireEnvironment($pdo);
    if ($id <= 0 || preg_match('/\A[1-9][0-9]*\z/D', $version) !== 1
        || $current === '' || strlen($current) > 4096) {
        recoveryReject();
    }
    if (!accountReserveAttempt($pdo, $id)) {
        throw new AccountRateLimitException('Recovery verification rate limit.');
    }
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT username,rol,activo,auth_version,password_hash FROM usuarios WHERE id=? FOR UPDATE');
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        $q->closeCursor();
        if (!$row || $row['rol'] !== 'USER' || (int)$row['activo'] !== 1
            || (string)$row['auth_version'] !== $version
            || !recoveryUsernameValid((string)$row['username'])
            || !agendaPasswordVerify($current, (string)$row['password_hash'])) {
            recoveryReject();
        }
        $raw = bin2hex(random_bytes(32));
        $q = $pdo->prepare(
            'INSERT INTO usuario_password_recuperacion (user_id,auth_version,key_hash,created_at_utc) '
            . 'VALUES (?,?,?,UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE '
            . 'auth_version=VALUES(auth_version),key_hash=VALUES(key_hash),created_at_utc=VALUES(created_at_utc)'
        );
        $q->execute([$id, $version, hash('sha256', $raw)]);
        $pdo->commit();
        return strtoupper(implode('-', str_split($raw, 8)));
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function recoveryReset(PDO $pdo, string $username, string $key, string $new, string $confirmation): void
{
    recoveryRequireEnvironment($pdo);
    if (strlen($username) > 64 || strlen($key) > 100) recoveryReject();
    $username = strtolower(trim($username));
    $key = strtolower(trim($key));
    if (!recoveryUsernameValid($username)
        || preg_match('/\A(?:[a-f0-9]{64}|[a-f0-9]{8}(?:-[a-f0-9]{8}){7})\z/D', $key) !== 1) {
        recoveryReject();
    }
    $keyHash = hash('sha256', str_replace('-', '', $key));
    agendaPasswordValidateNew($new);
    if (strlen($confirmation) > AGENDA_PASSWORD_MAX_BYTES || !hash_equals($new, $confirmation)) {
        throw new DomainException('Las contraseñas no coinciden.');
    }
    if (!recoveryReserveAttempt($pdo, $username)) {
        throw new AccountRateLimitException('Recovery attempt rate limit.');
    }
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT id,username,rol,activo,auth_version FROM usuarios WHERE username=? FOR UPDATE');
        $q->execute([$username]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        $q->closeCursor();
        if (!$row || !hash_equals((string)$row['username'], $username)
            || $row['rol'] !== 'USER' || (int)$row['activo'] !== 1) {
            recoveryReject();
        }
        $id = (int)$row['id'];
        $version = (string)$row['auth_version'];
        $q = $pdo->prepare('SELECT auth_version,key_hash FROM usuario_password_recuperacion WHERE user_id=? FOR UPDATE');
        $q->execute([$id]);
        $saved = $q->fetch(PDO::FETCH_ASSOC);
        $q->closeCursor();
        if (!$saved || (string)$saved['auth_version'] !== $version
            || !hash_equals((string)$saved['key_hash'], $keyHash)) {
            recoveryReject();
        }
        $q = $pdo->prepare('UPDATE usuarios SET password_hash=? WHERE id=? AND auth_version=? AND rol=\'USER\' AND activo=1');
        $q->execute([agendaPasswordHashNew($new), $id, $version]);
        if ($q->rowCount() !== 1) throw new RuntimeException('Recovery update failed.');
        $q = $pdo->prepare('SELECT COUNT(*) FROM usuarios WHERE id=? AND auth_version=CAST(? AS DECIMAL(20,0))+1');
        $q->execute([$id, $version]);
        if ((int)$q->fetchColumn() !== 1) throw new RuntimeException('Recovery version contract failed.');
        $q->closeCursor();
        $q = $pdo->prepare('DELETE FROM usuario_password_recuperacion WHERE user_id=? AND auth_version=?');
        $q->execute([$id, $version]);
        if ($q->rowCount() !== 1) throw new RuntimeException('Recovery consumption failed.');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
