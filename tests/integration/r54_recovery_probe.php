<?php
require_once '/var/www/app/password_recovery_service.php';

function recoveryUserRow(int $id): array {
    global $db;
    $q = $db->prepare('SELECT id,username,nombre,rol,activo,auth_version,password_hash FROM usuarios WHERE id=?');
    $q->execute([$id]);
    return $q->fetch(PDO::FETCH_ASSOC);
}
function recoveryKeyRow(int $id): array|false {
    global $db;
    $q = $db->prepare('SELECT auth_version,key_hash FROM usuario_password_recuperacion WHERE user_id=?');
    $q->execute([$id]);
    return $q->fetch(PDO::FETCH_ASSOC);
}
function recoveryDenied(callable $fn): bool {
    try { $fn(); return false; } catch (DomainException) { return true; }
}
function recoveryLimited(callable $fn): bool {
    try { $fn(); return false; } catch (AccountRateLimitException) { return true; }
}
function recoveryLogin(string $username, string $password): CurlHandle {
    $client = clientR39();
    $form = requestR39($client, '/login.php');
    $token = csrfR39($form['body']);
    if ($form['status'] !== 200 || $token === null) throw new RuntimeException('Synthetic login form unavailable.');
    requestR39($client, '/login.php', ['username'=>$username,'password'=>$password,'csrf_token'=>$token]);
    return $client;
}
function recoveryApi(CurlHandle $client): int {
    return requestR39($client, '/api/search.php?q=R39H2C3')['status'];
}
function recoverySetLimit(string $key, int $count): void {
    global $db;
    $q = $db->prepare('INSERT INTO registro_rate_limits (bucket_hash,ventana_slot,intentos) VALUES (?,?,?) '
        . 'ON DUPLICATE KEY UPDATE ventana_slot=VALUES(ventana_slot),intentos=VALUES(intentos)');
    $q->execute([hash('sha256',$key),intdiv(time(),900),$count]);
}

$a = $accounts['a']; $b = $accounts['b']; $admin = $accounts['admin'];
$aid = $a['id']; $bid = $b['id']; $mid = $admin['id'];
$ar = recoveryUserRow($aid); $br = recoveryUserRow($bid); $mr = recoveryUserRow($mid);
$av = (string)$ar['auth_version']; $bv = (string)$br['auth_version'];
$next = bin2hex(random_bytes(24));
checkR39($db->query('SELECT DATABASE()')->fetchColumn() === 'agenda_r39_staging', 'RECOVERY_SYNTHETIC_DB');
checkR39(recoveryKeyRow($aid) === false && recoveryKeyRow($bid) === false, 'RECOVERY_NO_RETROACTIVE_KEYS');
checkR39(recoveryDenied(fn()=>recoveryGenerate($db,$aid,$av,'incorrect')) && recoveryKeyRow($aid) === false, 'RECOVERY_GENERATION_REAUTH_REQUIRED');
checkR39(recoveryDenied(fn()=>recoveryGenerate($db,$mid,(string)$mr['auth_version'],$admin['password'])) && recoveryKeyRow($mid) === false, 'RECOVERY_ADMIN_GENERATION_DENIED');
$key1 = recoveryGenerate($db,$aid,$av,$a['password']);
$saved = recoveryKeyRow($aid);
checkR39(preg_match('/\A[A-F0-9]{8}(?:-[A-F0-9]{8}){7}\z/D',$key1) === 1 && $saved !== false
    && hash_equals($saved['key_hash'],hash('sha256',strtolower(str_replace('-','',$key1))))
    && (string)$saved['auth_version'] === $av, 'RECOVERY_RANDOM_KEY_HASH_ONLY');
checkR39(recoveryUserRow($aid) === $ar, 'RECOVERY_GENERATION_PRESERVES_ACCOUNT');
$key2 = recoveryGenerate($db,$aid,$av,$a['password']);
checkR39($key1 !== $key2 && recoveryKeyRow($aid) !== $saved, 'RECOVERY_ROTATION_REPLACES_KEY');
checkR39(recoveryDenied(fn()=>recoveryReset($db,$a['username'],$key1,$next,$next)) && recoveryUserRow($aid) === $ar, 'RECOVERY_ROTATED_KEY_REJECTED');
checkR39(recoveryDenied(fn()=>recoveryReset($db,$b['username'],$key2,$next,$next)) && recoveryUserRow($bid) === $br, 'RECOVERY_CROSS_ACCOUNT_DENIED');
checkR39(recoveryDenied(fn()=>recoveryReset($db,$admin['username'],$key2,$next,$next)) && recoveryUserRow($mid) === $mr, 'RECOVERY_ADMIN_RESET_DENIED');
checkR39(recoveryDenied(fn()=>recoveryReset($db,$a['username'],$key2,'short','short')) && recoveryDenied(fn()=>recoveryReset($db,$a['username'],$key2,$next,$next.'x')), 'RECOVERY_PASSWORD_POLICY_AND_CONFIRMATION');
accountMutate($db,$aid,$av,'revoke','',$a['password']);
$av2 = (string)recoveryUserRow($aid)['auth_version'];
checkR39(recoveryDenied(fn()=>recoveryReset($db,$a['username'],$key2,$next,$next)), 'RECOVERY_OLD_AUTH_VERSION_REJECTED');
checkR39(recoveryDenied(fn()=>recoveryGenerate($db,$aid,$av,$a['password'])), 'RECOVERY_STALE_SESSION_GENERATION_DENIED');
$key3 = recoveryGenerate($db,$aid,$av2,$a['password']);
$c1 = recoveryLogin($a['username'],$a['password']);
$c2 = recoveryLogin($a['username'],$a['password']);
$cb = recoveryLogin($b['username'],$b['password']);
checkR39(recoveryApi($c1)===200 && recoveryApi($c2)===200 && recoveryApi($cb)===200, 'RECOVERY_LIVE_SESSIONS_READY');
$pre = recoveryUserRow($aid);
checkR39(recoveryDenied(fn()=>recoveryReset($db,$a['username'],bin2hex(random_bytes(32)),$next,$next)) && recoveryUserRow($aid)===$pre, 'RECOVERY_WRONG_KEY_PRESERVES_ACCOUNT');
recoveryReset($db,$a['username'],$key3,$next,$next);
$post = recoveryUserRow($aid);
checkR39((int)$post['auth_version']===(int)$pre['auth_version']+1 && recoveryKeyRow($aid)===false
    && agendaPasswordVerify($next,$post['password_hash']) && !agendaPasswordVerify($a['password'],$post['password_hash'])
    && password_get_info($post['password_hash'])['algoName']==='argon2id', 'RECOVERY_ATOMIC_PASSWORD_ROTATION_AND_CONSUMPTION');
checkR39(recoveryApi($c1)===401 && recoveryApi($c2)===401 && recoveryApi($cb)===200, 'RECOVERY_REVOKES_ONLY_OWN_LIVE_SESSIONS');
checkR39(recoveryDenied(fn()=>recoveryReset($db,$a['username'],$key3,$next,$next)) && recoveryUserRow($aid)===$post, 'RECOVERY_REPLAY_DENIED');
$cOld = recoveryLogin($a['username'],$a['password']);
$cNew = recoveryLogin($a['username'],$next);
checkR39(recoveryApi($cOld)===401 && recoveryApi($cNew)===200, 'RECOVERY_OLD_LOGIN_DENIED_NEW_ACCEPTED');
checkR39(recoveryUserRow($bid)===$br && recoveryUserRow($mid)===$mr
    && taskExistsR39($a['task_id'],$aid) && taskExistsR39($b['task_id'],$bid), 'RECOVERY_OTHER_TENANTS_AND_TASKS_PRESERVED');
$keyB = recoveryGenerate($db,$bid,$bv,$b['password']);
$keyBRow = recoveryKeyRow($bid);
$rollback = false;
try { recoveryReset($db,$b['username'],$keyB,$next,$next); }
catch (PDOException) { $rollback = true; }
checkR39($rollback && !$db->inTransaction() && recoveryUserRow($bid)===$br && recoveryKeyRow($bid)===$keyBRow, 'RECOVERY_CONSUMPTION_FAILURE_ROLLS_BACK');
$q = $db->prepare('UPDATE usuarios SET activo=0 WHERE id=?'); $q->execute([$bid]);
$disabled = recoveryUserRow($bid);
checkR39(recoveryDenied(fn()=>recoveryReset($db,$b['username'],$keyB,$next,$next)) && recoveryUserRow($bid)===$disabled, 'RECOVERY_SUSPENDED_ACCOUNT_DENIED');
$q = $db->prepare('UPDATE usuarios SET activo=1 WHERE id=?'); $q->execute([$bid]);
checkR39(recoveryDenied(fn()=>recoveryReset($db,$b['username'],$keyB,$next,$next)), 'RECOVERY_REACTIVATION_DOES_NOT_RESTORE_KEY');
recoverySetLimit('ZYGY|PASSWORD_RECOVERY|ACCOUNT|'.$b['username'],8);
checkR39(recoveryLimited(fn()=>recoveryReset($db,$b['username'],$keyB,$next,$next)), 'RECOVERY_ACCOUNT_RATE_LIMIT');
recoverySetLimit('ZYGY|PASSWORD_RECOVERY|GLOBAL',60);
checkR39(recoveryLimited(fn()=>recoveryReset($db,'r54_unknown',bin2hex(random_bytes(32)),$next,$next)), 'RECOVERY_GLOBAL_RATE_LIMIT');
foreach ([$c1,$c2,$cb,$cOld,$cNew] as $client) curl_close($client);
checkR39($checks===25,'RECOVERY_ASSERTION_CONTRACT');
echo "R54_RECOVERY_ASSERTIONS=PASS_{$checks}_TESTS\n";
echo "R54_RECOVERY_TENANT_ISOLATION=PASS\n";
echo "RECOVERY_KEYS_PRINTED=NO\n";
