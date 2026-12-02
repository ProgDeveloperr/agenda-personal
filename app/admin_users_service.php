<?php
declare(strict_types=1);

function adminUsersList(
    PDO $pdo,
    string $search,
    string $status,
    int $page
): array {
    $search = mb_substr(trim($search), 0, 100);

    if (!in_array($status, ['all', 'active', 'inactive'], true)) {
        $status = 'all';
    }

    $summary = $pdo->query(
        "SELECT COUNT(*) AS total,
                COALESCE(SUM(activo=1),0) AS active,
                COALESCE(SUM(activo=0),0) AS inactive,
                COALESCE(SUM(rol='ADMIN'),0) AS admins
         FROM usuarios"
    )->fetch(PDO::FETCH_ASSOC);

    $where = [];
    $params = [];

    if ($search !== '') {
        $where[] = "(username LIKE :username OR nombre LIKE :nombre)";

        $pattern = '%' . strtr($search, [
            '!' => '!!',
            '%' => '!%',
            '_' => '!_'
        ]) . '%';

        $where[count($where)-1] =
            "(username LIKE :username ESCAPE '!' "
            . "OR nombre LIKE :nombre ESCAPE '!')";

        $params['username'] = $pattern;
        $params['nombre'] = $pattern;
    }

    if ($status !== 'all') {
        $where[] = 'activo = :active';
        $params['active'] = $status === 'active' ? 1 : 0;
    }

    $condition = $where
        ? ' WHERE ' . implode(' AND ', $where)
        : '';

    $count = $pdo->prepare(
        'SELECT COUNT(*) FROM usuarios' . $condition
    );

    $count->execute($params);

    $filtered = (int)$count->fetchColumn();

    $size = 25;
    $pages = max(1, (int)ceil($filtered / $size));
    $page = max(1, min($page, $pages));
    $offset = ($page - 1) * $size;

    $query = $pdo->prepare(
        'SELECT id, username, nombre, rol, activo,
                ultimo_login_at, created_at
         FROM usuarios'
        . $condition
        . ' ORDER BY id DESC'
        . " LIMIT {$size} OFFSET {$offset}"
    );

    $query->execute($params);

    return [
        'summary' => $summary,
        'items' => $query->fetchAll(PDO::FETCH_ASSOC),
        'filtered' => $filtered,
        'page' => $page,
        'pages' => $pages,
        'search' => $search,
        'status' => $status,
    ];
}


function adminUsersMutate(
    PDO $pdo,
    int $actorId,
    string $actorVersion,
    int $targetId,
    string $action
): void {
    if (
        $actorId <= 0
        || $targetId <= 0
        || $actorId === $targetId
        || preg_match('/\A[1-9][0-9]*\z/D', $actorVersion) !== 1
        || !in_array(
            $action,
            ['suspend', 'reactivate', 'revoke'],
            true
        )
    ) {
        throw new DomainException('Operacion no permitida.');
    }

    if ($pdo->inTransaction()) {
        throw new RuntimeException('Unexpected transaction.');
    }

    $pdo->beginTransaction();

    try {
        $lock = $pdo->prepare(
            'SELECT id,rol,activo,auth_version
             FROM usuarios WHERE id=? FOR UPDATE'
        );

        $lock->execute([$actorId]);
        $actor = $lock->fetch(PDO::FETCH_ASSOC);
        $lock->closeCursor();

        if (
            !$actor
            || $actor['rol'] !== 'ADMIN'
            || (int)$actor['activo'] !== 1
            || (string)$actor['auth_version'] !== $actorVersion
        ) {
            throw new DomainException('Autorizacion revocada.');
        }

        $mfa = $pdo->prepare(
            'SELECT enabled_at FROM usuario_mfa
             WHERE user_id=? FOR UPDATE'
        );

        $mfa->execute([$actorId]);
        $mfaRow = $mfa->fetch(PDO::FETCH_ASSOC);
        $mfa->closeCursor();

        if (!$mfaRow || $mfaRow['enabled_at'] === null) {
            throw new DomainException('MFA obligatorio.');
        }

        $lock->execute([$targetId]);
        $target = $lock->fetch(PDO::FETCH_ASSOC);
        $lock->closeCursor();

        if (!$target || $target['rol'] !== 'USER') {
            throw new DomainException('Cuenta no administrable.');
        }

        $active = (int)$target['activo'];

        if (
            ($action === 'suspend' && $active !== 1)
            || ($action === 'reactivate' && $active !== 0)
            || ($action === 'revoke' && $active !== 1)
        ) {
            throw new DomainException(
                'El estado de la cuenta cambio o no admite la accion.'
            );
        }

        if ($action === 'revoke') {
            $update = $pdo->prepare(
                "UPDATE usuarios
                 SET auth_version=auth_version+1
                 WHERE id=? AND rol='USER' AND activo=1"
            );
            $update->execute([$targetId]);
            $expectedActive = 1;
        } else {
            $expectedActive = $action === 'suspend' ? 0 : 1;

            $update = $pdo->prepare(
                "UPDATE usuarios SET activo=?
                 WHERE id=? AND rol='USER' AND activo=?"
            );
            $update->execute([
                $expectedActive, $targetId, $active
            ]);
        }

        if ($update->rowCount() !== 1) {
            throw new RuntimeException('Account update failed.');
        }

        // R53 debe incrementar la version exactamente una vez.
        $verify = $pdo->prepare(
            "SELECT COUNT(*) FROM usuarios
             WHERE id=? AND rol='USER' AND activo=?
             AND auth_version=CAST(? AS DECIMAL(20,0))+1"
        );

        $verify->execute([
            $targetId,
            $expectedActive,
            (string)$target['auth_version']
        ]);

        if ((int)$verify->fetchColumn() !== 1) {
            throw new RuntimeException('Auth version contract failed.');
        }

        $audit = $pdo->prepare(
            'INSERT INTO admin_user_audit (
                actor_user_id,
                target_user_id,
                action_name,
                active_before,
                active_after,
                version_before,
                version_after,
                created_at_utc
            )
            SELECT ?, id, ?, ?, activo, ?,
                   auth_version, UTC_TIMESTAMP(6)
            FROM usuarios WHERE id=?'
        );

        $audit->execute([
            $actorId,
            $action,
            $active,
            (string)$target['auth_version'],
            $targetId
        ]);

        if ($audit->rowCount() !== 1) {
            throw new RuntimeException(
                'Administrative audit failed.'
            );
        }

        $pdo->commit();

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}


function adminUsersRecentAudit(PDO $pdo): array
{
    return $pdo->query(
        'SELECT id,actor_user_id,target_user_id,
                action_name,active_before,active_after,
                version_before,version_after,
                created_at_utc
         FROM admin_user_audit
         ORDER BY id DESC LIMIT 25'
    )->fetchAll(PDO::FETCH_ASSOC);
}
