<?php
declare(strict_types=1);

const R39_HTTPS_BASE =
    'https://r39.test.invalid:18443';

$GLOBALS['r39_https_assertions'] = 0;

function assertHttpsR39(
    bool $value,
    string $label
): void {
    if (!$value) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }

    $GLOBALS['r39_https_assertions']++;
    echo "PASS: {$label}\n";
}

function createClientR39(): CurlHandle
{
    $curl = curl_init();

    if (!$curl instanceof CurlHandle) {
        throw new RuntimeException(
            'Cannot create HTTPS test client.'
        );
    }

    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CAINFO => '/tmp/r39-cert.pem',
        CURLOPT_RESOLVE => [
            'r39.test.invalid:18443:127.0.0.1'
        ],
        CURLOPT_PROXY => '',
        CURLOPT_NOPROXY => '*',
        CURLOPT_COOKIEFILE => '',
        CURLOPT_HTTP_VERSION =>
            CURL_HTTP_VERSION_1_1,
    ]);

    return $curl;
}

function requestR39(
    CurlHandle $curl,
    string $path,
    string $method = 'GET',
    array $data = []
): array {
    curl_setopt(
        $curl,
        CURLOPT_URL,
        R39_HTTPS_BASE . $path
    );

    if ($method === 'POST') {
        curl_setopt(
            $curl,
            CURLOPT_POST,
            true
        );

        curl_setopt(
            $curl,
            CURLOPT_POSTFIELDS,
            http_build_query($data)
        );
    } else {
        curl_setopt(
            $curl,
            CURLOPT_HTTPGET,
            true
        );
    }

    $raw = curl_exec($curl);

    if (!is_string($raw)) {
        fwrite(
            STDERR,
            "HTTPS_TRANSPORT_FAILED: "
            . curl_error($curl)
            . "\n"
        );
        exit(1);
    }

    $headerBytes = curl_getinfo(
        $curl,
        CURLINFO_HEADER_SIZE
    );

    return [
        'status' => (int) curl_getinfo(
            $curl,
            CURLINFO_RESPONSE_CODE
        ),
        'verify' => (int) curl_getinfo(
            $curl,
            CURLINFO_SSL_VERIFYRESULT
        ),
        'headers' => substr(
            $raw,
            0,
            $headerBytes
        ),
        'body' => substr(
            $raw,
            $headerBytes
        ),
    ];
}

function tokenR39(string $html): ?string
{
    if (preg_match(
        '/name="csrf_token"\s+value="([a-f0-9]{64})"/',
        $html,
        $match
    ) !== 1) {
        return null;
    }

    return $match[1];
}

function sessionIdR39(
    string $headers
): ?string {
    if (preg_match(
        '/^Set-Cookie:\s*agenda_session=([a-zA-Z0-9,-]+);/mi',
        $headers,
        $match
    ) !== 1) {
        return null;
    }

    return $match[1];
}

$a = createClientR39();
$b = createClientR39();

$ra = requestR39($a, '/login.php');
$rb = requestR39($b, '/login.php');

assertHttpsR39(
    $ra['status'] === 200,
    'LOGIN_PAGE_SESSION_A_HTTP_200'
);

assertHttpsR39(
    $rb['status'] === 200,
    'LOGIN_PAGE_SESSION_B_HTTP_200'
);

assertHttpsR39(
    $ra['verify'] === 0
    && $rb['verify'] === 0,
    'TLS_CERTIFICATE_VALIDATION'
);

assertHttpsR39(
    stripos(
        $ra['headers'],
        'Strict-Transport-Security:'
    ) !== false,
    'HSTS_PRESENT'
);

assertHttpsR39(
    preg_match(
        '/^Set-Cookie:.*agenda_session=.*;.*secure.*httponly.*samesite=strict/im',
        $ra['headers']
    ) === 1,
    'COOKIE_SECURE_HTTPONLY_SAMESITE'
);

$ta = tokenR39($ra['body']);
$tb = tokenR39($rb['body']);

assertHttpsR39(
    $ta !== null
    && $tb !== null
    && $ta !== $tb,
    'INDEPENDENT_CSRF_TOKENS'
);

$sa = sessionIdR39($ra['headers']);
$sb = sessionIdR39($rb['headers']);

assertHttpsR39(
    $sa !== null
    && $sb !== null
    && $sa !== $sb,
    'INDEPENDENT_SESSION_COOKIES'
);

$ra2 = requestR39($a, '/login.php');
$rb2 = requestR39($b, '/login.php');

assertHttpsR39(
    tokenR39($ra2['body']) === $ta,
    'SESSION_A_COOKIE_PERSISTENCE'
);

assertHttpsR39(
    tokenR39($rb2['body']) === $tb,
    'SESSION_B_COOKIE_PERSISTENCE'
);

$badA = requestR39(
    $a,
    '/login.php',
    'POST',
    [
        'username' => 'invalid-user',
        'password' => 'invalid-password',
        'csrf_token' => $tb,
    ]
);

assertHttpsR39(
    $badA['status'] === 200
    && str_contains(
        $badA['body'],
        'No se pudo iniciar sesión'
    ),
    'CROSS_SESSION_CSRF_A_REJECTED'
);

$badB = requestR39(
    $b,
    '/login.php',
    'POST',
    [
        'username' => 'invalid-user',
        'password' => 'invalid-password',
        'csrf_token' => $ta,
    ]
);

assertHttpsR39(
    $badB['status'] === 200
    && str_contains(
        $badB['body'],
        'No se pudo iniciar sesión'
    ),
    'CROSS_SESSION_CSRF_B_REJECTED'
);

$apiA = requestR39(
    $a,
    '/api/search.php?q=test'
);

assertHttpsR39(
    $apiA['status'] === 401
    && str_contains(
        $apiA['body'],
        'Autenticación requerida'
    ),
    'COOKIE_ALONE_DOES_NOT_AUTHENTICATE'
);

$adminA = requestR39(
    $a,
    '/sistema.php'
);

assertHttpsR39(
    $adminA['status'] === 303
    && stripos(
        $adminA['headers'],
        'Location: /login.php'
    ) !== false,
    'ADMIN_ROUTE_ANONYMOUS_DENIED'
);

$logoutA = requestR39(
    $a,
    '/logout.php'
);

assertHttpsR39(
    $logoutA['status'] === 405,
    'LOGOUT_GET_REJECTED'
);

assertHttpsR39(
    $GLOBALS['r39_https_assertions'] === 14,
    'ASSERTION_COUNT_CONTRACT'
);

echo "R39_HTTPS_PREAUTH_SESSION=PASS_14_TESTS\n";

curl_close($a);
curl_close($b);
