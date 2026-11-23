<?php
declare(strict_types=1);

// ARK3360-R39-H2E2B2
// Test only. The production application is never modified.

$config = parse_ini_file(
    '/run/agenda/agenda.env',
    false,
    INI_SCANNER_RAW
);

if (
    PHP_SAPI !== 'cli'
    || !is_array($config)
    || ($config['DB_NAME'] ?? '') !== 'agenda_r39_staging'
    || ($config['DB_HOST'] ?? '') !== '127.0.0.1'
    || ($config['AGENDA_PUBLIC_HOST'] ?? '') !== 'r39.test.invalid'
    || preg_match(
        '/\A[a-f0-9]{64}\z/D',
        (string)($config['AGENDA_MFA_KEY_HEX'] ?? '')
    ) !== 1
    || realpath('/tmp/r39-sessions') !== '/tmp/r39-sessions'
) {
    throw new RuntimeException(
        'Unsafe concurrency test environment.'
    );
}

require_once '/var/www/app/auth.php';

const R39_RACE_USER_ID = 91004;

function raceWorkerR39(string $dir, string $slot): never
{
    if (
        !in_array($slot, ['1', '2'], true)
        || preg_match(
            '~\A/tmp/r39-mfa-race-[a-f0-9]{20}\z~D',
            $dir
        ) !== 1
        || realpath($dir) !== $dir
        || is_link($dir)
    ) {
        exit(42);
    }

    $input = $dir . '/input-' . $slot . '.json';

    if (!is_file($input) || is_link($input)) {
        exit(43);
    }

    $data = json_decode(
        (string)file_get_contents($input),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (
        !is_array($data)
        || ($data['uid'] ?? null) !== R39_RACE_USER_ID
        || !in_array(
            $data['kind'] ?? '',
            ['TOTP', 'RECOVERY'],
            true
        )
        || !is_string($data['session'] ?? null)
        || preg_match(
            '/\A[A-Za-z0-9,-]{16,128}\z/D',
            $data['session']
        ) !== 1
        || !is_string($data['code'] ?? null)
        || strlen($data['code']) > 50
    ) {
        exit(44);
    }

    session_name('agenda_session');
    session_id($data['session']);

    agendaIniciarSesionSegura();

    if (
        !agendaMfaPending()
        || ($_SESSION['mfa_pending_user_id'] ?? null)
            !== R39_RACE_USER_ID
        || isset($_SESSION['auth_user_id'])
        || db()->query('SELECT DATABASE()')->fetchColumn()
            !== 'agenda_r39_staging'
    ) {
        exit(45);
    }

    if (
        file_put_contents(
            $dir . '/ready-' . $slot,
            'READY',
            LOCK_EX
        ) !== 5
    ) {
        exit(46);
    }

    $deadline = microtime(true) + 12;

    while (!is_file($dir . '/go')) {
        if (microtime(true) >= $deadline) {
            exit(47);
        }
        usleep(10000);
    }

    if (
        file_put_contents(
            $dir . '/entered-' . $slot,
            'ENTERED',
            LOCK_EX
        ) !== 7
    ) {
        exit(48);
    }

    $accepted = agendaMfaVerifyPending(
        $data['code']
    );

    $authenticated =
        agendaPrincipalAutenticado() !== null;

    $pending = agendaMfaPending();

    session_write_close();

    if (
        $accepted !== $authenticated
        || ($accepted && $pending)
    ) {
        exit(49);
    }

    $result = json_encode(
        [
            'accepted' => $accepted,
            'authenticated' => $authenticated,
            'pending' => $pending,
        ],
        JSON_THROW_ON_ERROR
    );

    $temporary = $dir . '/result-' . $slot . '.part';
    $final = $dir . '/result-' . $slot . '.json';

    if (
        file_put_contents(
            $temporary,
            $result,
            LOCK_EX
        ) !== strlen($result)
        || !rename($temporary, $final)
    ) {
        exit(50);
    }

    exit(0);
}

// Worker mode: never enter coordinator logic.
if (($argv[1] ?? '') === '--worker') {
    raceWorkerR39(
        (string)($argv[2] ?? ''),
        (string)($argv[3] ?? '')
    );
}

if ($argc !== 1) {
    throw new RuntimeException(
        'Unexpected coordinator arguments.'
    );
}

$db = db();

if (
    $db->query('SELECT DATABASE()')->fetchColumn()
    !== 'agenda_r39_staging'
) {
    throw new RuntimeException(
        'Unexpected database.'
    );
}

// Buffer test output so PHP session_start can run
// without headers_sent() errors.
$checks = [];

function passR39(bool $condition, string $label): void
{
    global $checks;

    if (!$condition) {
        throw new RuntimeException(
            'FAILED: ' . $label
        );
    }

    $checks[] = $label;
}

$username = 'r39_mfa_concurrency';
$password = bin2hex(random_bytes(24));
$passwordHash = password_hash(
    $password,
    PASSWORD_BCRYPT
);

$secret = agendaTotpBase32Encode(
    random_bytes(20)
);

$sealed = agendaMfaEncryptSecret(
    $secret
);

$recovery = implode(
    '-',
    str_split(
        strtoupper(bin2hex(random_bytes(16))),
        4
    )
);

$recoveryHash = agendaMfaRecoveryHash(
    $recovery
);

// Independent synthetic ADMIN, separate from the
// existing 107 HTTPS assertions.
$db->beginTransaction();

try {
    $exists = $db->prepare(
        'SELECT COUNT(*) FROM usuarios WHERE id=:id'
    );

    $exists->execute([
        'id' => R39_RACE_USER_ID,
    ]);

    if ((int)$exists->fetchColumn() !== 0) {
        throw new RuntimeException(
            'Synthetic user ID collision.'
        );
    }

    $insertUser = $db->prepare(
        'INSERT INTO usuarios '
        . '(id,username,nombre,password_hash,rol,activo) '
        . "VALUES (:id,:username,'R39 MFA Race',"
        . ":hash,'ADMIN',1)"
    );

    $insertUser->execute([
        'id' => R39_RACE_USER_ID,
        'username' => $username,
        'hash' => $passwordHash,
    ]);

    $insertMfa = $db->prepare(
        'INSERT INTO usuario_mfa '
        . '(user_id,secret_nonce,secret_cipher,'
        . 'enabled_at,last_used_step) '
        . 'VALUES (:id,:nonce,:cipher,NOW(),-1)'
    );

    $insertMfa->bindValue(
        ':id',
        R39_RACE_USER_ID,
        PDO::PARAM_INT
    );

    $insertMfa->bindValue(
        ':nonce',
        $sealed['nonce'],
        PDO::PARAM_LOB
    );

    $insertMfa->bindValue(
        ':cipher',
        $sealed['cipher'],
        PDO::PARAM_LOB
    );

    $insertMfa->execute();

    $insertRecovery = $db->prepare(
        'INSERT INTO usuario_mfa_recuperacion '
        . '(user_id,code_hash) '
        . 'VALUES (:id,:hash)'
    );

    $insertRecovery->execute([
        'id' => R39_RACE_USER_ID,
        'hash' => $recoveryHash,
    ]);

    $db->commit();

} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    throw $e;
}

passR39(
    agendaMfaEnabled(R39_RACE_USER_ID),
    'CONCURRENT_SYNTHETIC_ADMIN_MFA_ENABLED'
);

function createPendingR39(
    string $username,
    string $password
): string {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    session_id('');
    agendaIniciarSesionSegura();

    if (!agendaIntentarLogin($username, $password)) {
        throw new RuntimeException(
            'Synthetic login rejected.'
        );
    }

    if (
        !agendaMfaPending()
        || ($_SESSION['mfa_pending_user_id'] ?? null)
            !== R39_RACE_USER_ID
        || isset($_SESSION['auth_user_id'])
    ) {
        throw new RuntimeException(
            'Password login must create pending MFA.'
        );
    }

    $sessionId = session_id();
    session_write_close();

    if (
        preg_match(
            '/\A[A-Za-z0-9,-]{16,128}\z/D',
            $sessionId
        ) !== 1
    ) {
        throw new RuntimeException(
            'Invalid synthetic session ID.'
        );
    }

    return $sessionId;
}

function raceR39(
    string $kind,
    string $code,
    string $username,
    string $password
): void {
    global $db;

    $sessions = [
        '1' => createPendingR39(
            $username,
            $password
        ),
        '2' => createPendingR39(
            $username,
            $password
        ),
    ];

    passR39(
        $sessions['1'] !== $sessions['2'],
        $kind . '_DISTINCT_PENDING_SESSIONS'
    );

    $folder = '/tmp/r39-mfa-race-'
        . bin2hex(random_bytes(10));

    if (
        !mkdir($folder, 0700, false)
        || realpath($folder) !== $folder
    ) {
        throw new RuntimeException(
            'Cannot create race directory.'
        );
    }

    $processes = [];
    $lockHeld = false;

    try {
        foreach (['1', '2'] as $slot) {
            $payload = json_encode(
                [
                    'uid' => R39_RACE_USER_ID,
                    'kind' => $kind,
                    'session' => $sessions[$slot],
                    'code' => $code,
                ],
                JSON_THROW_ON_ERROR
            );

            $path = $folder . '/input-'
                . $slot . '.json';

            if (
                file_put_contents(
                    $path,
                    $payload,
                    LOCK_EX
                ) !== strlen($payload)
                || !chmod($path, 0600)
            ) {
                throw new RuntimeException(
                    'Worker input failed.'
                );
            }
        }

        // Hold the target row while both workers
        // reach the actual MFA verification call.
        $db->beginTransaction();
        $lockHeld = true;

        $lock = $db->prepare(
            'SELECT user_id FROM usuario_mfa '
            . 'WHERE user_id=:id FOR UPDATE'
        );

        $lock->execute([
            'id' => R39_RACE_USER_ID,
        ]);

        if (
            (int)$lock->fetchColumn()
            !== R39_RACE_USER_ID
        ) {
            throw new RuntimeException(
                'MFA lock target missing.'
            );
        }

        $lock->closeCursor();

        foreach (['1', '2'] as $slot) {
            $command = [
                PHP_BINARY,
                '-d',
                'session.save_path=/tmp/r39-sessions',
                __FILE__,
                '--worker',
                $folder,
                $slot,
            ];

            $descriptors = [
                0 => ['file', '/dev/null', 'r'],
                1 => [
                    'file',
                    $folder . '/stdout-' . $slot,
                    'w',
                ],
                2 => [
                    'file',
                    $folder . '/stderr-' . $slot,
                    'w',
                ],
            ];

            $proc = proc_open(
                $command,
                $descriptors,
                $pipes,
                '/var/www'
            );

            if (!is_resource($proc)) {
                throw new RuntimeException(
                    'PHP worker startup failed.'
                );
            }

            $processes[$slot] = $proc;
        }

        $waitFor = static function (
            array $names
        ) use ($folder, $processes): void {
            $deadline = microtime(true) + 10;

            do {
                $ready = 0;

                foreach ($names as $name) {
                    if (is_file($folder . '/' . $name)) {
                        $ready++;
                    }
                }

                if ($ready === count($names)) {
                    return;
                }

                usleep(10000);

            } while (microtime(true) < $deadline);

            // R39_H2E2B2_D1_SAFE_WORKER_DIAGNOSTICS
            // Never print raw worker stderr: PHP stack traces
            // can contain synthetic passwords or MFA codes.

            echo "R39_RACE_BARRIER_TIMEOUT=YES\n";

            foreach (['1', '2'] as $slot) {
                $ready = is_file(
                    $folder . '/ready-' . $slot
                );

                $entered = is_file(
                    $folder . '/entered-' . $slot
                );

                $result = is_file(
                    $folder . '/result-' . $slot . '.json'
                );

                $proc = $processes[$slot] ?? null;

                $status = is_resource($proc)
                    ? proc_get_status($proc)
                    : null;

                $running = is_array($status)
                    && ($status['running'] ?? false);

                $exitCode = is_array($status)
                    ? (int)($status['exitcode'] ?? -999)
                    : -999;

                $stderrFile = $folder
                    . '/stderr-' . $slot;

                $stderr = is_file($stderrFile)
                    ? (string)file_get_contents(
                        $stderrFile
                    )
                    : '';

                $errorType = 'EMPTY';

                if ($stderr !== '') {
                    $errorType = 'OTHER';

                    if (str_contains(
                        $stderr,
                        'session_start'
                    )) {
                        $errorType = 'SESSION_START';
                    } elseif (str_contains(
                        $stderr,
                        'Permission denied'
                    )) {
                        $errorType = 'PERMISSION';
                    } elseif (str_contains(
                        $stderr,
                        'SQLSTATE'
                    )) {
                        $errorType = 'DATABASE';
                    } elseif (str_contains(
                        $stderr,
                        'Parse error'
                    )) {
                        $errorType = 'PHP_PARSE';
                    } elseif (str_contains(
                        $stderr,
                        'Fatal error'
                    )) {
                        $errorType = 'PHP_FATAL';
                    } elseif (str_contains(
                        $stderr,
                        'Warning'
                    )) {
                        $errorType = 'PHP_WARNING';
                    }
                }

                printf(
                    "R39_WORKER_%s_READY=%s\n",
                    $slot,
                    $ready ? 'YES' : 'NO'
                );

                printf(
                    "R39_WORKER_%s_ENTERED=%s\n",
                    $slot,
                    $entered ? 'YES' : 'NO'
                );

                printf(
                    "R39_WORKER_%s_RESULT=%s\n",
                    $slot,
                    $result ? 'YES' : 'NO'
                );

                printf(
                    "R39_WORKER_%s_RUNNING=%s\n",
                    $slot,
                    $running ? 'YES' : 'NO'
                );

                printf(
                    "R39_WORKER_%s_EXIT_CODE=%d\n",
                    $slot,
                    $exitCode
                );

                printf(
                    "R39_WORKER_%s_ERROR_TYPE=%s\n",
                    $slot,
                    $errorType
                );

                printf(
                    "R39_WORKER_%s_STDERR_BYTES=%d\n",
                    $slot,
                    strlen($stderr)
                );
            }

            throw new RuntimeException(
                'Workers did not reach race barrier.'
            );
        };

        $waitFor([
            'ready-1',
            'ready-2',
        ]);

        passR39(
            true,
            $kind . '_TWO_WORKERS_READY'
        );

        if (
            file_put_contents(
                $folder . '/go.part',
                'GO',
                LOCK_EX
            ) !== 2
            || !rename(
                $folder . '/go.part',
                $folder . '/go'
            )
        ) {
            throw new RuntimeException(
                'Race barrier release failed.'
            );
        }

        $waitFor([
            'entered-1',
            'entered-2',
        ]);

        passR39(
            true,
            $kind . '_TWO_WORKERS_ENTERED_VERIFICATION'
        );

        // Keep the SQL row locked briefly, forcing
        // both independent PHP workers to contend.
        usleep(250000);

        passR39(
            !is_file($folder . '/result-1.json')
            && !is_file($folder . '/result-2.json'),
            $kind . '_MFA_ROW_LOCK_HOLDS_BOTH_WORKERS'
        );

        $db->commit();
        $lockHeld = false;

        $waitFor([
            'result-1.json',
            'result-2.json',
        ]);

        $results = [];

        foreach (['1', '2'] as $slot) {
            $raw = file_get_contents(
                $folder . '/result-'
                . $slot . '.json'
            );

            $results[$slot] = json_decode(
                (string)$raw,
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            $exitCode = proc_close(
                $processes[$slot]
            );

            unset($processes[$slot]);

            if ($exitCode !== 0) {
                throw new RuntimeException(
                    'PHP worker exited unsuccessfully.'
                );
            }
        }

        $winners = 0;
        $losers = 0;
        $authenticated = 0;

        foreach ($results as $result) {
            if (!is_array($result)) {
                throw new RuntimeException(
                    'Invalid worker result.'
                );
            }

            if (($result['accepted'] ?? null) === true) {
                $winners++;
            } elseif (
                ($result['accepted'] ?? null) === false
            ) {
                $losers++;
            }

            if (
                ($result['authenticated'] ?? null)
                === true
            ) {
                $authenticated++;
            }
        }

        passR39(
            $winners === 1 && $losers === 1,
            $kind . '_EXACTLY_ONE_ACCEPTED'
        );

        passR39(
            $authenticated === 1,
            $kind . '_ONLY_WINNER_AUTHENTICATED'
        );

    } finally {
        if (
            $lockHeld
            && $db->inTransaction()
        ) {
            $db->rollBack();
        }

        foreach ($processes as $proc) {
            proc_terminate($proc);
            proc_close($proc);
        }

        foreach (glob($folder . '/*') ?: [] as $file) {
            if (
                is_file($file)
                && !is_link($file)
            ) {
                unlink($file);
            }
        }

        rmdir($folder);
    }
}

// Race 1: two simultaneous verifications of one TOTP.
$step = intdiv(time(), 30);

$totp = agendaTotpCode(
    $secret,
    $step
);

raceR39(
    'TOTP',
    $totp,
    $username,
    $password
);

$q = $db->prepare(
    'SELECT last_used_step FROM usuario_mfa '
    . 'WHERE user_id=:id'
);

$q->execute([
    'id' => R39_RACE_USER_ID,
]);

passR39(
    (int)$q->fetchColumn() === $step,
    'TOTP_RACE_STEP_CONSUMED_ONCE'
);

// Race 2: two simultaneous verifications of
// the same unused recovery code.
raceR39(
    'RECOVERY',
    $recovery,
    $username,
    $password
);

$q = $db->prepare(
    'SELECT COUNT(*), '
    . 'SUM(used_at IS NOT NULL) '
    . 'FROM usuario_mfa_recuperacion '
    . 'WHERE user_id=:id AND code_hash=:hash'
);

$q->execute([
    'id' => R39_RACE_USER_ID,
    'hash' => $recoveryHash,
]);

$row = $q->fetch(PDO::FETCH_NUM);

passR39(
    is_array($row)
    && (int)$row[0] === 1
    && (int)$row[1] === 1,
    'RECOVERY_RACE_SINGLE_PERSISTED_CONSUMPTION'
);

if (count($checks) !== 15) {
    throw new RuntimeException(
        'Unexpected concurrency assertion count.'
    );
}

foreach ($checks as $label) {
    echo 'PASS: ' . $label . PHP_EOL;
}

echo "R39_MFA_CONCURRENCY=PASS_15_ASSERTIONS\n";
echo "R39_MFA_RACE_TOTP=ONE_WINNER\n";
echo "R39_MFA_RACE_RECOVERY=ONE_WINNER\n";
echo "R39_MFA_CONCURRENCY_ISOLATED=YES\n";
