<?php
declare(strict_types=1);
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
require_once '/var/www/app/public_host.php';
require_once '/var/www/app/security.php';
require_once '/var/www/app/password_recovery_service.php';

$error = '';
$done = false;
try {
    $host = preg_replace('/:443$/', '', strtolower((string)($_SERVER['HTTP_HOST'] ?? '')));
    $approved = agendaPublicHost();
    if (!in_array($host, [$approved, $approved . ':10000'], true)
        || strtolower(trim((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))) !== 'https') {
        http_response_code(403);
        exit('Acceso HTTPS requerido.');
    }
    header('Strict-Transport-Security: max-age=31536000');
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET','POST'], true)) {
        header('Allow: GET, POST');
        http_response_code(405);
        exit;
    }
    recoveryRequireEnvironment(db());
    iniciarSesion();
    if (agendaPrincipalAutenticado() !== null) {
        header('Location: /mi-cuenta.php', true, 303);
        exit;
    }
    if ($method === 'POST') {
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 8192) {
            http_response_code(413);
            exit;
        }
        if (!validarCsrf()) {
            http_response_code(403);
            exit('Solicitud no válida.');
        }
        $username = $_POST['username'] ?? null;
        $key = $_POST['recovery_key'] ?? null;
        $password = $_POST['new_password'] ?? null;
        $confirm = $_POST['confirm_password'] ?? null;
        if (!is_string($username) || !is_string($key) || !is_string($password) || !is_string($confirm)
            || array_key_exists('user_id', $_POST) || strlen($username)>64 || strlen($key)>100
            || strlen($password)>AGENDA_PASSWORD_MAX_BYTES || strlen($confirm)>AGENDA_PASSWORD_MAX_BYTES) {
            http_response_code(422);
            $error = 'No se pudo recuperar la cuenta. Revisá los datos.';
        } else {
            try {
                recoveryReset(db(), $username, $key, $password, $confirm);
                agendaCerrarSesionAutenticada();
                $done = true;
            } catch (AccountRateLimitException) {
                http_response_code(429);
                header('Retry-After: 900');
                $error = 'Demasiados intentos. Volvé a intentarlo más tarde.';
            } catch (DomainException) {
                http_response_code(422);
                $error = 'No se pudo recuperar la cuenta. Revisá los datos y la nueva contraseña.';
            }
        }
    }
    $csrf = $done ? '' : htmlspecialchars(csrfToken(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
} catch (Throwable $e) {
    error_log('zYgY password recovery: ' . get_class($e));
    http_response_code(503);
    exit('Servicio temporalmente no disponible.');
}
?>
<!doctype html>
<html lang="es" data-theme="dark">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="theme-color" content="#080b1c">
<title>Recuperar contraseña · zYgY</title>
<link rel="icon" href="/assets/icons/agil-hola-taskbar-32.png?v=3e4f3c6e8665eba2" sizes="32x32" type="image/png">
<link rel="stylesheet" href="/assets/css/r54-my-account.css?v=<?= hash_file('sha256', __DIR__.'/assets/css/r54-my-account.css') ?>">
<link rel="stylesheet" href="/assets/css/r54-recovery.css?v=<?= hash_file('sha256', __DIR__.'/assets/css/r54-recovery.css') ?>">
</head>
<body class="recovery-page">
<main class="recovery-layout">
    <section class="recovery-form-panel" aria-labelledby="recovery-heading">
        <a href="/login.php" class="recovery-brand"><img src="/assets/img/zygy-logo-definitivo-r49.webp?v=1" alt="zYgY Workspace" width="1100" height="370"></a>
        <span class="eyebrow">SEGURIDAD / RECUPERACIÓN</span>
        <?php if ($done): ?>
        <h1 id="recovery-heading">Acceso <span>recuperado.</span></h1>
        <p role="status">Tu contraseña se actualizó. Las sesiones anteriores y la clave utilizada quedaron invalidadas. Ingresá con tu nueva contraseña.</p>
        <a class="recovery-submit" href="/login.php">Volver a ingresar</a>
        <?php else: ?>
        <h1 id="recovery-heading">Recuperá tu <span>espacio.</span></h1>
        <p>Usá la clave de emergencia que guardaste desde Mi cuenta.</p>
        <?php if ($error !== ''): ?><p class="notice error" role="alert"><?= htmlspecialchars($error,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8') ?></p><?php endif; ?>
        <form method="post" action="/recuperar-contrasena.php">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <label for="recovery-user">Usuario</label><input id="recovery-user" name="username" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="64" required placeholder="Tu usuario">
            <label for="recovery-code">Clave de emergencia</label><input id="recovery-code" type="password" name="recovery_key" autocomplete="off" maxlength="100" required placeholder="Clave de recuperación">
            <label for="recovery-new">Nueva contraseña</label><input id="recovery-new" type="password" name="new_password" autocomplete="new-password" minlength="15" required placeholder="Mínimo 15 caracteres">
            <small>Entre 15 y 128 caracteres válidos.</small>
            <label for="recovery-confirm">Confirmar contraseña</label><input id="recovery-confirm" type="password" name="confirm_password" autocomplete="new-password" minlength="15" required placeholder="Repetí tu contraseña">
            <button type="submit" class="recovery-submit">Restablecer contraseña</button>
        </form>
        <p class="recovery-help">La clave es de un solo uso. Si no la generaste o la perdiste, este mecanismo no podrá recuperar tu cuenta.</p>
        <a class="back" href="/login.php">Volver a iniciar sesión</a>
        <?php endif; ?>
    </section>
    <aside class="recovery-space" aria-hidden="true"><span class="eyebrow">ZYGY / WORKSPACE</span><img src="/assets/img/r48-saturno-realista.webp?v=1" alt="" width="1410" height="798"><p>Tu espacio sigue acá.</p></aside>
</main>
</body>
</html>
