<?php
declare(strict_types=1);

require_once '/work/app/database.php';
require_once '/work/app/password_recovery_service.php';

try {
    $cfg = parse_ini_file('/run/agenda/agenda.env', false, INI_SCANNER_RAW);
    if (PHP_SAPI !== 'cli' || !is_array($cfg)
        || ($cfg['DB_NAME'] ?? '') !== 'agenda_r39_staging'
        || ($cfg['DB_HOST'] ?? '') !== '127.0.0.1'
        || ($cfg['DB_USER'] ?? '') !== 'r39_test_app') {
        throw new LogicException('Unsafe recovery test context.');
    }
    $pdo = db();
    recoveryRequireEnvironment($pdo);
    $pdo->exec('SET SESSION innodb_lock_wait_timeout=25');
    $args = json_decode((string)fgets(STDIN), true, 16, JSON_THROW_ON_ERROR);
    $id = $args['id'] ?? null;
    if (!in_array($id, [91001, 91002], true)) throw new LogicException('Invalid fixture.');
    $q = $pdo->prepare('SELECT username,auth_version,password_hash FROM usuarios WHERE id=?');
    $q->execute([$id]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    $q->closeCursor();
    if (!$row || $row['username'] !== ($id===91001?'r39_test_a':'r39_test_b')) {
        throw new LogicException('Synthetic account missing.');
    }
    switch ($args['mode'] ?? '') {
        case 'seed':
            $q = $pdo->prepare('UPDATE usuarios SET password_hash=? WHERE id=?');
            $q->execute([agendaPasswordHashNew($args['password']), $id]);
            $q = $pdo->prepare('SELECT auth_version FROM usuarios WHERE id=?');
            $q->execute([$id]);
            $version = (string)$q->fetchColumn();
            $q->closeCursor();
            echo recoveryGenerate($pdo,$id,$version,$args['password']), "\n";
            break;
        case 'generate':
            echo recoveryGenerate($pdo,$id,(string)$row['auth_version'],$args['password']), "\n";
            break;
        case 'lock':
            $pdo->beginTransaction();
            $q = $pdo->prepare('SELECT id FROM usuarios WHERE id=? FOR UPDATE');
            $q->execute([$id]);
            if ((int)$q->fetchColumn() !== $id) throw new LogicException('Lock failed.');
            $q->closeCursor();
            echo "READY\n";
            fflush(STDOUT);
            if (trim((string)fgets(STDIN)) !== 'RELEASE') throw new LogicException('Release missing.');
            $pdo->rollBack();
            echo "RELEASED\n";
            break;
        case 'reset':
            try {
                recoveryReset($pdo,$row['username'],$args['key'],$args['password'],$args['password']);
                echo "ACCEPTED\n";
            } catch (DomainException) {
                echo "DENIED\n";
            }
            break;
        case 'verify':
            echo agendaPasswordVerify($args['password'],$row['password_hash']) ? "MATCH\n" : "NO_MATCH\n";
            break;
        default:
            throw new LogicException('Invalid test operation.');
    }
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, 'RECOVERY_WORKER_ERROR=' . get_class($e) . "\n");
    exit(1);
}
