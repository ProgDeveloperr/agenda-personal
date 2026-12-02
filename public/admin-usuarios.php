<?php
declare(strict_types=1);

require_once '/var/www/app/public_host.php';

try {
    $approvedHost = agendaPublicHost();
} catch (Throwable $e) {
    http_response_code(503);
    exit('Servicio temporalmente no disponible.');
}

$host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
$host = preg_replace('/:443$/', '', $host);
$proto = strtolower(trim(
    (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')
));

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header(
    "Content-Security-Policy: default-src 'none'; script-src 'sha256-W1bFzIoSqRoGgDTfjzMNpRSqm2+0bG4VUvEPGO4LPqM=' 'sha256-RL3ZC5EdMx/hhMAp6KCZvyW45OSilQKdriRTjfbQ/r0='; script-src-attr 'none'; "
    . "style-src 'self'; img-src 'self'; form-action 'self'; "
    . "base-uri 'none'; frame-ancestors 'none'"
);

if (!in_array(
    $host,
    [$approvedHost, $approvedHost . ':10000'],
    true
) || $proto !== 'https') {
    http_response_code(403);
    exit('Acceso HTTPS requerido.');
}

require_once '/var/www/app/security.php';
require_once '/var/www/app/registro_admin_service.php';
require_once '/var/www/app/admin_users_service.php';

try {
    $principal = contextoTenantWebActual();

    if (($principal['rol'] ?? '') !== 'ADMIN') {
        http_response_code(403);
        exit('Acceso no autorizado.');
    }

    $adminId = (int)$principal['id'];

    registroAdminExigir(db(), $adminId);

    if (
        !agendaMfaEnabled($adminId)
        || ($_SESSION['auth_mfa_verified_user_id'] ?? null) !== $adminId
    ) {
        http_response_code(403);
        exit('MFA obligatorio para administrar usuarios.');
    }

    $method = $_SERVER['REQUEST_METHOD'] ?? '';

    if (!in_array($method, ['GET', 'POST'], true)) {
        header('Allow: GET, POST');
        http_response_code(405);
        exit;
    }

    if ($method === 'POST') {
        if (!validarCsrf()) {
            http_response_code(403);
            exit('Token CSRF invalido.');
        }

        $action = $_POST['accion'] ?? null;
        $rawId = $_POST['user_id'] ?? null;

        $targetId = is_string($rawId)
            ? filter_var($rawId, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1]
            ])
            : false;

        if (
            $targetId === false
            || !is_string($action)
            || !in_array(
                $action,
                ['suspend', 'reactivate', 'revoke'],
                true
            )
            || ($_POST['confirm'] ?? null) !== '1'
        ) {
            http_response_code(400);
            exit('Solicitud no valida.');
        }

        try {
            adminUsersMutate(
                db(),
                $adminId,
                (string)($_SESSION['auth_version'] ?? ''),
                $targetId,
                $action
            );
        } catch (DomainException $e) {
            http_response_code(409);
            exit('Operacion no permitida para esta cuenta.');
        }

        $_SESSION['r54_admin_flash'] = match ($action) {
            'suspend' => 'Cuenta suspendida correctamente.',
            'reactivate' => 'Cuenta reactivada correctamente.',
            'revoke' => 'Sesiones revocadas correctamente.',
        };

        header('Location: /admin-usuarios.php', true, 303);
        exit;
    }

    $search = is_string($_GET['q'] ?? null)
        ? $_GET['q'] : '';

    $status = is_string($_GET['status'] ?? null)
        ? $_GET['status'] : 'all';

    $page = filter_var(
        $_GET['page'] ?? '1',
        FILTER_VALIDATE_INT
    );

    $data = adminUsersList(
        db(),
        $search,
        $status,
        $page === false ? 1 : $page
    );

    $auditEvents = adminUsersRecentAudit(db());

} catch (DomainException $e) {
    http_response_code(403);
    exit('Acceso no autorizado.');
} catch (Throwable $e) {
    error_log('R54 admin users: ' . get_class($e));
    http_response_code(503);
    exit('Servicio temporalmente no disponible.');
}

$flash = (string)($_SESSION['r54_admin_flash'] ?? '');
unset($_SESSION['r54_admin_flash']);

function r54e(mixed $value): string {
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function r54Page(array $data, int $page): string {
    return '/admin-usuarios.php?' . http_build_query([
        'q' => $data['search'],
        'status' => $data['status'],
        'page' => $page,
    ]);
}
?>
<!doctype html>
<html lang="es" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="theme-color" content="#070922">
<title>Usuarios · zYgY</title>
<script src="/assets/js/theme-bootstrap.js?v=5b56c5cc8a12a91a068034df8f330da514aa9b6fb46c6e1552f10f18ee0b3ea3" integrity="sha256-W1bFzIoSqRoGgDTfjzMNpRSqm2+0bG4VUvEPGO4LPqM="></script>
<link rel="stylesheet" href="/assets/css/r54-admin-users.css?v=<?= hash_file('sha256', __DIR__ . '/assets/css/r54-admin-users.css') ?>">
<script src="/assets/js/theme-switcher.js?v=44bdd90b911d331fe184c029e8a099bf25b8e4e4a295029dae24538df6d0febd" integrity="sha256-RL3ZC5EdMx/hhMAp6KCZvyW45OSilQKdriRTjfbQ/r0=" defer></script>
</head>
<body>
<svg width="0" height="0" class="icon-sprite" aria-hidden="true" focusable="false">
  <symbol id="i-users" viewBox="0 0 24 24"><circle cx="9" cy="8" r="3.6"/><path d="M2.5 20c0-3.6 2.9-6 6.5-6s6.5 2.4 6.5 6"/><path d="M16 4.6a3.5 3.5 0 0 1 0 6.8M18 14.4c2.2.7 3.5 2.7 3.5 5.6"/></symbol>
  <symbol id="i-check-user" viewBox="0 0 24 24"><circle cx="10" cy="8" r="3.8"/><path d="M3 20c0-3.7 3.1-6 7-6 1.4 0 2.7.3 3.8.9"/><path d="M15.5 18.2l2.2 2.2 4-4.4"/></symbol>
  <symbol id="i-pause-user" viewBox="0 0 24 24"><circle cx="10" cy="8" r="3.8"/><path d="M3 20c0-3.7 3.1-6 7-6 1 0 2 .15 2.9.5"/><path d="M17 15.5v5M20.5 15.5v5"/></symbol>
  <symbol id="i-shield" viewBox="0 0 24 24"><path d="M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6l8-3z"/><path d="M8.5 12l2.5 2.5 4.5-5"/></symbol>
  <symbol id="i-search" viewBox="0 0 24 24"><circle cx="11" cy="11" r="6.5"/><path d="M20 20l-4.2-4.2"/></symbol>
  <symbol id="i-arrow-l" viewBox="0 0 24 24"><path d="M19 12H5M11 18l-6-6 6-6"/></symbol>
  <symbol id="i-arrow-r" viewBox="0 0 24 24"><path d="M5 12h14M13 6l6 6-6 6"/></symbol>
  <symbol id="i-lock" viewBox="0 0 24 24"><rect x="4.5" y="10.5" width="15" height="10.5" rx="3"/><path d="M8 10.5V7.8a4 4 0 0 1 8 0v2.7"/></symbol>
  <symbol id="i-key" viewBox="0 0 24 24"><circle cx="7.5" cy="15.5" r="4"/><path d="M10.5 12.5L20 3M16 7l3 3M14 9l2 2"/></symbol>
  <symbol id="i-ban" viewBox="0 0 24 24"><circle cx="12" cy="12" r="8.5"/><path d="M6 6l12 12"/></symbol>
  <symbol id="i-check" viewBox="0 0 24 24"><path d="M5 12.5l4.5 4.5L19 7.5"/></symbol>
  <symbol id="i-list" viewBox="0 0 24 24"><path d="M8 6h12M8 12h12M8 18h12"/><circle cx="4" cy="6" r="1"/><circle cx="4" cy="12" r="1"/><circle cx="4" cy="18" r="1"/></symbol>
  <symbol id="i-pulse" viewBox="0 0 24 24"><path d="M3 12h4l2.5-6 4 12 2.5-6H21"/></symbol>
  <symbol id="i-chev" viewBox="0 0 24 24"><path d="M9 6l6 6-6 6"/></symbol>
  <symbol id="i-mail" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="3"/><path d="M3.5 7.5l8.5 6 8.5-6"/></symbol>
</svg>
<div class="sky" aria-hidden="true"><i class="s1"></i><i class="s2"></i><i class="s3"></i><i class="s4"></i></div>
<header class="topbar">
  <div class="topbar-in">
    <a class="brand" href="/" aria-label="Inicio de zYgY">
      <img src="/assets/img/zygy-logo-definitivo-r49.webp?v=1" alt="zYgY WORKSPACE" width="1100" height="370">
    </a>
    <div class="crumbs" aria-hidden="true">Workspace <svg class="i " aria-hidden="true"><use href="#i-chev"/></svg> <b>Administración</b> <svg class="i " aria-hidden="true"><use href="#i-chev"/></svg> Usuarios</div>
    <div class="r54-topbar-actions">
      <div class="app-header-status"></div>
      <a class="btn back" href="/" aria-label="Volver al dashboard"><svg class="i " aria-hidden="true"><use href="#i-arrow-l"/></svg><span class="t-long">Volver al dashboard</span><span class="t-short">Dashboard</span></a>
    </div>
  </div>
</header>
<main class="shell">
<?php if ($flash !== ''): ?>
<p class="notice" role="status"><svg class="i" aria-hidden="true"><use href="#i-shield"/></svg><?= r54e($flash) ?></p>
<?php endif; ?>
<section class="hero" aria-labelledby="t">
    <img class="hero-saturn" alt="" aria-hidden="true" width="720" height="407" src="/assets/img/r54-admin-saturn.webp">
    <div class="hero-in">
      <p class="eyebrow">WORKSPACE / ADMINISTRACIÓN</p>
      <h1 id="t">Gestión de <span class="grad">usuarios</span></h1>
      <p class="subtext">Administrá el acceso y la seguridad de las cuentas.</p>
      <span class="secure"><span class="dot"></span>Sesión administrativa verificada con MFA</span>
    </div>
  </section>
<?php
$total = (int)$data['summary']['total'];
$activeCount = (int)$data['summary']['active'];
$inactiveCount = (int)$data['summary']['inactive'];
$adminCount = (int)$data['summary']['admins'];
$stats = [
    ['all', 'Usuarios', 'users', $total, $activeCount],
    ['ok', 'Activos', 'check-user', $activeCount, $activeCount],
    ['warn', 'Suspendidos', 'pause-user', $inactiveCount, $inactiveCount],
    ['adm', 'Administradores', 'shield', $adminCount, $adminCount],
];
?>
<section class="stats" aria-label="Resumen de usuarios">
<?php foreach ($stats as [$kind, $label, $icon, $count, $meterValue]): ?>
  <div class="stat stat--<?= r54e($kind) ?>">
    <div class="stat-top"><span><?= r54e($label) ?></span><span class="stat-ic"><svg class="i" aria-hidden="true"><use href="#i-<?= r54e($icon) ?>"/></svg></span></div>
    <strong><?= $count ?></strong>
    <small><?= $kind === 'all' ? 'Cuentas registradas' : ($total > 0 ? (int)round(100 * $count / $total) : 0) . ' % del total' ?></small>
    <div class="meter<?= $kind === 'all' ? ' split' : '' ?><?= $total === 0 ? ' is-empty' : '' ?>" aria-hidden="true"><progress max="<?= max(1,$total) ?>" value="<?= $meterValue ?>"></progress></div>
  </div>
<?php endforeach; ?>
</section>
<section class="panel" aria-labelledby="dir">
    <div class="panel-head">
      <div>
        <h2 id="dir"><span class="h-ic"><svg class="i " aria-hidden="true"><use href="#i-search"/></svg></span>Directorio de cuentas</h2>
        <p class="panel-sub">Buscá por usuario o nombre y filtrá por estado.</p>
      </div>
      <span class="pill"><b><?= (int)$data['filtered'] ?></b> cuentas encontradas</span>
    </div>

    <form method="get" action="/admin-usuarios.php" class="filters">
      <div class="field">
        <label class="lbl" for="q">Buscar</label>
        <div class="control"><svg class="i " aria-hidden="true"><use href="#i-search"/></svg><input id="q" type="search" name="q" maxlength="100" value="<?= r54e($data['search']) ?>" placeholder="Usuario o nombre"></div>
      </div>
      <div class="field">
        <label class="lbl" for="status">Estado</label>
        <select id="status" name="status">
          <option value="all" <?= $data['status'] === 'all' ? 'selected' : '' ?>>Todos</option>
          <option value="active" <?= $data['status'] === 'active' ? 'selected' : '' ?>>Activos</option>
          <option value="inactive" <?= $data['status'] === 'inactive' ? 'selected' : '' ?>>Suspendidos</option>
        </select>
      </div>
      <button class="primary" type="submit">Filtrar</button>
      <a class="btn" href="/admin-usuarios.php">Limpiar</a>
    </form>
  </section>
<section class="panel" aria-labelledby="reg">
  <div class="panel-head"><div>
    <h2 id="reg"><span class="h-ic"><svg class="i" aria-hidden="true"><use href="#i-users"/></svg></span>Usuarios registrados</h2>
    <p class="panel-sub">Confirmá cada acción antes de aplicarla: se registra en la actividad administrativa.</p>
  </div></div>
  <div class="table-wrap">
    <table aria-label="Usuarios registrados">
      <thead><tr><th scope="col">ID</th><th scope="col">Usuario</th><th scope="col">Rol</th><th scope="col">Estado</th><th scope="col">Último acceso</th><th scope="col">Acciones</th></tr></thead>
      <tbody>
      <?php foreach ($data['items'] as $user):
        $isActive = (int)$user['activo'] === 1;
        $isAdmin = $user['rol'] === 'ADMIN';
        $initial = preg_match('/^./us', (string)$user['username'], $letter) ? strtoupper($letter[0]) : '?';
      ?>
        <tr class="<?= $isActive ? 'is-active' : 'is-inactive' ?>">
          <td data-label="ID" class="c-id">#<?= r54e($user['id']) ?></td>
          <td data-label="Usuario" class="c-user"><span class="who">
            <span class="avatar avatar--<?= (int)$user['id'] % 6 ?>" aria-hidden="true"><?= r54e($initial) ?></span>
            <span class="who-t"><strong><?= r54e($user['username']) ?></strong><small><?= r54e($user['nombre']) ?></small></span>
          </span></td>
          <td data-label="Rol"><span class="role <?= $isAdmin ? 'role--admin' : 'role--user' ?>"><?= r54e($user['rol']) ?></span></td>
          <td data-label="Estado"><span class="state <?= $isActive ? 'state--active' : 'state--inactive' ?>"><i aria-hidden="true"></i><?= $isActive ? 'Activo' : 'Suspendido' ?></span></td>
          <td data-label="Último acceso"><?php if (!empty($user['ultimo_login_at'])): ?><time><?= r54e($user['ultimo_login_at']) ?></time><?php else: ?><span class="never">Sin accesos</span><?php endif; ?></td>
          <td data-label="Acciones" class="c-act">
          <?php if ($user['rol'] === 'USER'): ?>
            <form method="post" action="/admin-usuarios.php" class="emit-form account-action">
              <input type="hidden" name="csrf_token" value="<?= r54e(csrfToken()) ?>">
              <input type="hidden" name="user_id" value="<?= r54e($user['id']) ?>">
              <select name="accion" required aria-label="Acción administrativa para <?= r54e($user['username']) ?>">
                <option value="" selected disabled>Elegir acción</option>
                <?php if ($isActive): ?>
                <option value="suspend">Suspender</option>
                <option value="revoke">Revocar sesiones</option>
                <?php else: ?>
                <option value="reactivate">Reactivar</option>
                <?php endif; ?>
              </select>
              <label class="check"><input type="checkbox" name="confirm" value="1" required><span class="box" aria-hidden="true"></span>Confirmo la acción</label>
              <button class="revoke" type="submit">Aplicar</button>
            </form>
          <?php else: ?>
            <span class="protected"><svg class="i" aria-hidden="true"><use href="#i-lock"/></svg>Protegida</span>
          <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$data['items']): ?><tr class="empty-row"><td colspan="6">No se encontraron usuarios.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <div class="table-foot">
    <p class="fine">Mostrando <?= count($data['items']) ?> de <?= (int)$data['filtered'] ?> cuentas.</p>
    <nav class="pager" aria-label="Paginación">
      <?php if ($data['page'] > 1): ?><a class="btn back" href="<?= r54e(r54Page($data,$data['page']-1)) ?>"><svg class="i" aria-hidden="true"><use href="#i-arrow-l"/></svg>Anterior</a><?php endif; ?>
      <span class="page">Página <?= (int)$data['page'] ?> de <?= (int)$data['pages'] ?></span>
      <?php if ($data['page'] < $data['pages']): ?><a class="btn next" href="<?= r54e(r54Page($data,$data['page']+1)) ?>">Siguiente<svg class="i" aria-hidden="true"><use href="#i-arrow-r"/></svg></a><?php endif; ?>
    </nav>
  </div>
</section>
<section class="panel" aria-labelledby="act">
  <div class="panel-head"><div>
    <h2 id="act"><span class="h-ic"><svg class="i" aria-hidden="true"><use href="#i-pulse"/></svg></span>Actividad administrativa</h2>
    <p class="panel-sub">Últimas 25 operaciones confirmadas.</p>
  </div><span class="pill">Fecha en UTC</span></div>
  <?php if ($auditEvents): ?>
  <ol class="feed">
    <?php foreach ($auditEvents as $event):
      [$opClass,$opName,$opIcon] = match ($event['action_name']) {
        'suspend' => ['suspend','Suspensión','ban'],
        'reactivate' => ['reactivate','Reactivación','check'],
        'revoke' => ['revoke','Revocación de sesiones','key'],
        default => ['unknown','Desconocida','list'],
      };
    ?>
    <li class="op op--<?= r54e($opClass) ?>">
      <span class="op-ic"><svg class="i" aria-hidden="true"><use href="#i-<?= r54e($opIcon) ?>"/></svg></span>
      <div class="op-b"><strong><?= r54e($opName) ?></strong><span>Administrador <b>#<?= r54e($event['actor_user_id']) ?></b> · Cuenta <b>#<?= r54e($event['target_user_id']) ?></b></span></div>
      <div class="op-m"><span class="ev">Evento #<?= r54e($event['id']) ?></span><time><?= r54e($event['created_at_utc']) ?></time></div>
    </li>
    <?php endforeach; ?>
  </ol>
  <?php else: ?><p class="fine">Todavía no hay operaciones registradas.</p><?php endif; ?>
  <p class="fine audit-note">Solo se registran operaciones confirmadas. El historial no puede modificarse desde el panel.</p>
</section>
<section class="invite" aria-labelledby="inv">
    <div class="invite-l">
      <span class="invite-ic"><svg class="i " aria-hidden="true"><use href="#i-mail"/></svg></span>
      <div>
        <h2 id="inv">Invitaciones</h2>
        <p>Gestioná el acceso de nuevas cuentas a zYgY.</p>
      </div>
    </div>
    <a class="btn primary" href="/admin-invitaciones.php">Administrar invitaciones<svg class="i " aria-hidden="true"><use href="#i-arrow-r"/></svg></a>
  </section>
<footer class="footer">zYgY WORKSPACE / ACCESO PRIVADO</footer>
</main>
</body>
</html>
