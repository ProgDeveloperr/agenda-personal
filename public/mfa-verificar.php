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


$host = strtolower(
    (string) ($_SERVER['HTTP_HOST'] ?? '')
);

$host = preg_replace('/:443$/', '', $host);

$proto = strtolower(
    trim(
        (string) (
            $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''
        )
    )
);

if (
    !in_array(
        $host,
        [
            $agendaPublicHost,
            ($agendaPublicHost . ':10000'),
        ],
        true
    )
    || $proto !== 'https'
) {
    http_response_code(403);
    exit;
}

header('Strict-Transport-Security: max-age=31536000');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');

header(
    "Content-Security-Policy: default-src 'none'; "
    . "style-src 'self'; "
    . "script-src 'self'; "
    . "img-src 'self'; "
    . "form-action 'self'; "
    . "base-uri 'none'; "
    . "frame-ancestors 'none'"
);

require_once '/var/www/app/security.php';
require_once '/var/www/app/mfa_auth.php';

if (
    !in_array(
        $_SERVER['REQUEST_METHOD'] ?? 'GET',
        ['GET', 'POST'],
        true
    )
) {
    http_response_code(405);
    header('Allow: GET, POST');
    exit;
}

iniciarSesion();

if (!agendaMfaPending()) {
    header('Location: /login.php', true, 303);
    exit;
}

$error = false;

if (
    ($_SERVER['REQUEST_METHOD'] ?? 'GET')
    === 'POST'
) {
    $code = $_POST['code'] ?? null;

    if (
        validarCsrf()
        && is_string($code)
        && strlen($code) <= 50
        && agendaMfaVerifyPending($code)
    ) {
        header('Location: /', true, 303);
        exit;
    }

    $error = true;

    if (!agendaMfaPending()) {
        header('Location: /login.php', true, 303);
        exit;
    }
}

$csrf = htmlspecialchars(
    csrfToken(),
    ENT_QUOTES,
    'UTF-8'
);
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#04060f">
<title>zYgY · Verificación</title>
<link rel="stylesheet" href="/assets/css/r46-login-designer.css?v=3">
<link rel="stylesheet" href="/assets/css/r50-mfa-premium.css?v=1">
<link rel="icon" href="/assets/icons/agil-hola-taskbar-32.png?v=3e4f3c6e8665eba2" sizes="32x32" type="image/png">
<link rel="shortcut icon" href="/assets/icons/agil-hola-taskbar.ico?v=3e4f3c6e8665eba2">
<link rel="apple-touch-icon" href="/assets/icons/agil-hola-taskbar-180.png?v=3e4f3c6e8665eba2">
</head>
<body>
<canvas id="sky" aria-hidden="true"></canvas>
<div class="nebula" aria-hidden="true"><span class="n1"></span><span class="n2"></span><span class="n3"></span></div>
<main class="layout">
<section class="panel">
  <div class="panel-inner">
    <a class="brand zygy-brand reveal" href="/" aria-label="zYgY — ir al inicio">
      <img class="zygy-wordmark" alt="zYgY WORKSPACE" width="1100" height="370" decoding="async" fetchpriority="high" src="/assets/img/zygy-logo-definitivo-r49.webp?v=1">
    </a>
    <div class="card">
      <div class="meta reveal">
        <span class="status"><span class="dot-live"></span>Doble verificación</span>
        <span>03 / Seguridad</span>
      </div>
      <div class="mfa-shield reveal" aria-hidden="true">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6l8-3z"/><rect x="8.5" y="11" width="7" height="5.5" rx="1.2"/><path d="M10 11V9.6a2 2 0 0 1 4 0V11"/></svg>
      </div>
      <h1 class="reveal">Verificación de<br><span class="grad">seguridad.</span></h1>
      <p class="lead reveal">Ingresá el código de seis dígitos de tu autenticador o un código de recuperación.</p>
      <?php if ($error): ?>
      <div class="login-error mfa-server-error" role="alert"><span aria-hidden="true">!</span><span>No se pudo validar el código. Revisalo e intentá nuevamente.</span></div>
      <?php endif; ?>
      <form id="verify" method="post" action="/mfa-verificar.php" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <div class="field mfa-fallback reveal" id="mfaFallback">
          <label for="code">Código de verificación o recuperación</label>
          <div class="control">
            <input id="code" name="code" type="text" inputmode="text" autocomplete="one-time-code" maxlength="39" required autofocus placeholder="Ingresá tu código">
          </div>
        </div>
        <div class="mfa-enhanced" id="mfaEnhanced" hidden>
          <div class="mfa-pane" id="paneTotp">
            <div class="mfa-label-row">
              <label id="otpLabel" for="digit0">Código de verificación</label>
              <span class="mfa-pill">App autenticadora</span>
            </div>
            <div class="mfa-digits" role="group" aria-labelledby="otpLabel">
              <input id="digit0" class="mfa-digit" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" aria-label="Dígito 1">
              <input class="mfa-digit" type="text" inputmode="numeric" maxlength="1" aria-label="Dígito 2">
              <input class="mfa-digit" type="text" inputmode="numeric" maxlength="1" aria-label="Dígito 3">
              <span class="mfa-separator" aria-hidden="true"></span>
              <input class="mfa-digit" type="text" inputmode="numeric" maxlength="1" aria-label="Dígito 4">
              <input class="mfa-digit" type="text" inputmode="numeric" maxlength="1" aria-label="Dígito 5">
              <input class="mfa-digit" type="text" inputmode="numeric" maxlength="1" aria-label="Dígito 6">
            </div>
          </div>
          <div class="mfa-pane" id="paneRecovery" hidden>
            <div class="mfa-label-row">
              <label for="recovery">Código de recuperación</label>
              <span class="mfa-pill">Un solo uso</span>
            </div>
            <div class="control mfa-recovery-control">
              <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="7.5" cy="15.5" r="4"/><path d="M10.5 12.5L20 3M16 7l3 3M14 9l2 2"/></svg>
              <input id="recovery" type="text" inputmode="text" autocapitalize="none" spellcheck="false" autocomplete="off" maxlength="39" placeholder="Código de 32 caracteres hexadecimales">
            </div>
            <p class="mfa-hint">Cada código de recuperación puede utilizarse una sola vez.</p>
          </div>
        </div>
        <p class="mfa-client-error" id="mfaClientError" role="alert" hidden>Revisá el formato del código e intentá nuevamente.</p>
        <button class="submit reveal" type="submit" id="submit">
          <span class="txt">Verificar acceso</span>
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
          <span class="spin" aria-hidden="true"></span>
        </button>
      </form>
      <button type="button" class="mfa-switch reveal" id="switchMode" hidden>¿Sin tu autenticador? <span>Usá un código de recuperación</span></button>
      <div class="mfa-timer reveal" id="mfaTimer" data-seconds-left="<?= max(0, 300 - (time() - (int) ($_SESSION['mfa_pending_since'] ?? time()))) ?>">
        <svg class="mfa-ring" viewBox="0 0 40 40" aria-hidden="true"><circle cx="20" cy="20" r="17" class="track"/><circle cx="20" cy="20" r="17" class="bar" id="ringBar"/></svg>
        <div><strong id="timeLeft">05:00</strong><span id="timerText">La verificación vence cinco minutos después de ingresar la contraseña.</span></div>
      </div>
      <div class="secure reveal">
        <a class="mfa-back" href="/login.php">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5M11 18l-6-6 6-6"/></svg>
          Volver al inicio de sesión
        </a>
      </div>
    </div>
    <div class="foot reveal"><span>© <span id="year">2026</span> zYgY</span><span>Tu día, en un solo lugar.</span></div>
  </div>
</section>
<section class="space" aria-hidden="true">
    <div class="hud reveal">
      <div class="hud-l"><span class="dot-live"></span><span id="today">Hoy</span></div>
      <div>Verificación 2FA · Canal cifrado</div>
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

        <div class="moon" data-rx="292" data-ry="100" data-speed="0.16" data-phase="200">
          <span class="orb"></span>
          <span class="tag"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3.5" y="3.5" width="17" height="17" rx="4"/><path d="M8 12l3 3 5-6"/></svg>Contraseña ✓</span>
        </div>
        <div class="moon" data-rx="322" data-ry="128" data-speed="0.11" data-phase="40">
          <span class="orb"></span>
          <span class="tag"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3.5" y="5" width="17" height="15.5" rx="3"/><path d="M3.5 10h17M8 3v4M16 3v4"/></svg>Autenticador</span>
        </div>
        <div class="moon" data-rx="352" data-ry="156" data-speed="0.075" data-phase="300">
          <span class="orb"></span>
          <span class="tag"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 3.5h8.5L19 8v12.5H6z"/><path d="M14.5 3.5V8H19M9.5 13h6M9.5 16.5h4"/></svg>Acceso</span>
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

    <div class="tagline reveal">
      <p class="eyebrow">Workspace</p>
      <h2>Tu día, en un solo lugar.</h2>
      <p class="sub">Tu identidad protegida, mientras todo sigue orbitando a tu alrededor.</p>
    </div>
  </section>

</main>
<script src="/assets/js/r50-mfa-premium.js?v=1" defer></script>
</body>
</html>
