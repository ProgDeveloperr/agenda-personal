<?php
declare(strict_types=1);

require_once __DIR__ . '/account_service.php';

final class PersonalExportLimitException extends RuntimeException {}

// Only the approved application and disposable test databases are supported.
function personalExportRequireEnvironment(PDO $pdo): void
{
    if ($pdo->inTransaction()
        || !in_array($pdo->query('SELECT DATABASE()')->fetchColumn(), ['agenda_r39_staging', 'agenda_personal'], true)) {
        throw new LogicException('Personal export environment unavailable.');
    }
}

function personalExportQueries(): array
{
    // Every query has exactly one bound owner. Related IDs are returned only
    // when their owner matches the exported row, even if a bad FK link exists.
    return [
        'preferencias' => 'SELECT fecha_nacimiento,horizonte_vida_anios,created_at,updated_at FROM preferencias_usuario WHERE user_id=? ORDER BY user_id',
        'materias' => 'SELECT CAST(id AS CHAR) AS id,nombre,codigo,cuatrimestre,turno,comision,docente,color,activa,created_at,updated_at FROM materias WHERE user_id=? ORDER BY id',
        'eventos_academicos' => 'SELECT CAST(e.id AS CHAR) AS id,CAST(m.id AS CHAR) AS materia_id,e.titulo,e.tipo,e.fecha,e.hora,e.lugar,e.descripcion,e.estado,e.nota,e.created_at,e.updated_at FROM eventos_academicos e LEFT JOIN materias m ON m.id=e.materia_id AND m.user_id=e.user_id WHERE e.user_id=? ORDER BY e.id',
        'series_tareas' => 'SELECT CAST(s.id AS CHAR) AS id,CAST(m.id AS CHAR) AS materia_id,CAST(e.id AS CHAR) AS evento_id,s.titulo,s.descripcion,s.prioridad,s.frecuencia,s.intervalo,s.fecha_inicio,s.fecha_fin,s.hora_limite,s.activa,s.created_at,s.updated_at FROM series_tareas s LEFT JOIN materias m ON m.id=s.materia_id AND m.user_id=s.user_id LEFT JOIN eventos_academicos e ON e.id=s.evento_id AND e.user_id=s.user_id WHERE s.user_id=? ORDER BY s.id',
        'tareas' => 'SELECT CAST(t.id AS CHAR) AS id,CAST(m.id AS CHAR) AS materia_id,CAST(e.id AS CHAR) AS evento_id,CAST(s.id AS CHAR) AS serie_id,t.titulo,t.descripcion,t.prioridad,t.estado,t.fecha_limite,t.hora_limite,t.fecha_ocurrencia,t.completada_at,t.created_at,t.updated_at FROM tareas t LEFT JOIN materias m ON m.id=t.materia_id AND m.user_id=t.user_id LEFT JOIN eventos_academicos e ON e.id=t.evento_id AND e.user_id=t.user_id LEFT JOIN series_tareas s ON s.id=t.serie_id AND s.user_id=t.user_id WHERE t.user_id=? ORDER BY t.id',
        'calendario_vida' => 'SELECT CAST(id AS CHAR) AS id,indice_mes,nivel,nota,updated_at FROM calendario_vida WHERE user_id=? ORDER BY indice_mes',
        'notificaciones' => 'SELECT CAST(n.id AS CHAR) AS id,n.origen,CAST(e.id AS CHAR) AS evento_id,CAST(t.id AS CHAR) AS tarea_id,n.tipo,n.titulo,n.mensaje,n.fecha_objetivo,n.leida_at,n.descartada_at,n.resuelta_at,n.created_at,n.updated_at FROM notificaciones n LEFT JOIN eventos_academicos e ON e.id=n.evento_id AND e.user_id=n.user_id LEFT JOIN tareas t ON t.id=n.tarea_id AND t.user_id=n.user_id WHERE n.user_id=? ORDER BY n.id',
        'aceptaciones_legales' => 'SELECT terminos_version,terminos_sha256,privacidad_version,privacidad_sha256,adulto_declarado,aceptado_at_utc FROM usuario_aceptaciones_legales WHERE user_id=? ORDER BY terminos_version,privacidad_version',
        'registro_por_invitacion' => 'SELECT utilizado_at FROM invitaciones_registro WHERE utilizado_por_user_id=? ORDER BY id',
        'acciones_administrativas_sobre_mi_cuenta' => 'SELECT action_name,active_before,active_after,created_at_utc FROM admin_user_audit WHERE target_user_id=? ORDER BY id',
        'mfa_estado' => 'SELECT IF(enabled_at IS NULL,0,1) AS habilitado,enabled_at FROM usuario_mfa WHERE user_id=? ORDER BY user_id',
        'recuperacion_estado' => 'SELECT IF(r.auth_version=u.auth_version AND u.activo=1 AND u.rol=\'USER\',1,0) AS disponible,r.created_at_utc FROM usuario_password_recuperacion r JOIN usuarios u ON u.id=r.user_id WHERE r.user_id=? ORDER BY r.user_id',
    ];
}

function personalExportEncode(mixed $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function personalExportAppend(string &$out, string $part, int $maxBytes): void
{
    if (strlen($part) > $maxBytes - strlen($out)) {
        throw new PersonalExportLimitException('La exportación supera el límite. Solicitá una copia por el canal de privacidad.');
    }
    $out .= $part;
}

function personalExportCreate(PDO $pdo, int $id, string $version, string $password): string
{
    personalExportRequireEnvironment($pdo);
    if ($id <= 0 || preg_match('/\A[1-9][0-9]*\z/D', $version) !== 1
        || $password === '' || strlen($password) > 4096) {
        throw new DomainException('Solicitud no válida.');
    }
    // Reuse the existing shared account reauthentication limiter. Only this
    // counter is written; the export snapshot itself is read-only.
    if (!accountReserveAttempt($pdo, $id)) {
        throw new AccountRateLimitException('Export reauthentication rate limit.');
    }
    $maxBytes = 8 * 1024 * 1024;
    $maxRows = 10000;
    $maxTotal = 25000;
    $total = 0;
    $buffered = $pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
    $cursor = null;
    try {
        // SET TRANSACTION applies only to the next transaction, not the session default.
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        $pdo->beginTransaction();
        $cursor = $pdo->prepare('SELECT CAST(id AS CHAR) AS id,username,nombre,rol,activo,ultimo_login_at,created_at,updated_at,password_hash,auth_version FROM usuarios WHERE id=?');
        $cursor->execute([$id]);
        $profile = $cursor->fetch(PDO::FETCH_ASSOC);
        $cursor->closeCursor();
        if (!$profile || (int)$profile['activo'] !== 1 || (string)$profile['auth_version'] !== $version
            || !agendaPasswordVerify($password, (string)$profile['password_hash'])) {
            throw new DomainException('No se pudo verificar tu cuenta.');
        }
        unset($profile['password_hash'], $profile['auth_version']);
        $out = '{"formato":"zygy.personal-data","version":1,"generado_at_utc":'
            . personalExportEncode(gmdate('Y-m-d\TH:i:s\Z'))
            . ',"perfil":' . personalExportEncode($profile) . ',"datos":{';
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $firstSection = true;
        foreach (personalExportQueries() as $section => $sql) {
            personalExportAppend($out, ($firstSection ? '' : ',') . personalExportEncode($section) . ':[', $maxBytes);
            $firstSection = false;
            $cursor = $pdo->prepare($sql . ' LIMIT 10001');
            $cursor->execute([$id]);
            $count = 0;
            while (($row = $cursor->fetch(PDO::FETCH_ASSOC)) !== false) {
                if (++$count > $maxRows || ++$total > $maxTotal) {
                    throw new PersonalExportLimitException('La exportación supera el límite. Solicitá una copia por el canal de privacidad.');
                }
                personalExportAppend($out, ($count === 1 ? '' : ',') . personalExportEncode($row), $maxBytes);
            }
            $cursor->closeCursor();
            personalExportAppend($out, ']', $maxBytes);
        }
        personalExportAppend($out, "}}\n", $maxBytes);
        $pdo->commit();
        // Fresh check after the snapshot: do not deliver if a credential change,
        // suspension or explicit session revocation occurred during collection.
        $cursor = $pdo->prepare('SELECT activo,auth_version FROM usuarios WHERE id=?');
        $cursor->execute([$id]);
        $latest = $cursor->fetch(PDO::FETCH_ASSOC);
        $cursor->closeCursor();
        if (!$latest || (int)$latest['activo'] !== 1 || (string)$latest['auth_version'] !== $version) {
            throw new DomainException('Tu sesión ya no es válida. Volvé a ingresar.');
        }
        return $out;
    } finally {
        if ($cursor instanceof PDOStatement) $cursor->closeCursor();
        if ($pdo->inTransaction()) $pdo->rollBack();
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, (bool)$buffered);
    }
}
