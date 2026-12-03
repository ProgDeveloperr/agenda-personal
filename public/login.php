<?php
declare(strict_types=1);
require_once '/var/www/app/public_host.php';
try {
    $agendaPublicHost = agendaPublicHost();
} catch (Throwable $e) {
    http_response_code(503);
    header('Cache-Control: no-store');
    exit('Configuracion de host no disponible.');
}


// Las credenciales se ingresan por Tailscale HTTPS.
$hostActual = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
$hostActual = preg_replace('/:443$/', '', $hostActual);
$proxyProtocol = strtolower(trim((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
if (!in_array($hostActual, [$agendaPublicHost, ($agendaPublicHost . ':10000')], true) || $proxyProtocol !== 'https') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        http_response_code(403);
        header('Cache-Control: no-store');
        exit;
    }
    header('Location: https://' . $agendaPublicHost . '/login.php', true, 308);
    header('Cache-Control: no-store');
    exit;
}
header('Strict-Transport-Security: max-age=31536000');

require_once '/var/www/app/security.php';
iniciarSesion();
header('Cache-Control: no-store');

if (agendaPrincipalAutenticado() !== null) {
    header('Location: /', true, 303);
    exit;
}

$error = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = $_POST['username'] ?? '';
    $pass = $_POST['password'] ?? '';

    if (validarCsrf() && is_string($name) && is_string($pass)
        && agendaIntentarLogin($name, $pass)) {
        // Bienvenida tras autenticar correctamente.
        if (
            isset($_SESSION['mfa_pending_user_id'])
        ) {
            header(
                'Location: /mfa-verificar.php',
                true,
                303
            );
            exit;
        }

        $_SESSION['r8_welcome_pending'] = true;
        header('Location: /', true, 303);
        exit;
    }

    $error = true;
}

$token = htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#04060f">
<title>zYgY · Ingresar</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Space+Grotesk:wght@500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/assets/css/r46-login-designer.css?v=3">
<link rel="icon" href="/assets/icons/agil-hola-taskbar-32.png?v=3e4f3c6e8665eba2" sizes="32x32" type="image/png">
<link rel="shortcut icon" href="/assets/icons/agil-hola-taskbar.ico?v=3e4f3c6e8665eba2">
<link rel="apple-touch-icon" href="/assets/icons/agil-hola-taskbar-180.png?v=3e4f3c6e8665eba2">
<link rel="manifest" href="/manifest.webmanifest?v=cba488cbbc0c086a">
</head>
<body>

<canvas id="sky" aria-hidden="true"></canvas>
<div class="nebula" aria-hidden="true"><span class="n1"></span><span class="n2"></span><span class="n3"></span></div>

<main class="layout">

  <!-- ===================== PANEL DE INGRESO ===================== -->
  <section class="panel">
    <div class="panel-inner">

      <a class="brand zygy-brand reveal" style="--i:0" href="/" aria-label="zYgY — ir al inicio">
        <img class="zygy-wordmark" alt="zYgY WORKSPACE" width="1100" height="370" decoding="async" fetchpriority="high" src="/assets/img/zygy-logo-definitivo-r49.webp?v=1">
      </a>

      <div class="card">
        <div class="meta reveal" style="--i:1">
          <span class="status"><span class="dot-live"></span>Acceso privado</span>
          <span>01 / Agenda</span>
        </div>

        <h1 class="reveal" style="--i:2">Tu espacio,<br><span class="grad">en orden.</span></h1>
        <p class="lead reveal" style="--i:3">Ingresá para continuar donde lo dejaste.</p>
        <?php if ($error): ?>
        <div class="login-error" role="alert"><span aria-hidden="true">!</span><span>No se pudo iniciar sesión. Verificá tus datos e intentá nuevamente.</span></div>
        <?php endif; ?>

        <!-- Cambiá action/method por los de tu backend -->
        <form id="login" method="post" action="/login.php" autocomplete="on">
          <input type="hidden" name="csrf_token" value="<?= $token ?>">
          <div class="field reveal" style="--i:4">
            <label for="user">Usuario</label>
            <div class="control">
              <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 3.6-7 8-7s8 3 8 7"/></svg>
              <input id="user" name="username" type="text" maxlength="100" autocomplete="username" autocapitalize="none" spellcheck="false" placeholder="Tu usuario" required>
            </div>
          </div>

          <div class="field reveal" style="--i:5">
            <label for="pass">Contraseña</label>
            <div class="control">
              <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="10.5" width="16" height="10.5" rx="2.5"/><path d="M8 10.5V7.5a4 4 0 0 1 8 0v3"/></svg>
              <input id="pass" class="pw" name="password" type="password" autocomplete="current-password" placeholder="••••••••" required>
              <button type="button" class="eye" id="eye" aria-label="Mostrar contraseña" aria-pressed="false">
                <svg class="on" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                <svg class="off" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3l18 18"/><path d="M10.6 5.1A10.8 10.8 0 0 1 12 5c6.4 0 10 7 10 7a17 17 0 0 1-3.2 4.2"/><path d="M6.6 6.6C3.9 8.4 2 12 2 12s3.6 7 10 7a10 10 0 0 0 5.4-1.6"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>
              </button>
            </div>
            <p class="caps" id="caps" hidden>
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 4l8 9h-5v6H9v-6H4z"/></svg>
              Bloq Mayús está activado
            </p>
          </div>

          <button class="submit reveal" style="--i:6" type="submit" id="submit">
            <span class="txt">Ingresar a mi espacio</span>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
            <span class="spin" aria-hidden="true"></span>
          </button>
        </form>

        <p class="invite"><a href="/recuperar-contrasena.php">¿Olvidaste tu contraseña?</a></p>
        <p class="invite reveal" style="--i:7">¿Tenés un código de invitación? <a href="/registro.php">Crear cuenta</a></p>

        <p class="invite"><a href="/terminos.php" target="_blank" rel="noopener noreferrer">Términos y condiciones</a> · <a href="/privacidad.php" target="_blank" rel="noopener noreferrer">Privacidad</a></p>
        <div class="secure reveal" style="--i:8">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6l8-3z"/><path d="M8.5 12l2.5 2.5 4.5-5"/></svg>
          Sesión protegida · Acceso personal
        </div>
      </div>

      <div class="foot reveal" style="--i:9">
        <span>© <span id="year">2026</span> zYgY</span>
        <span>Tu día, en un solo lugar.</span>
      </div>
    </div>
  </section>

  <!-- ===================== ESCENA ESPACIAL ===================== -->
  <section class="space" aria-hidden="true">
    <div class="hud reveal" style="--i:3">
      <div class="hud-l"><span class="dot-live"></span><span id="today">Hoy</span></div>
      <div>Sistema en línea · Órbita estable</div>
    </div>

    <div class="scene-wrap" id="wrap">
      <div class="scene scene-in" id="scene">
        <div class="glow"></div>
        <canvas class="mini" id="pTeal"></canvas>
        <canvas class="mini pink" id="pPink"></canvas>

        <!-- Mitad trasera de anillo y órbitas -->
        <svg class="orbits back" viewBox="0 0 760 760">
          <defs>
            <linearGradient id="ringA" x1="0" x2="1"><stop offset="0" stop-color="#5eead4" stop-opacity=".08"/><stop offset=".5" stop-color="#b8adff" stop-opacity=".8"/><stop offset="1" stop-color="#5eead4" stop-opacity=".08"/></linearGradient>
            <clipPath id="clipTop"><rect x="-200" y="-200" width="1160" height="580"/></clipPath>
          </defs>
          <g transform="rotate(-14 380 380)">
            <g clip-path="url(#clipTop)" fill="none">
              <ellipse cx="380" cy="380" rx="352" ry="156" stroke="rgba(170,160,255,.14)" stroke-width="1" stroke-dasharray="2 7"/>
              <ellipse cx="380" cy="380" rx="322" ry="128" stroke="rgba(170,160,255,.16)" stroke-width="1"/>
              <ellipse cx="380" cy="380" rx="292" ry="100" stroke="rgba(94,234,212,.14)" stroke-width="1"/>
            </g>
          </g>
        </svg>

        <div class="moon" data-rx="292" data-ry="100" data-speed="0.16" data-phase="200" style="--c:#5eead4;--d:16px">
          <span class="orb"></span>
          <span class="tag"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3.5" y="3.5" width="17" height="17" rx="4"/><path d="M8 12l3 3 5-6"/></svg>Tareas</span>
        </div>
        <div class="moon" data-rx="322" data-ry="128" data-speed="0.11" data-phase="40" style="--c:#a99bff;--d:20px">
          <span class="orb"></span>
          <span class="tag"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3.5" y="5" width="17" height="15.5" rx="3"/><path d="M3.5 10h17M8 3v4M16 3v4"/></svg>Eventos</span>
        </div>
        <div class="moon" data-rx="352" data-ry="156" data-speed="0.075" data-phase="300" style="--c:#f0a3e0;--d:13px">
          <span class="orb"></span>
          <span class="tag"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 3.5h8.5L19 8v12.5H6z"/><path d="M14.5 3.5V8H19M9.5 13h6M9.5 16.5h4"/></svg>Notas</span>
        </div>

        <img class="planet-img" alt="" decoding="async" width="1410" height="798" src="/assets/img/r48-saturno-realista.webp?v=1">

        <!-- Mitad delantera de anillo y órbitas -->
        <svg class="orbits front" viewBox="0 0 760 760">
          <defs>
            <linearGradient id="ringB" x1="0" x2="1"><stop offset="0" stop-color="#5eead4" stop-opacity=".1"/><stop offset=".5" stop-color="#c9c0ff" stop-opacity=".95"/><stop offset="1" stop-color="#5eead4" stop-opacity=".1"/></linearGradient>
            <clipPath id="clipBottom"><rect x="-200" y="380" width="1160" height="580"/></clipPath>
          </defs>
          <g transform="rotate(-14 380 380)">
            <g clip-path="url(#clipBottom)" fill="none">
              <ellipse cx="380" cy="380" rx="352" ry="156" stroke="rgba(170,160,255,.18)" stroke-width="1" stroke-dasharray="2 7"/>
              <ellipse cx="380" cy="380" rx="322" ry="128" stroke="rgba(170,160,255,.22)" stroke-width="1"/>
              <ellipse cx="380" cy="380" rx="292" ry="100" stroke="rgba(94,234,212,.2)" stroke-width="1"/>
            </g>
          </g>
        </svg>
      </div>
    </div>

    <div class="tagline reveal" style="--i:5">
      <p class="eyebrow">Workspace</p>
      <h2>Tu día, en un solo lugar.</h2>
      <p class="sub">Tareas, eventos y notas orbitando a tu alrededor: siempre a mano, siempre en orden.</p>
    </div>
  </section>
</main>

<script src="/assets/js/r46-login-designer.js?v=2" defer></script>
</body>
</html>