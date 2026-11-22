<?php
declare(strict_types=1);

/**
 * R39-H2B: anonymous HTTP characterization.
 *
 * This client must run inside the isolated PHP
 * container against its own loopback server.
 */

const R39_HTTP_TARGET = '127.0.0.1';
const R39_HTTP_PORT = 18881;

$GLOBALS['r39_http_assertions'] = 0;

function checkHttpR39(
    bool $ok,
    string $label,
    string $detail = ''
): void {
    if (!$ok) {
        fwrite(
            STDERR,
            "FAIL: {$label}"
            . ($detail !== '' ? " ({$detail})" : '')
            . "\n"
        );
        exit(1);
    }

    $GLOBALS['r39_http_assertions']++;
    echo "PASS: {$label}\n";
}

function anonymousRequestR39(
    string $path,
    string $method = 'GET'
): array {
    if (
        !str_starts_with($path, '/')
        || !in_array($method, ['GET', 'POST'], true)
    ) {
        throw new LogicException(
            'Invalid internal test request.'
        );
    }

    $options = [
        'method' => $method,
        'header' =>
            "Accept: application/json\r\n"
            . "Connection: close\r\n",
        'ignore_errors' => true,
        'follow_location' => 0,
        'max_redirects' => 0,
        'timeout' => 5,
        'protocol_version' => 1.1,
    ];

    if ($method === 'POST') {
        $options['header'] .=
            "Content-Type: application/x-www-form-urlencoded\r\n";
        $options['content'] = '';
    }

    $context = stream_context_create([
        'http' => $options,
    ]);

    $url = 'http://'
        . R39_HTTP_TARGET
        . ':'
        . R39_HTTP_PORT
        . $path;

    $body = @file_get_contents(
        $url,
        false,
        $context
    );

    $rawHeaders = $http_response_header ?? [];

    if (
        $body === false
        || !isset($rawHeaders[0])
        || !preg_match(
            '~^HTTP/\d(?:\.\d)?\s+(\d{3})~',
            $rawHeaders[0],
            $match
        )
    ) {
        fwrite(
            STDERR,
            "FAIL: HTTP_TRANSPORT {$path}\n"
        );
        exit(1);
    }

    $headers = [];

    foreach (array_slice($rawHeaders, 1) as $line) {
        $position = strpos($line, ':');

        if ($position === false) {
            continue;
        }

        $key = strtolower(
            trim(substr($line, 0, $position))
        );

        $value = trim(
            substr($line, $position + 1)
        );

        $headers[$key] = $value;
    }

    return [
        'status' => (int) $match[1],
        'headers' => $headers,
        'body' => $body,
    ];
}

$privatePages = [
    '/index.php',
    '/hoy.php',
    '/semana.php',
    '/calendario.php',
    '/agenda.php',
    '/materia.php',
    '/materias.php',
    '/tareas.php',
    '/vida.php',
    '/rendimiento.php',
    '/notificaciones.php',
    '/sistema.php',
];

$privateApis = [
    '/api/quick-add.php',
    '/api/search.php',
    '/api/notifications.php',
    '/api/vida.php',
];

$specialRoutes = [
    '/login.php',
    '/registro.php',
    '/mfa-configurar.php',
    '/mfa-verificar.php',
    '/admin-invitaciones.php',
];

foreach ($privatePages as $path) {
    $response = anonymousRequestR39($path);

    checkHttpR39(
        $response['status'] === 303
        && ($response['headers']['location'] ?? null)
            === '/login.php',
        'ANONYMOUS_PAGE_DENIED: ' . $path,
        'HTTP_' . $response['status']
    );
}

foreach ($privateApis as $path) {
    $response = anonymousRequestR39($path);

    $payload = json_decode(
        $response['body'],
        true
    );

    $contentType = strtolower(
        $response['headers']['content-type'] ?? ''
    );

    checkHttpR39(
        $response['status'] === 401
        && str_starts_with(
            $contentType,
            'application/json'
        )
        && is_array($payload)
        && ($payload['error'] ?? null)
            === 'Autenticación requerida',
        'ANONYMOUS_API_DENIED: ' . $path,
        'HTTP_' . $response['status']
    );
}

foreach ($specialRoutes as $path) {
    $response = anonymousRequestR39($path);

    checkHttpR39(
        $response['status'] === 503,
        'MISSING_PRIVATE_HOST_CONFIG_FAIL_CLOSED: ' . $path,
        'HTTP_' . $response['status']
    );
}

$getLogout = anonymousRequestR39(
    '/logout.php',
    'GET'
);

checkHttpR39(
    $getLogout['status'] === 405,
    'LOGOUT_GET_REJECTED',
    'HTTP_' . $getLogout['status']
);

$postLogout = anonymousRequestR39(
    '/logout.php',
    'POST'
);

checkHttpR39(
    $postLogout['status'] === 403,
    'LOGOUT_POST_WITHOUT_CSRF_REJECTED',
    'HTTP_' . $postLogout['status']
);

checkHttpR39(
    $GLOBALS['r39_http_assertions'] === 23,
    'HTTP_ASSERTION_COUNT_CONTRACT'
);

// The count contract above is an internal
// consistency check, not an additional route.
echo "R39_HTTP_ANONYMOUS=PASS_23_RESPONSES\n";
