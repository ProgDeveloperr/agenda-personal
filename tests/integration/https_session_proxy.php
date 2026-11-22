<?php
declare(strict_types=1);

/**
 * R39-H2C2.
 *
 * Minimal loopback-only TLS forwarding proxy.
 * TEST INFRASTRUCTURE ONLY. Not for production.
 */

const HTTPS_HOST_R39 = 'r39.test.invalid';
const MAX_BODY_R39 = 32768;

$context = stream_context_create([
    'ssl' => [
        'local_cert' => '/tmp/r39-cert.pem',
        'local_pk' => '/tmp/r39-key.pem',
        'verify_peer' => false,
        'allow_self_signed' => true,
        'disable_compression' => true,
    ],
]);

$server = @stream_socket_server(
    'tls://127.0.0.1:18443',
    $errno,
    $errstr,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    $context
);

if ($server === false) {
    fwrite(STDERR, "TLS_LISTENER_FAILED\n");
    exit(1);
}

echo "TLS_PROXY=READY\n";

while (true) {
    $client = @stream_socket_accept($server, 30);

    if (!is_resource($client)) {
        continue;
    }

    stream_set_timeout($client, 10);

    try {
        $first = fgets($client, 8192);

        if (!is_string($first) || !preg_match(
            '~^(GET|POST) (/[^ ]*) HTTP/1\.[01]$~',
            trim($first),
            $matches
        )) {
            fclose($client);
            continue;
        }

        $method = $matches[1];
        $uri = $matches[2];
        $forward = [];
        $length = 0;
        $bad = false;

        while (($line = fgets($client, 8192)) !== false) {
            if (trim($line) === '') {
                break;
            }

            $index = strpos($line, ':');

            if ($index === false) {
                $bad = true;
                break;
            }

            $name = strtolower(
                trim(substr($line, 0, $index))
            );

            $value = trim(
                substr($line, $index + 1)
            );

            if ($name === 'content-length') {
                if (!ctype_digit($value)) {
                    $bad = true;
                    break;
                }
                $length = (int) $value;
            }

            if ($name === 'transfer-encoding') {
                $bad = true;
                break;
            }

            if (in_array(
                $name,
                ['accept', 'cookie', 'content-type'],
                true
            )) {
                $forward[] = $name . ': ' . $value;
            }
        }

        if ($bad || $length > MAX_BODY_R39) {
            fclose($client);
            continue;
        }

        $body = '';

        while (strlen($body) < $length) {
            $part = fread(
                $client,
                $length - strlen($body)
            );

            if ($part === false || $part === '') {
                break;
            }

            $body .= $part;
        }

        if (strlen($body) !== $length) {
            fclose($client);
            continue;
        }

        $backend = @stream_socket_client(
            'tcp://127.0.0.1:18881',
            $errno,
            $errstr,
            5
        );

        if ($backend === false) {
            fclose($client);
            continue;
        }

        stream_set_timeout($backend, 10);

        $request = $method . ' ' . $uri
            . " HTTP/1.1\r\n"
            . 'Host: ' . HTTPS_HOST_R39 . "\r\n"
            . "X-Forwarded-Proto: https\r\n"
            . "Connection: close\r\n"
            . implode("\r\n", $forward);

        if ($forward !== []) {
            $request .= "\r\n";
        }

        if ($method === 'POST') {
            $request .=
                'Content-Length: ' . $length . "\r\n";
        }

        $request .= "\r\n" . $body;

        fwrite($backend, $request);

        while (!feof($backend)) {
            $part = fread($backend, 8192);

            if ($part === false || $part === '') {
                break;
            }

            if (fwrite($client, $part) === false) {
                break;
            }
        }

        fclose($backend);

    } catch (Throwable $error) {
        fwrite(
            STDERR,
            "TLS_PROXY_REQUEST_FAILURE\n"
        );
    }

    fclose($client);
}
