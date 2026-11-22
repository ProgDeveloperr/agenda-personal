<?php
declare(strict_types=1);

// R39-H2C3: use only the disposable test database.
$settings = parse_ini_file('/run/agenda/agenda.env', false, INI_SCANNER_RAW);
if (!is_array($settings)
    || ($settings['DB_NAME'] ?? null) !== 'agenda_r39_staging'
    || !in_array(($settings['DB_HOST'] ?? ''), ['127.0.0.1', 'localhost'], true)
    || ($settings['AGENDA_PUBLIC_HOST'] ?? '') !== 'r39.test.invalid') {
    throw new RuntimeException('R39 test environment invariant failed.');
}

require_once '/var/www/app/database.php';
$pdo = db();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'agenda_r39_staging') {
    throw new RuntimeException('Unexpected database selected.');
}

$accounts = [];
$pdo->beginTransaction();
try {
    foreach ([91001 => 'a', 91002 => 'b'] as $id => $label) {
        $stmt = $pdo->prepare('SELECT username FROM usuarios WHERE id = :id FOR UPDATE');
        $stmt->execute(['id' => $id]);
        $username = $stmt->fetchColumn();
        if (!is_string($username) || $username === '') {
            throw new RuntimeException('Missing synthetic fixture user.');
        }

        $password = bin2hex(random_bytes(24));
        $update = $pdo->prepare(
            "UPDATE usuarios SET password_hash = :hash, rol = 'USER', activo = 1 WHERE id = :id"
        );
        $update->execute([
            'hash' => password_hash($password, PASSWORD_BCRYPT),
            'id' => $id,
        ]);

        $accounts[$label] = [
            'id' => $id,
            'username' => $username,
            'password' => $password,
        ];
    }

    $adminId = 91003;
    $exists = $pdo->prepare('SELECT COUNT(*) FROM usuarios WHERE id = :id');
    $exists->execute(['id' => $adminId]);

    if ((int)$exists->fetchColumn() !== 0) {
        throw new RuntimeException('Unexpected admin fixture collision.');
    }

    $adminPassword = bin2hex(random_bytes(24));
    $adminUsername = 'r39_h2c3_admin';

    $insert = $pdo->prepare(
        "INSERT INTO usuarios (id, username, nombre, password_hash, rol, activo) "
        . "VALUES (:id, :username, 'R39 Admin Synthetic', :hash, 'ADMIN', 1)"
    );
    $insert->execute([
        'id' => $adminId,
        'username' => $adminUsername,
        'hash' => password_hash($adminPassword, PASSWORD_BCRYPT),
    ]);

    $accounts['admin'] = [
        'id' => $adminId,
        'username' => $adminUsername,
        'password' => $adminPassword,
    ];

    $suffix = strtoupper(bin2hex(random_bytes(4)));

    foreach ([91001 => [93001, 'a'], 91002 => [93002, 'b']] as $owner => [$taskId, $label]) {
        $marker = 'R39H2C3_' . strtoupper($label) . '_ONLY_' . $suffix;

        $stmt = $pdo->prepare(
            'UPDATE tareas SET titulo = :title WHERE id = :id AND user_id = :owner'
        );
        $stmt->execute([
            'title' => $marker,
            'id' => $taskId,
            'owner' => $owner,
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Missing synthetic fixture task.');
        }

        $accounts[$label]['marker'] = $marker;
        $accounts[$label]['task_id'] = $taskId;
    }

    $deleteId = 93011;

    $insert = $pdo->prepare(
        "INSERT INTO tareas (id, user_id, titulo, prioridad, estado) "
        . "VALUES (:id, :owner, :title, 'MEDIA', 'PENDIENTE')"
    );
    $insert->execute([
        'id' => $deleteId,
        'owner' => 91001,
        'title' => 'R39H2C3_A_DELETE_' . $suffix,
    ]);

    $accounts['a']['delete_id'] = $deleteId;

    $pdo->commit();

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $e;
}

$file = '/tmp/r39-h2c3-accounts.json';

if (file_put_contents($file, json_encode($accounts, JSON_THROW_ON_ERROR), LOCK_EX) === false
    || !chmod($file, 0600)) {
    throw new RuntimeException('Unable to create synthetic credential store.');
}

echo "SYNTHETIC_ACCOUNTS=THREE_CREATED\n";
echo "SYNTHETIC_TASKS=THREE_VERIFIED\n";
echo "REAL_CREDENTIALS_USED=NO\n";
