<?php
require_once '/var/www/app/password_recovery_service.php';
function webRecoveryLogin(array $account): CurlHandle {
    $c=clientR39(); $f=requestR39($c,'/login.php');
    if ($f['status']!==200 || csrfR39($f['body'])===null) throw new RuntimeException('Login unavailable.');
    $r=requestR39($c,'/login.php',['username'=>$account['username'],'password'=>$account['password'],'csrf_token'=>csrfR39($f['body'])]);
    if ($r['status']!==303) throw new RuntimeException('Synthetic login failed.');
    return $c;
}
function webRecoveryApi(CurlHandle $c): int { return requestR39($c,'/api/search.php?q=R39H2C3')['status']; }
function webRecoveryKey(int $id): array|false {
    global $db;
    $q=$db->prepare('SELECT auth_version,key_hash FROM usuario_password_recuperacion WHERE user_id=?');
    $q->execute([$id]); return $q->fetch(PDO::FETCH_ASSOC);
}
function webRecoverySecret(array $response): string {
    if (preg_match('/<code id="recovery-key">([A-F0-9]{8}(?:-[A-F0-9]{8}){7})<\/code>/',$response['body'],$m)!==1) throw new RuntimeException('Secret absent.');
    return $m[1];
}
function webRecoveryVersion(int $id): int {
    global $db; $q=$db->prepare('SELECT auth_version FROM usuarios WHERE id=?');$q->execute([$id]);return (int)$q->fetchColumn();
}
$a=$accounts['a'];$b=$accounts['b'];$admin=$accounts['admin'];
checkR39($db->query('SELECT DATABASE()')->fetchColumn()==='agenda_r39_staging','RECOVERY_WEB_SYNTHETIC');
$anon=clientR39();$login=requestR39($anon,'/login.php');
checkR39($login['status']===200 && str_contains($login['body'],'href="/recuperar-contrasena.php"') && str_contains($login['body'],'/privacidad.php'),'RECOVERY_WEB_LOGIN_LINKS');
$form=requestR39($anon,'/recuperar-contrasena.php');$token=csrfR39($form['body']);
checkR39($form['status']===200 && $token!==null && stripos($form['headers'],'Cache-Control: no-store')!==false && stripos($form['headers'],'Content-Security-Policy:')!==false,'RECOVERY_WEB_PUBLIC_FORM_HEADERS');
checkR39(requestR39($anon,'/mi-cuenta.php')['status']===303,'RECOVERY_WEB_PRIVATE_GENERATION');
$c=webRecoveryLogin($a);$other=webRecoveryLogin($b);$adm=webRecoveryLogin($admin);
$av=webRecoveryVersion($a['id']);$bv=webRecoveryVersion($b['id']);
$p=requestR39($c,'/mi-cuenta.php');$csrf=csrfR39($p['body']);
checkR39($p['status']===200 && $csrf!==null && str_contains($p['body'],'value="recovery"') && !str_contains($p['body'],'id="recovery-key"'),'RECOVERY_WEB_USER_PANEL');
$ap=requestR39($adm,'/mi-cuenta.php');$at=csrfR39($ap['body']);
checkR39($ap['status']===200 && $at!==null && !str_contains($ap['body'],'value="recovery"'),'RECOVERY_WEB_ADMIN_PANEL_EXCLUDED');
$payload=['accion'=>'recovery','current_password'=>$a['password'],'confirm'=>'1'];
checkR39(requestR39($c,'/mi-cuenta.php',$payload)['status']===403 && webRecoveryKey($a['id'])===false,'RECOVERY_WEB_GENERATION_CSRF');
checkR39(requestR39($adm,'/mi-cuenta.php',['accion'=>'recovery','current_password'=>$admin['password'],'confirm'=>'1','csrf_token'=>$at])['status']===403 && webRecoveryKey($admin['id'])===false,'RECOVERY_WEB_ADMIN_POST_DENIED');
$payload['csrf_token']=$csrf;
checkR39(requestR39($c,'/mi-cuenta.php',$payload+['user_id'=>$b['id']])['status']===400 && webRecoveryKey($b['id'])===false,'RECOVERY_WEB_TARGET_INJECTION');
checkR39(requestR39($c,'/mi-cuenta.php',array_replace($payload,['confirm'=>'0']))['status']===400,'RECOVERY_WEB_ROTATION_CONFIRMATION');
checkR39(requestR39($c,'/mi-cuenta.php',array_replace($payload,['current_password'=>'wrong']))['status']===422 && webRecoveryKey($a['id'])===false,'RECOVERY_WEB_REAUTHENTICATION');
$first=requestR39($c,'/mi-cuenta.php',$payload);$key=webRecoverySecret($first);$saved=webRecoveryKey($a['id']);
checkR39($first['status']===200 && stripos($first['headers'],'Cache-Control: no-store')!==false && $saved!==false && hash_equals($saved['key_hash'],hash('sha256',strtolower(str_replace('-','',$key)))) && webRecoveryVersion($a['id'])===$av,'RECOVERY_WEB_GENERATION_HASH_ONLY');
$again=requestR39($c,'/mi-cuenta.php');
checkR39($again['status']===200 && !str_contains($again['body'],$key) && !str_contains($again['body'],'id="recovery-key"'),'RECOVERY_WEB_SECRET_NOT_REDISPLAYED');
checkR39(requestR39($c,'/mi-cuenta.php',$payload)['status']===403,'RECOVERY_WEB_OLD_CSRF_REJECTED');
$payload['csrf_token']=csrfR39($again['body']);$second=requestR39($c,'/mi-cuenta.php',$payload);$key2=webRecoverySecret($second);
checkR39($second['status']===200 && $key2!==$key && webRecoveryKey($a['id'])!==$saved,'RECOVERY_WEB_ROTATION');
checkR39(requestR39($c,'/recuperar-contrasena.php')['status']===303,'RECOVERY_WEB_AUTHENTICATED_REDIRECT');
$new=bin2hex(random_bytes(24));$reset=['username'=>$a['username'],'recovery_key'=>$key2,'new_password'=>$new,'confirm_password'=>$new];
checkR39(requestR39($anon,'/recuperar-contrasena.php',$reset)['status']===403,'RECOVERY_WEB_RESET_CSRF');
$reset['csrf_token']=$token;
checkR39(requestR39($anon,'/recuperar-contrasena.php',array_replace($reset,['recovery_key'=>[$key2]]))['status']===422 && webRecoveryVersion($a['id'])===$av,'RECOVERY_WEB_ARRAY_REJECTED');
$r=requestR39($anon,'/recuperar-contrasena.php',array_replace($reset,['recovery_key'=>$key]));
checkR39($r['status']===422 && !str_contains($r['body'],$key),'RECOVERY_WEB_OLD_KEY_DENIED');
checkR39(requestR39($anon,'/recuperar-contrasena.php',array_replace($reset,['username'=>$b['username']]))['status']===422 && webRecoveryVersion($b['id'])===$bv,'RECOVERY_WEB_CROSS_ACCOUNT_DENIED');
$r=requestR39($anon,'/recuperar-contrasena.php',$reset);
checkR39($r['status']===200 && str_contains($r['body'],'Acceso <span>recuperado.</span>') && !str_contains($r['body'],$key2) && !str_contains($r['body'],$new) && webRecoveryKey($a['id'])===false && webRecoveryVersion($a['id'])===$av+1,'RECOVERY_WEB_RESET_SUCCESS');
checkR39(webRecoveryApi($c)===401 && webRecoveryApi($other)===200 && taskExistsR39($a['task_id'],$a['id']) && taskExistsR39($b['task_id'],$b['id']),'RECOVERY_WEB_SESSION_AND_TENANT_ISOLATION');
$replay=clientR39();$rf=requestR39($replay,'/recuperar-contrasena.php');$reset['csrf_token']=csrfR39($rf['body']);
checkR39(requestR39($replay,'/recuperar-contrasena.php',$reset)['status']===422,'RECOVERY_WEB_REPLAY_DENIED');
$fresh=webRecoveryLogin(array_replace($a,['password'=>$new]));
checkR39(webRecoveryApi($fresh)===200,'RECOVERY_WEB_NEW_LOGIN');
foreach([$c,$other,$adm,$anon,$replay,$fresh] as $client) curl_close($client);
unset($key,$key2,$new,$reset,$payload,$first,$second,$r);
if ($checks!==24) throw new RuntimeException('Web assertion count mismatch.');
echo "R54_RECOVERY_WEB_ASSERTIONS=PASS_{$checks}_TESTS\n";
echo "RECOVERY_KEYS_PRINTED=NO\n";
