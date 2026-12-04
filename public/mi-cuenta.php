<?php
declare(strict_types=1);

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; script-src 'sha256-W1bFzIoSqRoGgDTfjzMNpRSqm2+0bG4VUvEPGO4LPqM=' 'sha256-RL3ZC5EdMx/hhMAp6KCZvyW45OSilQKdriRTjfbQ/r0='; script-src-attr 'none'; style-src 'self'; img-src 'self'; manifest-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
require_once '/var/www/app/public_host.php';
require_once '/var/www/app/security.php';
require_once '/var/www/app/account_service.php';
require_once '/var/www/app/password_recovery_service.php';
require_once '/var/www/app/personal_export_service.php';

try {
    $approvedHost = agendaPublicHost();
    $host = preg_replace('/:443$/', '', strtolower((string)($_SERVER['HTTP_HOST'] ?? '')));
    $proto = strtolower(trim((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
    if (!in_array($host, [$approvedHost, $approvedHost . ':10000'], true) || $proto !== 'https') {
        http_response_code(403);
        exit('Acceso HTTPS requerido.');
    }
    header('Strict-Transport-Security: max-age=31536000');
    $principal = contextoTenantWebActual();
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        header('Allow: GET, POST');
        http_response_code(405);
        exit;
    }
    $error = '';
    $recoveryKey = '';
    if ($method === 'POST') {
        if (!validarCsrf()) {
            http_response_code(403);
            exit('Token CSRF inválido.');
        }
        $action = $_POST['accion'] ?? null;
        if (!is_string($action) || !in_array($action, ['profile', 'password', 'revoke', 'recovery', 'export'], true)
            || array_key_exists('user_id', $_POST) || array_key_exists('username', $_POST)
            || (in_array($action, ['revoke', 'recovery'], true) && ($_POST['confirm'] ?? null) !== '1')) {
            http_response_code(400);
            exit('Solicitud no válida.');
        }
        foreach (['nombre', 'current_password', 'new_password', 'confirm_password'] as $field) {
            if (isset($_POST[$field]) && !is_string($_POST[$field])) {
                http_response_code(400);
                exit('Solicitud no válida.');
            }
        }
        if ($action === 'export' && (array_diff(array_keys($_POST), ['accion', 'csrf_token', 'current_password'])
            || !isset($_POST['current_password']) || $_GET !== [])) {
            http_response_code(400);
            exit('Solicitud no válida.');
        }
        if ($action === 'recovery' && $principal['rol'] !== 'USER') {
            http_response_code(403);
            exit('Solicitud no disponible.');
        }
        try {
            if ($action === 'export') {
                $json = personalExportCreate(db(), (int)$principal['id'],
                    (string)($_SESSION['auth_version'] ?? ''), $_POST['current_password']);
                header('Content-Type: application/json; charset=UTF-8');
                header('Content-Disposition: attachment; filename="zygy-mis-datos-' . gmdate('Y-m-d') . '.json"');
                echo $json;
                exit;
            }
            if ($action === 'recovery') {
                $recoveryKey = recoveryGenerate(db(), (int)$principal['id'],
                    (string)($_SESSION['auth_version'] ?? ''), $_POST['current_password'] ?? '');
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            } else {
            accountMutate(db(), (int)$principal['id'], (string)($_SESSION['auth_version'] ?? ''), $action,
                $_POST['nombre'] ?? '', $_POST['current_password'] ?? '',
                $_POST['new_password'] ?? '', $_POST['confirm_password'] ?? '');
            if ($action === 'profile') {
                $_SESSION['r54_account_flash'] = 'Perfil actualizado correctamente.';
                header('Location: /mi-cuenta.php', true, 303);
            } else {
                agendaCerrarSesionAutenticada();
                header('Location: /login.php', true, 303);
            }
            exit;
            }
        } catch (AccountRateLimitException) {
            http_response_code(429);
            header('Retry-After: 900');
            $error = 'Demasiados intentos. Volvé a intentarlo en unos minutos.';
        } catch (PersonalExportLimitException) {
            http_response_code(422);
            $error = 'La exportación supera el límite. Solicitá una copia por el canal de privacidad.';
        } catch (DomainException $e) {
            http_response_code(422);
            $error = $e->getMessage();
        }
    }
    $flash = (string)($_SESSION['r54_account_flash'] ?? '');
    unset($_SESSION['r54_account_flash']);
    $csrf = csrfToken();
} catch (Throwable $e) {
    error_log('zYgY account: ' . get_class($e));
    http_response_code(503);
    exit('Servicio temporalmente no disponible.');
}

function accountEscape(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!doctype html>
<html lang="es" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Mi cuenta · zYgY</title>
<script src="/assets/js/theme-bootstrap.js?v=5b56c5cc8a12a91a068034df8f330da514aa9b6fb46c6e1552f10f18ee0b3ea3" integrity="sha256-W1bFzIoSqRoGgDTfjzMNpRSqm2+0bG4VUvEPGO4LPqM="></script>
<link rel="stylesheet" href="/assets/css/r54-my-account.css?v=<?= hash_file('sha256', __DIR__ . '/assets/css/r54-my-account.css') ?>">
<script src="/assets/js/theme-switcher.js?v=44bdd90b911d331fe184c029e8a099bf25b8e4e4a295029dae24538df6d0febd" integrity="sha256-RL3ZC5EdMx/hhMAp6KCZvyW45OSilQKdriRTjfbQ/r0=" defer></script>
<link rel="icon" href="/assets/icons/agil-hola-taskbar-32.png?v=3e4f3c6e8665eba2" sizes="32x32" type="image/png">
<link rel="manifest" href="/manifest.webmanifest?v=cba488cbbc0c086a">
</head>
<body>
<header class="account-header"><div class="header-inner">
    <a href="/" aria-label="zYgY, inicio"><img src="/assets/img/zygy-logo-definitivo-r49.webp?v=1" alt="zYgY Workspace" width="1100" height="370"></a>
    <div class="app-header-status"><a class="back" href="/">Volver a Inicio</a></div>
</div></header>
<main class="account-main">
    <div class="intro"><span class="eyebrow">WORKSPACE / CUENTA</span><h1>Mi cuenta<span>.</span></h1><p>Tu perfil y la seguridad de tu espacio personal.</p></div>
    <?php if ($error !== ''): ?><p class="notice error" role="alert"><?= accountEscape($error) ?></p><?php endif; ?>
    <?php if ($flash !== ''): ?><p class="notice success" role="status"><?= accountEscape($flash) ?></p><?php endif; ?>
    <div class="account-grid">
        <section class="panel" aria-labelledby="profile-title">
            <span class="eyebrow">01 / IDENTIDAD</span><h2 id="profile-title">Perfil personal</h2><p>Elegí cómo querés que te identifiquemos.</p>
            <form method="post" action="/mi-cuenta.php">
                <input type="hidden" name="csrf_token" value="<?= accountEscape($csrf) ?>">
                <input type="hidden" name="accion" value="profile">
                <label for="name">Nombre</label><input id="name" name="nombre" autocomplete="name" maxlength="120" required value="<?= accountEscape($principal['nombre']) ?>">
                <label for="username">Nombre de usuario</label><input id="username" autocomplete="username" readonly value="<?= accountEscape($principal['username']) ?>">
                <small>Tu usuario de acceso no se modifica desde aquí.</small>
                <button type="submit" class="primary">Guardar cambios</button>
            </form>
            <div class="plan"><span class="eyebrow">ACCESO ACTUAL</span><h3>Acceso por invitación</h3><p>Disfrutá las herramientas disponibles en zYgY.</p></div>
        </section>
        <section class="panel" aria-labelledby="password-title">
            <span class="eyebrow">02 / SEGURIDAD</span><h2 id="password-title">Cambiar contraseña</h2><p>Al actualizarla, tendrás que iniciar sesión de nuevo en todos tus dispositivos.</p>
            <form method="post" action="/mi-cuenta.php">
                <input type="hidden" name="csrf_token" value="<?= accountEscape($csrf) ?>">
                <input type="hidden" name="accion" value="password">
                <label for="current">Contraseña actual</label><input id="current" type="password" name="current_password" autocomplete="current-password" required maxlength="4096">
                <label for="new">Nueva contraseña</label><input id="new" type="password" name="new_password" autocomplete="new-password" minlength="15" required>
                <small>Entre 15 y 128 caracteres.</small>
                <label for="confirm">Confirmar nueva contraseña</label><input id="confirm" type="password" name="confirm_password" autocomplete="new-password" minlength="15" required>
                <button type="submit" class="primary">Actualizar contraseña</button>
            </form>
        </section>
        <section class="panel sessions" aria-labelledby="sessions-title">
            <span class="eyebrow">03 / DISPOSITIVOS</span><h2 id="sessions-title">Cerrar todas mis sesiones</h2><p>Incluye la sesión actual. Tus datos y tu contraseña se conservan.</p>
            <form method="post" action="/mi-cuenta.php">
                <input type="hidden" name="csrf_token" value="<?= accountEscape($csrf) ?>">
                <input type="hidden" name="accion" value="revoke">
                <label for="revoke-password">Contraseña actual</label><input id="revoke-password" type="password" name="current_password" autocomplete="current-password" required maxlength="4096">
                <label class="confirm"><input type="checkbox" name="confirm" value="1" required> Confirmo que quiero cerrar todas mis sesiones.</label>
                <button type="submit" class="danger">Cerrar todas las sesiones</button>
            </form>
        </section>
        <section class="panel sessions" aria-labelledby="privacy-title">
            <span class="eyebrow">04 / PRIVACIDAD</span><h2 id="privacy-title">Privacidad y datos</h2>
            <p>Consultá los documentos legales y ejercé tus derechos sobre tus datos personales.</p>
            <div class="personal-export" aria-labelledby="export-title">
                <div class="export-heading"><div><h3 id="export-title">Descargar mis datos</h3><p>Obtené una copia de tu perfil, tareas, agenda, preferencias y otros datos de tu cuenta.</p></div><span class="export-format">JSON</span></div>
                <form method="post" action="/mi-cuenta.php">
                    <input type="hidden" name="csrf_token" value="<?= accountEscape($csrf) ?>">
                    <input type="hidden" name="accion" value="export">
                    <label for="export-password">Contraseña actual</label><input id="export-password" type="password" name="current_password" autocomplete="current-password" required maxlength="4096">
                    <button type="submit" class="primary">Exportar mis datos</button>
                </form>
                <small>El archivo contiene información personal. Guardalo en un lugar seguro. Si necesitás una copia más grande u otros registros, utilizá el canal de privacidad.</small>
            </div>
            <div class="legal-links"><a href="/privacidad.php">Política de privacidad</a><a href="/terminos.php">Términos y condiciones</a></div>
            <p class="legal-contact">Solicitudes de acceso, rectificación o eliminación: <a href="mailto:progdevelopertiendaonline@gmail.com">progdevelopertiendaonline@gmail.com</a>. No envíes contraseñas ni códigos de seguridad.</p>
        </section>
        <?php if ($principal['rol'] === 'USER'): ?>
        <section class="panel sessions" aria-labelledby="recovery-title">
            <span class="eyebrow">05 / RECUPERACIÓN</span><h2 id="recovery-title">Clave de emergencia</h2>
            <p>Guardá una clave para recuperar tu contraseña si olvidás la actual. Generar una nueva invalida la anterior.</p>
            <?php if ($recoveryKey !== ''): ?>
            <div class="recovery-secret" role="status">
                <strong>Tu nueva clave de recuperación</strong>
                <code id="recovery-key"><?= accountEscape($recoveryKey) ?></code>
                <small>Guardala ahora en tu gestor de contraseñas o en un lugar seguro. No se volverá a mostrar. No compartas esta clave ni recargues este envío.</small>
            </div>
            <?php endif; ?>
            <form method="post" action="/mi-cuenta.php">
                <input type="hidden" name="csrf_token" value="<?= accountEscape($csrf) ?>">
                <input type="hidden" name="accion" value="recovery">
                <label for="recovery-password">Contraseña actual</label><input id="recovery-password" type="password" name="current_password" autocomplete="current-password" required maxlength="4096">
                <label class="confirm"><input type="checkbox" name="confirm" value="1" required> Entiendo que la clave anterior dejará de funcionar.</label>
                <button type="submit" class="primary">Generar o renovar clave</button>
            </form>
            <p class="recovery-note">La clave es de un solo uso. También se invalida al cambiar la contraseña, cerrar todas las sesiones o cambiar el estado de seguridad de tu cuenta. Generá una nueva después de esas operaciones.</p>
        </section>
        <?php endif; ?>
    </div>
</main>
</body>
</html>
