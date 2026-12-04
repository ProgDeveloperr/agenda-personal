<?php
require_once '/var/www/app/personal_export_service.php';
require_once '/var/www/app/config.php';

final class ExportInterleavedPDO extends PDO
{
    public ?Closure $beforeSection = null;
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->beforeSection !== null && str_starts_with($query, 'SELECT fecha_nacimiento,horizonte_vida_anios')) {
            $callback = $this->beforeSection;
            $this->beforeSection = null;
            $callback();
        }
        return parent::prepare($query, $options);
    }
}
function stressVersion(PDO $pdo, int $id): string {
    $q=$pdo->prepare('SELECT auth_version FROM usuarios WHERE id=?');
    $q->execute([$id]); $v=(string)$q->fetchColumn(); $q->closeCursor(); return $v;
}
function stressClearQuota(PDO $pdo): void {
    if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'agenda_r39_staging' || $pdo->inTransaction()) throw new LogicException('Unexpected test database.');
    $q=$pdo->prepare('DELETE FROM registro_rate_limits WHERE bucket_hash=?');
    $q->execute([hash('sha256','ZYGY|ACCOUNT|REAUTH|91001')]);
}
function stressLimit(callable $fn): bool {
    try { $fn(); return false; } catch (PersonalExportLimitException) { return true; }
}
function stressFind(array $rows, string $id): array {
    foreach ($rows as $row) if (($row['id']??null)===$id) return $row;
    throw new RuntimeException('Synthetic fixture missing.');
}
checkR39($db->query('SELECT DATABASE()')->fetchColumn()==='agenda_r39_staging', 'EXPORT_STRESS_SYNTHETIC_DB');
$cfg=appConfig()['db'];
$reader=new ExportInterleavedPDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',$cfg['host'],$cfg['port'],$cfg['name']),$cfg['user'],$cfg['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_STRINGIFY_FETCHES=>false]);
checkR39($reader->query('SELECT DATABASE()')->fetchColumn()==='agenda_r39_staging' && $reader->query('SELECT CONNECTION_ID()')->fetchColumn()!==$db->query('SELECT CONNECTION_ID()')->fetchColumn(), 'EXPORT_STRESS_DISTINCT_CONNECTIONS');
$id=91001; $pw=$accounts['a']['password']; $v=stressVersion($db,$id); $otherVersion=stressVersion($db,91002);
$initialBuffered=(bool)$reader->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
$initialIsolation=$reader->query('SELECT @@session.tx_isolation')->fetchColumn();
$make=function() use ($db,$reader,$id,$v,$pw): string { stressClearQuota($db); return personalExportCreate($reader,$id,$v,$pw); };
checkR39((int)$db->query('SELECT COUNT(*) FROM tareas WHERE user_id=91001')->fetchColumn()===2, 'EXPORT_STRESS_BASELINE');
$db->exec("INSERT INTO tareas (user_id,titulo) SELECT 91001,'R54_EXPORT_STRESS_ROW' FROM seq_1_to_9998");
$raw=$make(); $decoded=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
checkR39(count($decoded['datos']['tareas'])===10000 && strlen($raw)<=8*1024*1024, 'EXPORT_STRESS_SECTION_EXACT_LIMIT');
unset($raw,$decoded);
$db->exec("INSERT INTO tareas (user_id,titulo) VALUES (91001,'R54_EXPORT_STRESS_ROW')");
checkR39(stressLimit($make), 'EXPORT_STRESS_SECTION_OVER_LIMIT');
checkR39(!$reader->inTransaction() && (bool)$reader->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY)===$initialBuffered && $reader->query('SELECT 1')->fetchColumn()==1, 'EXPORT_STRESS_SECTION_FAILURE_CLEANUP');
$db->exec("DELETE FROM tareas WHERE user_id=91001 AND titulo='R54_EXPORT_STRESS_ROW'");
$db->exec("INSERT INTO tareas (user_id,titulo,descripcion) SELECT 91001,'R54_EXPORT_STRESS_BYTES',REPEAT('x',60000) FROM seq_1_to_150");
checkR39((int)$db->query("SELECT SUM(OCTET_LENGTH(descripcion)) FROM tareas WHERE user_id=91001 AND titulo='R54_EXPORT_STRESS_BYTES'")->fetchColumn()>8*1024*1024 && stressLimit($make), 'EXPORT_STRESS_REAL_BYTE_LIMIT');
checkR39(!$reader->inTransaction() && (bool)$reader->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY)===$initialBuffered && $reader->query('SELECT 1')->fetchColumn()==1, 'EXPORT_STRESS_BYTE_FAILURE_CLEANUP');
$db->exec("DELETE FROM tareas WHERE user_id=91001 AND titulo='R54_EXPORT_STRESS_BYTES'");
$db->exec("INSERT INTO tareas (user_id,titulo) SELECT 91001,'R54_EXPORT_STRESS_TOTAL' FROM seq_1_to_9998");
$db->exec("INSERT INTO materias (user_id,nombre) SELECT 91001,'R54_EXPORT_STRESS_TOTAL' FROM seq_1_to_9999");
$db->exec("INSERT INTO eventos_academicos (user_id,materia_id,titulo,fecha) SELECT 91001,92001,'R54_EXPORT_STRESS_TOTAL','2026-12-10' FROM seq_1_to_5000");
$raw=$make(); $decoded=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
checkR39(array_sum(array_map('count',$decoded['datos']))===25000 && strlen($raw)<=8*1024*1024, 'EXPORT_STRESS_TOTAL_EXACT_LIMIT');
unset($raw,$decoded);
$db->exec("INSERT INTO eventos_academicos (user_id,materia_id,titulo,fecha) VALUES (91001,92001,'R54_EXPORT_STRESS_TOTAL','2026-12-10')");
checkR39(stressLimit($make), 'EXPORT_STRESS_TOTAL_OVER_LIMIT');
$db->exec("DELETE FROM eventos_academicos WHERE user_id=91001 AND titulo='R54_EXPORT_STRESS_TOTAL'");
$db->exec("DELETE FROM tareas WHERE user_id=91001 AND titulo='R54_EXPORT_STRESS_TOTAL'");
$db->exec("DELETE FROM materias WHERE user_id=91001 AND nombre='R54_EXPORT_STRESS_TOTAL'");
$reader->beforeSection=function() use ($db,$reader): void {
    if (!$reader->inTransaction()) throw new LogicException('Expected active snapshot.');
    $db->beginTransaction();
    $db->exec("UPDATE tareas SET titulo='R54_EXPORT_STRESS_CHANGED' WHERE id=93001 AND user_id=91001");
    $db->exec("INSERT INTO tareas (user_id,titulo) VALUES (91001,'R54_EXPORT_STRESS_ADDED')");
    $db->commit();
};
$snapshot=json_decode($make(),true,512,JSON_THROW_ON_ERROR);
checkR39($reader->beforeSection===null && count($snapshot['datos']['tareas'])===2 && stressFind($snapshot['datos']['tareas'],'93001')['titulo']===$accounts['a']['marker'], 'EXPORT_STRESS_SNAPSHOT_CONCURRENT_WRITE');
$fresh=json_decode($make(),true,512,JSON_THROW_ON_ERROR);
checkR39(count($fresh['datos']['tareas'])===3 && stressFind($fresh['datos']['tareas'],'93001')['titulo']==='R54_EXPORT_STRESS_CHANGED', 'EXPORT_STRESS_NEXT_SNAPSHOT_SEES_COMMIT');
$reader->beforeSection=function() use ($db,$reader): void {
    if (!$reader->inTransaction()) throw new LogicException('Expected active snapshot.');
    $db->exec('UPDATE usuarios SET auth_version=auth_version+1 WHERE id=91001');
};
$denied=false;
try { $make(); } catch (DomainException) { $denied=true; }
checkR39($denied && $reader->beforeSection===null && stressVersion($db,91001)!==$v, 'EXPORT_STRESS_REVOKED_DURING_SNAPSHOT_DENIED');
checkR39(!$reader->inTransaction() && (bool)$reader->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY)===$initialBuffered && $reader->query('SELECT @@session.tx_isolation')->fetchColumn()===$initialIsolation, 'EXPORT_STRESS_CONNECTION_RESTORED');
stressClearQuota($db);
$after=json_decode(personalExportCreate($reader,$id,stressVersion($db,$id),$pw),true,512,JSON_THROW_ON_ERROR);
checkR39($after['perfil']['id']==='91001' && count($after['datos']['tareas'])===3, 'EXPORT_STRESS_FRESH_VERSION_WORKS');
checkR39(stressVersion($db,91002)===$otherVersion && taskExistsR39(93002,91002) && (int)$db->query('SELECT COUNT(*) FROM tareas WHERE user_id=91002')->fetchColumn()===1, 'EXPORT_STRESS_OTHER_TENANT_PRESERVED');
if ($checks!==16) throw new RuntimeException('Stress assertion count mismatch: '.$checks);
echo "R54_PERSONAL_EXPORT_STRESS_ASSERTIONS=PASS_{$checks}_TESTS\n";
echo 'EXPORT_STRESS_PHP_PEAK_BYTES='.memory_get_peak_usage(true)."\n";
echo "EXPORT_STRESS_INTERLEAVING=REAL_TWO_CONNECTIONS\nPERSONAL_EXPORT_CONTENT_PRINTED=NO\n";
