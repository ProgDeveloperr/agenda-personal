<?php
declare(strict_types=1);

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
    || ($config['DB_USER'] ?? '') !== 'r39_test_app'
) {
    throw new RuntimeException(
        'Unsafe persistence test environment.'
    );
}

require_once dirname(__DIR__, 2)
    . '/app/database.php';

$pdo = db();

if (
    $pdo->query('SELECT DATABASE()')->fetchColumn()
        !== 'agenda_r39_staging'
) {
    throw new RuntimeException(
        'Unexpected database.'
    );
}

$checks = 0;

function checkVersionR53(
    bool $condition,
    string $label
): void {
    global $checks;

    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }

    $checks++;

    echo "PASS: {$label}\n";
}

function versionR53(PDO $pdo, int $uid): string
{
    $query = $pdo->prepare(
        'SELECT auth_version FROM usuarios WHERE id=:id'
    );

    $query->execute(['id' => $uid]);

    $value = $query->fetchColumn();

    if ($value === false) {
        throw new RuntimeException(
            'Synthetic account missing.'
        );
    }

    return (string)$value;
}

function rejectsVersionR53(
    PDO $pdo,
    string $sql
): bool {
    try {
        $pdo->exec($sql);
        return false;
    } catch (PDOException $error) {
        return $error->getCode() === '45000';
    }
}

$uid = 91901;

echo "\n[R53 AUTH VERSION PERSISTENCE]\n";

$pdo->beginTransaction();

try {
    checkVersionR53(
        versionR53($pdo, 91001) === '1'
        && versionR53($pdo, 91002) === '1',
        'AUTH_VERSION_EXISTING_ACCOUNTS'
    );

    $synthetic = bin2hex(random_bytes(24));

    $hash = password_hash(
        $synthetic,
        PASSWORD_BCRYPT
    );

    $insert = $pdo->prepare(
        "INSERT INTO usuarios
            (id,username,nombre,password_hash,rol,activo)
         VALUES
            (91901,'r53_version_fixture',
             'Synthetic Account',:hash,'USER',1)"
    );

    $insert->execute(['hash' => $hash]);

    checkVersionR53(
        versionR53($pdo, $uid) === '1',
        'AUTH_VERSION_NEW_ACCOUNT'
    );

    $operations = [
        [
            'UPDATE usuarios
             SET activo=activo,
                 rol=rol,
                 password_hash=password_hash
             WHERE id=91901',
            '1',
            'NOOP_PRESERVED',
        ],
        [
            'UPDATE usuarios SET ultimo_login_at=NOW()
             WHERE id=91901',
            '1',
            'LAST_LOGIN_PRESERVED',
        ],
        [
            "UPDATE usuarios SET nombre='Synthetic Updated'
             WHERE id=91901",
            '1',
            'PROFILE_PRESERVED',
        ],
        [
            'UPDATE usuarios SET activo=0 WHERE id=91901',
            '2',
            'DISABLE_INCREMENT',
        ],
        [
            'UPDATE usuarios SET activo=1 WHERE id=91901',
            '3',
            'REENABLE_INCREMENT',
        ],
        [
            "UPDATE usuarios SET rol='ADMIN' WHERE id=91901",
            '4',
            'PROMOTION_INCREMENT',
        ],
        [
            "UPDATE usuarios SET rol='USER' WHERE id=91901",
            '5',
            'DEMOTION_INCREMENT',
        ],
    ];

    foreach ($operations as [$sql, $expected, $label]) {
        $pdo->exec($sql);

        checkVersionR53(
            versionR53($pdo, $uid) === $expected,
            'AUTH_VERSION_' . $label
        );
    }

    $newHash = password_hash(
        bin2hex(random_bytes(24)),
        PASSWORD_BCRYPT
    );

    $rotate = $pdo->prepare(
        'UPDATE usuarios SET password_hash=:hash
         WHERE id=91901'
    );

    $rotate->execute(['hash' => $newHash]);

    checkVersionR53(
        versionR53($pdo, $uid) === '6',
        'AUTH_VERSION_PASSWORD_CHANGE'
    );

    $caseVariant = substr_replace(
        $newHash, 'Y', 2, 1
    );

    $rotate->execute(['hash' => $caseVariant]);

    checkVersionR53(
        $caseVariant !== $newHash
        && versionR53($pdo, $uid) === '7',
        'AUTH_VERSION_BINARY_HASH_COMPARISON'
    );

    $pdo->exec(
        'UPDATE usuarios
         SET auth_version=auth_version+1
         WHERE id=91901'
    );

    checkVersionR53(
        versionR53($pdo, $uid) === '8',
        'AUTH_VERSION_EXPLICIT_REVOCATION'
    );

    $pdo->exec(
        "UPDATE usuarios
         SET rol='ADMIN',
             activo=0,
             auth_version=auth_version+1
         WHERE id=91901"
    );

    checkVersionR53(
        versionR53($pdo, $uid) === '9',
        'AUTH_VERSION_COMBINED_CHANGE_ONCE'
    );

    checkVersionR53(
        rejectsVersionR53(
            $pdo,
            'UPDATE usuarios SET auth_version=1
             WHERE id=91901'
        )
        && versionR53($pdo, $uid) === '9',
        'AUTH_VERSION_DECREASE_REJECTED'
    );

    checkVersionR53(
        rejectsVersionR53(
            $pdo,
            'UPDATE usuarios
             SET auth_version=auth_version+5
             WHERE id=91901'
        )
        && versionR53($pdo, $uid) === '9',
        'AUTH_VERSION_JUMP_REJECTED'
    );

    checkVersionR53(
        versionR53($pdo, 91001) === '1'
        && versionR53($pdo, 91002) === '1',
        'AUTH_VERSION_OTHER_TENANTS_PRESERVED'
    );

    unset(
        $synthetic, $hash, $newHash, $caseVariant
    );

} finally {
    $pdo->rollBack();
}

checkVersionR53(
    (int)$pdo->query(
        'SELECT COUNT(*) FROM usuarios WHERE id=91901'
    )->fetchColumn() === 0
    && versionR53($pdo, 91001) === '1'
    && versionR53($pdo, 91002) === '1',
    'AUTH_VERSION_ROLLBACK_PRESERVED'
);

if ($checks !== 17) {
    throw new RuntimeException(
        'Assertion count mismatch.'
    );
}

echo "R53_AUTH_VERSION_PERSISTENCE=PASS_17_TESTS\n";
echo "REAL_CREDENTIALS_USED=NO\n";
