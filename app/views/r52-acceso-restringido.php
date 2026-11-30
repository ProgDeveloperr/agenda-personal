<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#04060f">
<meta name="robots" content="noindex">
<link rel="icon" href="/assets/icons/agil-hola-taskbar-192.png" type="image/png">
<title>zYgY · Acceso restringido</title>
<link rel="stylesheet" href="/assets/css/r52-h-restricted.css?v=1">
</head>
<body>

<canvas id="sky" aria-hidden="true"></canvas>
<div class="nebula" aria-hidden="true"><span class="n1"></span><span class="n2"></span><span class="n3"></span></div>

<div class="page">
  <header class="top reveal" data-step="0">
    <a class="brand" href="/" id="brandLink" aria-label="zYgY — ir al inicio">
      <img class="brand-logo" alt="zYgY Workspace" width="1100" height="370" src="/assets/img/zygy-logo-definitivo-r49.webp">
    </a>
    <span class="status"><i></i><span>Zona protegida</span></span>
  </header>

  <main>
    <div class="stage">
      <div class="planet reveal" data-step="1" aria-hidden="true"><img alt="" src="/assets/img/r48-saturno-realista.webp"></div>

      <section class="card" aria-labelledby="title">
        <div class="lock reveal" data-step="2" aria-hidden="true">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="4.5" y="10.5" width="15" height="10.5" rx="3"/><path d="M8 10.5V7.8a4 4 0 0 1 8 0v2.7"/><path d="M12 14.6v2.4"/></svg>
          <span class="badge">!</span>
        </div>

        <span class="code reveal" data-step="3">ERROR 403 · ACCESO RESTRINGIDO</span>
        <h1 id="title" class="reveal" data-step="4">Esta zona es solo<br>para <span class="grad">administradores.</span></h1>
        <p class="lead reveal" data-step="5">Tu cuenta no tiene permisos para entrar a <b id="secName">Sistema</b>, donde se gestionan el estado, los backups y la configuración. Si lo necesitás, pedile acceso a un administrador.</p>

        <ul class="facts reveal" data-step="6">
          <li><span>Sección</span><b class="sec" id="factSection">Sistema</b></li>
          <li><span>Tu rol</span><b class="role" id="factRole">Usuario</b></li>
          <li><span>Requiere</span><b class="need" id="factRequired">Administrador</b></li>
        </ul>

        <div class="actions reveal" data-step="7">
          <a href="/" class="btn ghost" id="backBtn">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5M11 18l-6-6 6-6"/></svg>
            Volver atrás
          </a>
          <a class="btn primary" href="/" id="homeBtn">
            Ir al inicio
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
          </a>
        </div>

        <p class="help reveal" data-step="8">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6l8-3z"/><path d="M8.5 12l2.5 2.5 4.5-5"/></svg>
          <span id="helpText">Tus datos están a salvo: este bloqueo protege la configuración del sistema.</span>
        </p>
      </section>
    </div>
  </main>

  <footer class="foot reveal" data-step="9">
    <span>© <span id="year"><?= date('Y') ?></span> zYgY · Tu día, en un solo lugar.</span>
    <span class="ref" id="ref">REF 403</span>
  </footer>
</div>

<script src="/assets/js/r52-h-restricted.js?v=1" defer></script>
</body>
</html>
