<?php
require_once '/var/www/app/account_service.php';
require_once '/var/www/app/mfa_totp.php';

function acctLogin(string $label, ?string $password=null): array {
    global $accounts;
    $client=clientR39();
    $form=requestR39($client, '/login.php');
    $csrf=csrfR39($form['body']);
    if ($form['status']!==200 || $csrf===null) throw new RuntimeException('LOGIN_FORM_FAILED');
    $result=requestR39($client, '/login.php', ['username'=>$accounts[$label]['username'], 'password'=>$password ?? $accounts[$label]['password'], 'csrf_token'=>$csrf]);
    return [$client,$result];
}
function acctState(int $id): array {
    global $db;
    $q=$db->prepare('SELECT id,username,nombre,rol,activo,password_hash,auth_version FROM usuarios WHERE id=?');
    $q->execute([$id]);
    return $q->fetch(PDO::FETCH_ASSOC);
}
function acctPost(CurlHandle $client,string $csrf,array $data): array {
    return requestR39($client,'/mi-cuenta.php',$data+['csrf_token'=>$csrf]);
}
function acctAuthorized(CurlHandle $client): bool {
    return requestR39($client,'/api/search.php?q=R39H2C3')['status']===200;
}
$route='/mi-cuenta.php';
$id=(int)$accounts['a']['id'];
$bid=(int)$accounts['b']['id'];
$aid=(int)$accounts['admin']['id'];
$initial=acctState($id);
$other=acctState($bid);
$adminInitial=acctState($aid);
$anon=clientR39();
checkR39(requestR39($anon,$route)['status']===303 && requestR39($anon,$route,['accion'=>'profile','nombre'=>'No'])['status']===303,'ACCOUNT_ANONYMOUS_DENIED');
[$a,$la]=acctLogin('a');
[$second,$ls]=acctLogin('a');
[$b,$lb]=acctLogin('b');
[$admin,$lad]=acctLogin('admin');
checkR39($la['status']===303 && $ls['status']===303 && $lb['status']===303 && $lad['status']===303,'ACCOUNT_INDEPENDENT_SESSIONS');
$view=requestR39($a,$route);
$bview=requestR39($b,$route);
$csrf=csrfR39($view['body']);
$bc=csrfR39($bview['body']);
checkR39($view['status']===200 && $bview['status']===200 && $csrf!==null && $bc!==null && $csrf!==$bc && !str_contains($view['body'],$initial['password_hash']),'ACCOUNT_PRIVATE_VIEW');
checkR39(stripos($view['headers'],'Cache-Control: no-store')!==false && stripos($view['headers'],'Content-Security-Policy:')!==false && str_contains($view['headers'],"manifest-src 'self'") && stripos($view['headers'],'X-Frame-Options: DENY')!==false,'ACCOUNT_SECURITY_HEADERS');
checkR39(str_contains(requestR39($a,'/')['body'],'href="/mi-cuenta.php"'),'ACCOUNT_MENU_LINK');
$profile=['accion'=>'profile','nombre'=>'R54 <script>account</script>'];
checkR39(requestR39($a,$route,$profile)['status']===403 && acctState($id)===$initial,'ACCOUNT_MISSING_CSRF');
checkR39(acctPost($a,$bc,$profile)['status']===403 && acctState($id)===$initial,'ACCOUNT_FOREIGN_CSRF');
checkR39(acctPost($a,$csrf,$profile+['user_id'=>(string)$bid])['status']===400 && acctState($bid)===$other && acctState($id)===$initial,'ACCOUNT_TARGET_INJECTION_DENIED');
checkR39(acctPost($a,$csrf,['accion'=>'profile','nombre'=>''])['status']===422 && acctState($id)===$initial,'ACCOUNT_INVALID_NAME_DENIED');
$changed=acctPost($a,$csrf,$profile);
$afterProfile=acctState($id);
$expected=$initial;
$expected['nombre']=$profile['nombre'];
checkR39($changed['status']===303 && $afterProfile===$expected && acctState($bid)===$other,'ACCOUNT_PROFILE_ONLY_OWN_NAME');
$view=requestR39($a,$route);
checkR39(str_contains($view['body'],'&lt;script&gt;account&lt;/script&gt;') && !str_contains($view['body'],'<script>account</script>') && str_contains($view['body'],'Perfil actualizado correctamente.'),'ACCOUNT_PROFILE_ESCAPED_AND_FLASH');
$new='R54-test-'.bin2hex(random_bytes(16));
$current=$accounts['a']['password'];
$pw=['accion'=>'password','current_password'=>$current,'new_password'=>$new,'confirm_password'=>$new];
checkR39(acctPost($a,$csrf,array_replace($pw,['current_password'=>'wrong']))['status']===422 && acctState($id)===$afterProfile,'ACCOUNT_WRONG_PASSWORD_PRESERVED');
checkR39(acctPost($a,$csrf,array_replace($pw,['confirm_password'=>'different']))['status']===422 && acctState($id)===$afterProfile,'ACCOUNT_PASSWORD_CONFIRMATION');
checkR39(acctPost($a,$csrf,array_replace($pw,['new_password'=>'short','confirm_password'=>'short']))['status']===422 && acctState($id)===$afterProfile,'ACCOUNT_PASSWORD_POLICY');
$result=acctPost($a,$csrf,$pw);
$afterPassword=acctState($id);
checkR39($result['status']===303 && stripos($result['headers'],'Location: /login.php')!==false && password_verify($new,$afterPassword['password_hash']) && !password_verify($current,$afterPassword['password_hash']) && (int)$afterPassword['auth_version']===(int)$afterProfile['auth_version']+1,'ACCOUNT_PASSWORD_ROTATION');
checkR39(!acctAuthorized($a) && !acctAuthorized($second) && acctAuthorized($b) && acctAuthorized($admin),'ACCOUNT_PASSWORD_REVOKES_ONLY_OWN_SESSIONS');
[$old,$lo]=acctLogin('a',$current);
[$fresh,$lf]=acctLogin('a',$new);
[$fresh2,$lf2]=acctLogin('a',$new);
checkR39($lo['status']===200 && !acctAuthorized($old) && $lf['status']===303 && $lf2['status']===303 && acctAuthorized($fresh) && acctAuthorized($fresh2),'ACCOUNT_OLD_PASSWORD_DENIED_NEW_ACCEPTED');
$fc=csrfR39(requestR39($fresh,$route)['body']);
$revoke=['accion'=>'revoke','current_password'=>$new,'confirm'=>'1'];
checkR39($fc!==null && acctPost($fresh,$fc,array_replace($revoke,['confirm'=>'0']))['status']===400 && acctState($id)===$afterPassword,'ACCOUNT_REVOKE_CONFIRMATION');
checkR39(acctPost($fresh,$fc,array_replace($revoke,['current_password'=>'wrong']))['status']===422 && acctState($id)===$afterPassword,'ACCOUNT_REVOKE_REAUTHENTICATION');
$result=acctPost($fresh,$fc,$revoke);
$afterRevoke=acctState($id);
$expected=$afterPassword;
$expected['auth_version']=$afterRevoke['auth_version'];
checkR39($result['status']===303 && $afterRevoke===$expected && (int)$afterRevoke['auth_version']===(int)$afterPassword['auth_version']+1,'ACCOUNT_REVOKE_VERSION_ONLY');
checkR39(!acctAuthorized($fresh) && !acctAuthorized($fresh2) && acctAuthorized($b) && acctAuthorized($admin),'ACCOUNT_ALL_SESSIONS_REVOKED');
[$again,$lg]=acctLogin('a',$new);
checkR39($lg['status']===303 && acctAuthorized($again) && acctState($bid)===$other && acctState($aid)===$adminInitial && taskExistsR39($accounts['a']['task_id'],$id) && taskExistsR39($accounts['b']['task_id'],$bid),'ACCOUNT_OTHER_DATA_AND_FRESH_LOGIN');
$stale=false;
try { accountMutate($db,$id,(string)$afterPassword['auth_version'],'profile','Stale'); } catch (DomainException) { $stale=true; }
checkR39($stale && acctState($id)===$afterRevoke && !$db->inTransaction(),'ACCOUNT_STALE_VERSION_DENIED');
// Separate account bucket: eight attempts in one fixed window, then denied.
$all=true;
for ($i=0;$i<8;$i++) $all=accountReserveAttempt($db,$bid) && $all;
checkR39($all && !accountReserveAttempt($db,$bid) && acctAuthorized($b),'ACCOUNT_PERSISTENT_REAUTH_LIMIT');
// Exercise the existing real MFA setup and prove pending MFA cannot access the new route.
$setup=static function(array $data) use($admin):array {
    $form=requestR39($admin,'/mfa-configurar.php');
    $token=csrfR39($form['body']);
    if ($form['status']!==200 || $token===null) throw new RuntimeException('MFA_SETUP_FAILED');
    return requestR39($admin,'/mfa-configurar.php',$data+['csrf_token'=>$token]);
};
$ap=$accounts['admin']['password'];
$start=$setup(['action'=>'start','password'=>$ap]);
checkR39($start['status']===200 && preg_match('/<pre class="mfa-secret">([A-Z2-7]{32})<\/pre>/',$start['body'],$secret)===1,'ACCOUNT_MFA_SETUP');
$verify=$setup(['action'=>'verify','code'=>agendaTotpCode($secret[1],intdiv(time(),30))]);
checkR39($verify['status']===200 && preg_match('/<pre class="mfa-secret mfa-recovery">([^<]+)<\/pre>/',$verify['body'],$recovery)===1,'ACCOUNT_MFA_VERIFICATION');
$activated=$setup(['action'=>'activate','saved'=>'1','password'=>$ap]);
checkR39($activated['status']===200 && str_contains($activated['body'],'MFA activado para tu cuenta ADMIN.'),'ACCOUNT_MFA_ACTIVATED');
[$pending,$lp]=acctLogin('admin');
checkR39(stripos($lp['headers'],'Location: /mfa-verificar.php')!==false && requestR39($pending,$route)['status']===303 && requestR39($pending,$route,['accion'=>'revoke'])['status']===303,'ACCOUNT_PENDING_MFA_DENIED');
$challenge=requestR39($pending,'/mfa-verificar.php');
$codes=preg_split('/\s+/',trim($recovery[1]));
$accepted=requestR39($pending,'/mfa-verificar.php',['csrf_token'=>csrfR39($challenge['body']),'code'=>$codes[0]]);
checkR39($accepted['status']===303 && requestR39($pending,$route)['status']===200,'ACCOUNT_VERIFIED_MFA_ALLOWED');
$ac=csrfR39(requestR39($pending,$route)['body']);
$beforeAdmin=acctState($aid);
$adminNew='R54-test-'.bin2hex(random_bytes(16));
$changedAdmin=acctPost($pending,$ac,['accion'=>'password','current_password'=>$ap,'new_password'=>$adminNew,'confirm_password'=>$adminNew]);
$afterAdmin=acctState($aid);
[$adminAgain,$lag]=acctLogin('admin',$adminNew);
checkR39($changedAdmin['status']===303 && (int)$afterAdmin['auth_version']===(int)$beforeAdmin['auth_version']+1 && password_verify($adminNew,$afterAdmin['password_hash']) && !acctAuthorized($pending) && stripos($lag['headers'],'Location: /mfa-verificar.php')!==false && requestR39($adminAgain,$route)['status']===303 && acctAuthorized($b),'ACCOUNT_ADMIN_PASSWORD_PRESERVES_MFA');
if ($checks!==30) throw new RuntimeException('ACCOUNT_ASSERTION_COUNT_MISMATCH: '.$checks);
echo "R54_ACCOUNT_ASSERTIONS=PASS_30_TESTS\n";
echo "R54_ACCOUNT_TENANT_ISOLATION=PASS\n";
