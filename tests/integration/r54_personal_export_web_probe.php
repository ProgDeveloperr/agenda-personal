<?php
require_once '/var/www/app/mfa_totp.php';
function exportWebLogin(array $account): array {
    $c=clientR39(); $form=requestR39($c,'/login.php'); $token=csrfR39($form['body']);
    if ($form['status']!==200 || $token===null) throw new RuntimeException('Login form unavailable.');
    $r=requestR39($c,'/login.php',['username'=>$account['username'],'password'=>$account['password'],'csrf_token'=>$token]);
    if ($r['status']!==303) throw new RuntimeException('Synthetic login failed.');
    return [$c,$r];
}
function exportWebDownload(array $r): bool {
    return $r['status']===200 && stripos($r['headers'],'Content-Type: application/json')!==false && preg_match('/Content-Disposition: attachment; filename="zygy-mis-datos-\d{4}-\d{2}-\d{2}\.json"/i',$r['headers'])===1;
}
function exportWebDenied(array $r,int $status): bool {
    return $r['status']===$status && stripos($r['headers'],'Content-Disposition:')===false && !str_contains($r['body'],'zygy.personal-data');
}
function exportWebToken(CurlHandle $c): string {
    $p=requestR39($c,'/mi-cuenta.php'); $t=csrfR39($p['body']);
    if ($p['status']!==200 || $t===null) throw new RuntimeException('Account form unavailable.');
    return $t;
}
function exportWebClearQuota(PDO $db,int $id): void {
    if ($db->query('SELECT DATABASE()')->fetchColumn()!=='agenda_r39_staging') throw new LogicException('Unsafe test database.');
    $q=$db->prepare('DELETE FROM registro_rate_limits WHERE bucket_hash=?');$q->execute([hash('sha256','ZYGY|ACCOUNT|REAUTH|'.$id)]);
}
function exportWebVersion(PDO $db,int $id): string {
    $q=$db->prepare('SELECT auth_version FROM usuarios WHERE id=?'); $q->execute([$id]); return (string)$q->fetchColumn();
}
checkR39($db->query('SELECT DATABASE()')->fetchColumn()==='agenda_r39_staging','EXPORT_WEB_SYNTHETIC');
$a=$accounts['a'];$b=$accounts['b'];$admin=$accounts['admin'];$route='/mi-cuenta.php';
$anon=clientR39();
checkR39(exportWebDenied(requestR39($anon,$route),303),'EXPORT_WEB_ANONYMOUS_GET');
checkR39(exportWebDenied(requestR39($anon,$route,['accion'=>'export']),303),'EXPORT_WEB_ANONYMOUS_POST');
[$c,$login]=exportWebLogin($a);[$other,$otherLogin]=exportWebLogin($b);[$adm,$adminLogin]=exportWebLogin($admin);
$av=exportWebVersion($db,91001);$bv=exportWebVersion($db,91002);
$p=requestR39($c,$route);$token=csrfR39($p['body']);$ot=exportWebToken($other);
checkR39($p['status']===200 && $token!==null && str_contains($p['body'],'value="export"') && str_contains($p['body'],'id="export-password"') && str_contains($p['body'],'value="recovery"') && str_contains($p['body'],'/privacidad.php'),'EXPORT_WEB_FORM_AND_EXISTING_FEATURES');
$payload=['accion'=>'export','csrf_token'=>$token,'current_password'=>$a['password']];
$r=requestR39($c,$route.'?accion=export');
checkR39($r['status']===200 && !exportWebDownload($r) && !str_contains($r['body'],'zygy.personal-data'),'EXPORT_WEB_GET_NO_DOWNLOAD');
checkR39(exportWebDenied(requestR39($c,$route,['accion'=>'export','current_password'=>$a['password']]),403),'EXPORT_WEB_CSRF_REQUIRED');
checkR39(exportWebDenied(requestR39($c,$route,array_replace($payload,['csrf_token'=>$ot])),403),'EXPORT_WEB_FOREIGN_CSRF');
checkR39(exportWebDenied(requestR39($c,$route,$payload+['user_id'=>91002]),400),'EXPORT_WEB_OWNER_INJECTION');
checkR39(exportWebDenied(requestR39($c,$route,$payload+['username'=>$b['username']]),400),'EXPORT_WEB_USERNAME_INJECTION');
checkR39(exportWebDenied(requestR39($c,$route,array_replace($payload,['current_password'=>[$a['password']]])),400),'EXPORT_WEB_ARRAY_DENIED');
checkR39(exportWebDenied(requestR39($c,$route.'?user_id=91002',$payload),400),'EXPORT_WEB_QUERY_INJECTION');
checkR39(exportWebDenied(requestR39($c,$route,array_replace($payload,['current_password'=>'wrong'])),422),'EXPORT_WEB_REAUTH_REQUIRED');
$r=requestR39($c,$route,$payload);$data=json_decode($r['body'],true,512,JSON_THROW_ON_ERROR);
checkR39(exportWebDownload($r) && $r['verify']===0 && stripos($r['headers'],'Cache-Control: no-store')!==false && stripos($r['headers'],'X-Content-Type-Options: nosniff')!==false && stripos($r['headers'],'Referrer-Policy: no-referrer')!==false,'EXPORT_WEB_ATTACHMENT_HEADERS');
checkR39($data['formato']==='zygy.personal-data' && $data['version']===1 && $data['perfil']['id']==='91001' && count($data['datos'])===12 && str_contains($r['body'],$a['marker']) && !str_contains($r['body'],$b['marker']),'EXPORT_WEB_OWN_DATA_ONLY');
checkR39(!str_contains($r['body'],$a['password']) && !str_contains($r['body'],'password_hash') && !str_contains($r['body'],'auth_version') && !str_contains($r['body'],'secret_cipher') && !str_contains($r['body'],'key_hash'),'EXPORT_WEB_NO_SECURITY_SECRETS');
$r2=requestR39($other,$route,['accion'=>'export','csrf_token'=>$ot,'current_password'=>$b['password']]);$d2=json_decode($r2['body'],true,512,JSON_THROW_ON_ERROR);
checkR39(exportWebDownload($r2) && $d2['perfil']['id']==='91002' && str_contains($r2['body'],$b['marker']) && !str_contains($r2['body'],$a['marker']),'EXPORT_WEB_OTHER_TENANT_INDEPENDENT');
checkR39(exportWebVersion($db,91001)===$av && exportWebVersion($db,91002)===$bv && taskExistsR39(93001,91001) && taskExistsR39(93002,91002),'EXPORT_WEB_NO_ACCOUNT_OR_TASK_MUTATION');
$db->exec("INSERT INTO tareas (user_id,titulo) SELECT 91001,'R54_EXPORT_WEB_LIMIT' FROM seq_1_to_9999");
$r=requestR39($c,$route,$payload);
checkR39(exportWebDenied($r,422) && str_contains($r['body'],'La exportación supera el límite') && !str_contains($r['body'],$a['marker']),'EXPORT_WEB_LIMIT_NO_PARTIAL_FILE');
$db->exec("DELETE FROM tareas WHERE user_id=91001 AND titulo='R54_EXPORT_WEB_LIMIT'");
exportWebClearQuota($db,91001);
checkR39(exportWebDownload(requestR39($c,$route,$payload)),'EXPORT_WEB_RETRY_AFTER_LIMIT');
$db->exec('UPDATE usuarios SET auth_version=auth_version+1 WHERE id=91001');
checkR39(exportWebDenied(requestR39($c,$route,$payload),303),'EXPORT_WEB_REVOKED_SESSION_DENIED');
[$fresh,$freshLogin]=exportWebLogin($a);$payload['csrf_token']=exportWebToken($fresh);
exportWebClearQuota($db,91001);
for($i=0;$i<8;$i++) {if(!exportWebDenied(requestR39($fresh,$route,array_replace($payload,['current_password'=>'wrong'])),422)) throw new RuntimeException('Quota fixture failed.');}
$r=requestR39($fresh,$route,$payload);
checkR39(exportWebDenied($r,429) && stripos($r['headers'],'Retry-After: 900')!==false,'EXPORT_WEB_SHARED_RATE_LIMIT');
$setup=static function(array $data) use($adm):array {
    $form=requestR39($adm,'/mfa-configurar.php');$t=csrfR39($form['body']);
    if($form['status']!==200 || $t===null) throw new RuntimeException('MFA form unavailable.');
    return requestR39($adm,'/mfa-configurar.php',$data+['csrf_token'=>$t]);
};
$ap=$admin['password'];$start=$setup(['action'=>'start','password'=>$ap]);
if($start['status']!==200 || preg_match('/<pre class="mfa-secret">([A-Z2-7]{32})<\/pre>/',$start['body'],$secret)!==1) throw new RuntimeException('MFA setup failed.');
$verify=$setup(['action'=>'verify','code'=>agendaTotpCode($secret[1],intdiv(time(),30))]);
if($verify['status']!==200 || preg_match('/<pre class="mfa-secret mfa-recovery">([^<]+)<\/pre>/',$verify['body'],$recovery)!==1) throw new RuntimeException('MFA verify failed.');
$activated=$setup(['action'=>'activate','saved'=>'1','password'=>$ap]);
checkR39($activated['status']===200 && str_contains($activated['body'],'MFA activado para tu cuenta ADMIN.'),'EXPORT_WEB_ADMIN_MFA_ACTIVATED');
[$pending,$pl]=exportWebLogin($admin);
checkR39(stripos($pl['headers'],'Location: /mfa-verificar.php')!==false && exportWebDenied(requestR39($pending,$route,['accion'=>'export','current_password'=>$ap]),303),'EXPORT_WEB_PENDING_MFA_DENIED');
$challenge=requestR39($pending,'/mfa-verificar.php');$codes=preg_split('/\s+/',trim($recovery[1]));
$accepted=requestR39($pending,'/mfa-verificar.php',['csrf_token'=>csrfR39($challenge['body']),'code'=>$codes[0]]);
if($accepted['status']!==303) throw new RuntimeException('MFA challenge failed.');
$at=exportWebToken($pending);$r=requestR39($pending,$route,['accion'=>'export','csrf_token'=>$at,'current_password'=>$ap]);$ad=json_decode($r['body'],true,512,JSON_THROW_ON_ERROR);
checkR39(exportWebDownload($r) && $ad['perfil']['id']==='91003' && (int)$ad['datos']['mfa_estado'][0]['habilitado']===1 && !str_contains($r['body'],$a['marker']) && !str_contains($r['body'],$b['marker']) && !str_contains($r['body'],$secret[1]) && !str_contains($r['body'],$codes[0]),'EXPORT_WEB_VERIFIED_ADMIN_OWN_DATA');
foreach([$anon,$c,$other,$adm,$fresh,$pending] as $client) curl_close($client);
if ($checks!==24) throw new RuntimeException('Web assertion count mismatch: '.$checks);
echo "R54_PERSONAL_EXPORT_WEB_ASSERTIONS=PASS_{$checks}_TESTS\nPERSONAL_EXPORT_CONTENT_PRINTED=NO\n";
