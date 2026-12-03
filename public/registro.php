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


// Registro disponible solamente por la ruta HTTPS privada.
$host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
$host = preg_replace('/:443$/', '', $host);
$proto = strtolower(trim(
    (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')
));

if (!in_array($host, [$agendaPublicHost, ($agendaPublicHost . ':10000')], true) || $proto !== 'https') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        http_response_code(403);
        header('Cache-Control: no-store');
        exit;
    }

    header(
        'Location: https://' . $agendaPublicHost . '/registro.php',
        true, 308
    );
    exit;
}

// Rama de integración: los documentos aún no están vigentes.
if ($agendaPublicHost !== 'r39.test.invalid') {
    header('Cache-Control: no-store');
    http_response_code(503);
    exit('Registro de laboratorio.');
}

header('Strict-Transport-Security: max-age=31536000');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self' https://fonts.googleapis.com; style-src-attr 'unsafe-inline'; img-src 'self' data:; font-src https://fonts.gstatic.com; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

require_once '/var/www/app/security.php';
require_once '/var/www/app/database.php';
require_once '/var/www/app/registro_service.php';
require_once '/var/www/app/registro_rate_limit.php';

iniciarSesion();

if (agendaPrincipalAutenticado() !== null) {
    header('Location: /', true, 303);
    exit;
}

// Bloqueo preventivo si la migracion v11 no esta aplicada.
try {
    legalRequireLab(db());
    $legalDocs = legalDocuments();
    $legalRevision = legalRevision($legalDocs);
    $version = db()->query(
        "SELECT valor FROM configuracion WHERE clave='schema_version' LIMIT 1"
    )->fetchColumn();

    if ((string) $version !== '11') {
        http_response_code(503);
        exit('Registro temporalmente no disponible.');
    }
} catch (Throwable $e) {
    error_log('R9 schema gate: ' . get_class($e));
    http_response_code(503);
    exit('Registro temporalmente no disponible.');
}

$error = '';
$completado = ($_SESSION['r9_registro_completado'] ?? false) === true;
unset($_SESSION['r9_registro_completado']);

$nombre = '';
$usuario = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    // Limite adicional de tamano del formulario.
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 4096) {
        http_response_code(413);
        exit;
    }

    if (!validarCsrf()) {
        http_response_code(403);
        exit;
    }

    $n = $_POST['nombre'] ?? null;
    $u = $_POST['username'] ?? null;
    $p = $_POST['password'] ?? null;
    $c = $_POST['password_confirm'] ?? null;
    $i = $_POST['invitacion'] ?? null;

    // El contador persiste antes de validar datos o generar el hash.
    try {
        $permitido = r9RegistroConsumirIntento(
            db(),
            session_id(),
            is_string($u) ? $u : '#invalid-user',
            is_string($i) ? $i : '#invalid-invitation'
        );
    } catch (Throwable $e) {
        error_log('R9 rate limit unavailable: ' . get_class($e));
        http_response_code(503);
        exit('Registro temporalmente no disponible.');
    }

    if (!$permitido) {
        header('Retry-After: 900');
        http_response_code(429);
        $error = 'Demasiados intentos. Intentá más tarde.';

    } elseif (
        !is_string($n) || !is_string($u)
        || !is_string($p) || !is_string($c)
        || !is_string($i)
        || strlen($n) > 240
        || strlen($u) > 100
        || strlen($p) > AGENDA_PASSWORD_MAX_BYTES
        || strlen($c) > AGENDA_PASSWORD_MAX_BYTES
        || strlen($i) > 128
    ) {
        $error = 'Revisá los datos del formulario.';
        http_response_code(422);
    } elseif (!legalAcceptanceValid($legalDocs, $_POST['legal_terms'] ?? null,
        $_POST['legal_privacy'] ?? null, $_POST['legal_revision'] ?? null)) {
        $nombre = $n;
        $usuario = $u;
        http_response_code(422);
        $error = 'Confirmá la edad, los términos y la lectura de privacidad vigentes en esta prueba.';
    } else {
        $nombre = $n;
        $usuario = $u;

        try {
            registroCrearCuentaInvitada(
                db(), $n, $u, $p, $c, $i,
                $_POST['legal_terms'], $_POST['legal_privacy'], $_POST['legal_revision']
            );

            $_SESSION['r9_registro_completado'] = true;

            header('Location: /registro.php', true, 303);
            exit;

        } catch (DomainException $e) {
            $error = 'No se pudo completar el registro. Revisá tus datos y la invitación.';
            http_response_code(422);

        } catch (PDOException $e) {
            error_log('R9 database SQLSTATE: ' . (string) $e->getCode());
            $error = 'No se pudo completar el registro. Revisá los datos o intentá más tarde.';
            http_response_code(422);

        } catch (Throwable $e) {
            error_log('R9 registration failure: ' . get_class($e));
            $error = 'No se pudo completar el registro. Intentá más tarde.';
            http_response_code(503);
        }
    }
}

$csrf = htmlspecialchars(
    csrfToken(),
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);

$nombreSeguro = htmlspecialchars(
    $nombre,
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);

$usuarioSeguro = htmlspecialchars(
    $usuario,
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#04060f">
<title>zYgY · Crear cuenta</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Space+Grotesk:wght@500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/assets/css/r47-registro-designer.css?v=<?= hash_file('sha256', __DIR__ . '/assets/css/r47-registro-designer.css') ?>">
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
          <span class="status"><span class="dot-live"></span><?= $completado ? "Cuenta creada" : "Registro por invitación" ?></span>
          <span>02 / Registro</span>
        </div>

        <?php if ($completado): ?>
        <h1 class="reveal" style="--i:2">Tu espacio<br><span class="grad">comienza acá.</span></h1>
        <p class="lead reveal" style="--i:3">La cuenta se creó correctamente. Ya podés ingresar con tu usuario y contraseña.</p>
        <a class="submit reveal success-action" style="--i:4" href="/login.php">
          <span class="txt">Ir al inicio de sesión</span>
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
        </a>
        <?php else: ?>
        <h1 class="reveal" style="--i:2">Un espacio<br><span class="grad">para vos.</span></h1>
        <p class="lead reveal" style="--i:3">Organizá tus materias, tareas y objetivos en un entorno privado.</p>

        <?php if ($error !== ''): ?>
        <p class="form-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
        <?php endif; ?>
        <form id="signup" method="post" action="/registro.php" novalidate>
          <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
          <div class="field reveal" style="--i:4">
            <label for="name">Nombre</label>
            <div class="control">
              <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 3.6-7 8-7s8 3 8 7"/></svg>
              <input id="name" name="nombre" type="text" autocomplete="name" placeholder="Tu nombre" maxlength="120" value="<?= $nombreSeguro ?>" required>
            </div>
          </div>

          <div class="field reveal" style="--i:5">
            <label for="user">Usuario</label>
            <div class="control">
              <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M16 8v5a3 3 0 0 0 6 0v-1a10 10 0 1 0-4 8"/></svg>
              <input id="user" name="username" type="text" autocomplete="username" autocapitalize="none" spellcheck="false" placeholder="Elegí un usuario" minlength="3" maxlength="32" pattern="[a-z][a-z0-9._-]{2,31}" value="<?= $usuarioSeguro ?>" required>
            </div>
            <p class="msg" id="userMsg" aria-live="polite"></p>
          </div>

          <div class="row reveal" style="--i:6">
            <div class="field">
              <label for="pass">Contraseña</label>
              <div class="control">
                <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="10.5" width="16" height="10.5" rx="2.5"/><path d="M8 10.5V7.5a4 4 0 0 1 8 0v3"/></svg>
                <input id="pass" class="pw" name="password" type="password" autocomplete="new-password" placeholder="Mínimo 15 caracteres" minlength="15" required aria-describedby="meterLabel">
                <button type="button" class="eye" aria-label="Mostrar contraseña" aria-pressed="false">
                <svg class="on" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                <svg class="off" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3l18 18"/><path d="M10.6 5.1A10.8 10.8 0 0 1 12 5c6.4 0 10 7 10 7a17 17 0 0 1-3.2 4.2"/><path d="M6.6 6.6C3.9 8.4 2 12 2 12s3.6 7 10 7a10 10 0 0 0 5.4-1.6"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>
              </button>
              </div>
            </div>
            <div class="field">
              <label for="pass2">Confirmar contraseña</label>
              <div class="control">
                <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6l8-3z"/><path d="M8.5 12l2.5 2.5 4.5-5"/></svg>
                <input id="pass2" class="pw" name="password_confirm" type="password" autocomplete="new-password" placeholder="Repetí tu contraseña" minlength="15" required>
                <button type="button" class="eye" aria-label="Mostrar contraseña" aria-pressed="false">
                <svg class="on" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                <svg class="off" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3l18 18"/><path d="M10.6 5.1A10.8 10.8 0 0 1 12 5c6.4 0 10 7 10 7a17 17 0 0 1-3.2 4.2"/><path d="M6.6 6.6C3.9 8.4 2 12 2 12s3.6 7 10 7a10 10 0 0 0 5.4-1.6"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>
              </button>
              </div>
            </div>
          </div>
          <div class="meter-wrap reveal" style="--i:6">
            <div class="meter" id="meter" data-level="0" aria-hidden="true"><i></i><i></i><i></i><i></i></div>
            <div class="meter-info">
              <span id="meterLabel">Usá 15 caracteres o más</span>
              <span class="match" id="match" aria-live="polite"></span>
            </div>
            <p class="caps" id="caps" hidden>
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 4l8 9h-5v6H9v-6H4z"/></svg>
              Bloq Mayús está activado
            </p>
          </div>

          <div class="field reveal" style="--i:7">
            <div class="label-row">
              <label for="code">Código de invitación</label>
              <span class="count" id="count">0 / 64</span>
            </div>
            <div class="control">
              <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="7.5" cy="15.5" r="4"/><path d="M10.5 12.5L20 3M16 7l3 3M14 9l2 2"/></svg>
              <input id="code" class="code" name="invitacion" type="text" autocomplete="off" autocapitalize="none" spellcheck="false" placeholder="Código de 64 caracteres" minlength="64" maxlength="64" pattern="[A-Fa-f0-9]{64}" required aria-describedby="codeHint">
              <button type="button" class="paste" id="paste">Pegar</button>
            </div>
            <p class="hint" id="codeHint">Solicitá el código al administrador. Se utiliza una sola vez.</p>
          </div>

          <div class="legal-acceptance" aria-label="Condiciones de registro de laboratorio">
            <p class="legal-draft">Vista de laboratorio · Documentos no vigentes</p>
            <input type="hidden" name="legal_revision" value="<?= $legalRevision ?>">
            <div class="legal-check">
              <input type="checkbox" id="legalTerms" name="legal_terms" value="1" required>
              <label for="legalTerms">Declaro tener 18 años o más y acepto los <a href="/terminos.php" target="_blank" rel="noopener noreferrer">Términos y condiciones</a>.</label>
            </div>
            <div class="legal-check">
              <input type="checkbox" id="legalPrivacy" name="legal_privacy" value="1" required>
              <label for="legalPrivacy">He leído la <a href="/privacidad.php" target="_blank" rel="noopener noreferrer">Política de privacidad</a>.</label>
            </div>
          </div>

          <p class="form-error" id="formError" role="alert" hidden></p>

          <button class="submit reveal" style="--i:8" type="submit" id="submit">
            <span class="txt">Crear mi cuenta</span>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
            <span class="spin" aria-hidden="true"></span>
          </button>
        </form>

        <p class="invite reveal" style="--i:9">¿Ya tenés una cuenta? <a href="/login.php">Ingresá acá</a></p>
        <?php endif; ?>

        <div class="secure reveal" style="--i:10">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6l8-3z"/><path d="M8.5 12l2.5 2.5 4.5-5"/></svg>
          Cuenta privada · Acceso protegido
        </div>
      </div>

      <div class="foot reveal" style="--i:11">
        <span>© <span id="year">2026</span> zYgY</span>
        <span>Tu día, en un solo lugar.</span>
      </div>
    </div>
  </section>

  <!-- ===================== ESCENA ESPACIAL ===================== -->
  <section class="space" aria-hidden="true">
    <div class="hud reveal" style="--i:3">
      <div class="hud-l"><span class="dot-live"></span><span id="today">Hoy</span></div>
      <div>Nuevo acceso · Invitación requerida</div>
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
          <span class="tag"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 5.5A2.5 2.5 0 0 1 6.5 3H20v15H6.5A2.5 2.5 0 0 0 4 20.5z"/><path d="M4 20.5A2.5 2.5 0 0 1 6.5 18H20v3H6.5"/></svg>Materias</span>
        </div>
        <div class="moon" data-rx="352" data-ry="156" data-speed="0.075" data-phase="300" style="--c:#f0a3e0;--d:13px">
          <span class="orb"></span>
          <span class="tag"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="8.5"/><circle cx="12" cy="12" r="4.5"/><circle cx="12" cy="12" r="1"/></svg>Objetivos</span>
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
      <p class="eyebrow">Registro por invitación</p>
      <h2>Tu órbita empieza acá.</h2>
      <p class="sub">Materias, tareas y objetivos girando a tu alrededor, en un entorno privado y solo para vos.</p>
    </div>
  </section>
</main>

<script src="/assets/js/r47-registro-designer.js?v=<?= hash_file('sha256', __DIR__ . '/assets/js/r47-registro-designer.js') ?>" defer></script>
</body>
</html>