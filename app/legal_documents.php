<?php
declare(strict_types=1);

const ZYGY_LEGAL_VERSION = '1.0';

function legalDocuments(): array
{
    $docs = [];
    foreach (['terminos', 'privacidad'] as $name) {
        $text = file_get_contents(__DIR__ . '/legal/' . $name . '.txt');
        if (!is_string($text) || $text === '') {
            throw new RuntimeException('Legal document unavailable.');
        }
        $docs[$name] = [
            'version' => ZYGY_LEGAL_VERSION,
            'sha256' => hash('sha256', $text),
            'text' => $text,
        ];
    }
    return $docs;
}

function legalRevision(array $docs): string
{
    return hash('sha256', implode('|', [
        $docs['terminos']['version'], $docs['terminos']['sha256'],
        $docs['privacidad']['version'], $docs['privacidad']['sha256'],
    ]));
}

function legalAcceptanceValid(array $docs, mixed $terms, mixed $privacy, mixed $revision): bool
{
    return $terms === '1' && $privacy === '1'
        && is_string($revision) && strlen($revision) === 64
        && hash_equals(legalRevision($docs), $revision);
}

function legalRequireStorage(PDO $pdo): void
{
    // Fail closed if the additive migration is missing.
    $pdo->query('SELECT user_id,terminos_version,terminos_sha256,privacidad_version,privacidad_sha256,adulto_declarado,aceptado_at_utc FROM usuario_aceptaciones_legales LIMIT 0')->closeCursor();
}

function legalRecord(PDO $pdo, int $userId, array $docs): void
{
    if (!$pdo->inTransaction() || $userId <= 0) {
        throw new LogicException('Invalid acceptance transaction.');
    }
    $q = $pdo->prepare(
        'INSERT INTO usuario_aceptaciones_legales '
        . '(user_id,terminos_version,terminos_sha256,privacidad_version,privacidad_sha256, '
        . 'adulto_declarado,aceptado_at_utc) VALUES (?,?,?,?,?,1,UTC_TIMESTAMP(6))'
    );
    $q->execute([
        $userId, $docs['terminos']['version'], $docs['terminos']['sha256'],
        $docs['privacidad']['version'], $docs['privacidad']['sha256'],
    ]);
    if ($q->rowCount() !== 1) {
        throw new RuntimeException('Acceptance not persisted.');
    }
}

function legalRender(string $name, string $publicRoot): void
{
    header('Cache-Control: no-store, private');
    header('X-Robots-Tag: noindex, nofollow');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
    try {
        require_once __DIR__ . '/public_host.php';
        $host = preg_replace('/:443$/', '', strtolower((string)($_SERVER['HTTP_HOST'] ?? '')));
        $approvedHost = agendaPublicHost();
        if (!in_array($host, [$approvedHost, $approvedHost . ':10000'], true)
            || strtolower(trim((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))) !== 'https') {
            http_response_code(404);
            return;
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            header('Allow: GET');
            http_response_code(405);
            return;
        }
        header('Strict-Transport-Security: max-age=31536000');
        $docs = legalDocuments();
        $doc = $docs[$name];
        $title = $name === 'terminos' ? 'Términos y condiciones' : 'Política de privacidad';
        $escape = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    } catch (Throwable $e) {
        http_response_code(503);
        return;
    }
    ?>
<!doctype html>
<html lang="es" data-theme="dark">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $escape($title) ?> · zYgY</title>
<link rel="stylesheet" href="/assets/css/r54-my-account.css?v=<?= hash_file('sha256', $publicRoot . '/assets/css/r54-my-account.css') ?>">
</head>
<body>
<header class="account-header"><div class="header-inner">
<a href="/registro.php"><img src="/assets/img/zygy-logo-definitivo-r49.webp?v=1" alt="zYgY Workspace" width="1100" height="370"></a>
<a class="back" href="/registro.php">Volver a Registro</a>
</div></header>
<main class="account-main">
<div class="intro"><span class="eyebrow">WORKSPACE / LEGAL</span><h1><?= $escape($title) ?><span>.</span></h1><p>Versión <?= $escape($doc['version']) ?></p></div>
<article class="panel legal-document">
<?php foreach (explode("\n\n", trim($doc['text'])) as $section): ?>
<?php $parts = explode("\n", $section, 2); ?>
<h2><?= $escape($parts[0]) ?></h2>
<?php if (isset($parts[1])): ?><p><?= $escape($parts[1]) ?></p><?php endif; ?>
<?php endforeach; ?>
</article>
</main>
</body>
</html>
<?php
}
