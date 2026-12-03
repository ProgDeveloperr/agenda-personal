<?php

require_once '/var/www/app/legal_documents.php';
checkR39($db->query('SELECT DATABASE()')->fetchColumn() === 'agenda_r39_staging', 'LEGAL_SYNTHETIC_DB');
$docs = legalDocuments();
$revision = legalRevision($docs);
$c = clientR39();
$t = requestR39($c, '/terminos.php');
$p = requestR39($c, '/privacidad.php');
checkR39($t['status'] === 200 && $p['status'] === 200
    && str_contains($t['body'], 'Joaquín González García') && str_contains($p['body'], 'progdevelopertiendaonline@gmail.com') && !str_contains($t['body'], 'BORRADOR PARA REVISIÓN') && !str_contains($p['body'], 'BORRADOR PARA REVISIÓN'), 'LEGAL_RELEASE_PAGES');
checkR39($docs['terminos']['sha256'] === hash_file('sha256', '/var/www/app/legal/terminos.txt')
    && $docs['privacidad']['sha256'] === hash_file('sha256', '/var/www/app/legal/privacidad.txt'), 'LEGAL_EXACT_DOCUMENT_HASHES');
$form = requestR39($c, '/registro.php');
$token = csrfR39($form['body']);
checkR39($form['status'] === 200 && $token !== null && str_contains($form['body'], 'name="legal_terms"')
    && str_contains($form['body'], 'name="legal_privacy"') && str_contains($form['body'], $revision), 'LEGAL_FORM_CONTRACT');
function legalInviteR54(): string {
    global $db;
    $token = bin2hex(random_bytes(32));
    $q = $db->prepare('INSERT INTO invitaciones_registro (token_hash,creado_por_user_id,vence_at) VALUES (?,91003,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 HOUR))');
    $q->execute([hash('sha256', $token)]);
    return $token;
}
function legalUnusedR54(string $invite, string $username): bool {
    global $db;
    $q = $db->prepare('SELECT COUNT(*) FROM invitaciones_registro WHERE token_hash=? AND utilizado_at IS NULL AND utilizado_por_user_id IS NULL');
    $q->execute([hash('sha256', $invite)]);
    $unused = (int)$q->fetchColumn() === 1;
    $q = $db->prepare('SELECT COUNT(*) FROM usuarios WHERE username=?');
    $q->execute([$username]);
    return $unused && (int)$q->fetchColumn() === 0;
}
$invite = legalInviteR54();
$password = bin2hex(random_bytes(16));
$data = ['nombre'=>'Synthetic legal account','username'=>'r54_legal_test','password'=>$password,
    'password_confirm'=>$password,'invitacion'=>$invite,'csrf_token'=>$token];
$accept = ['legal_terms'=>'1','legal_privacy'=>'1','legal_revision'=>$revision];
$badCsrf = $data + $accept;
unset($badCsrf['csrf_token']);
checkR39(requestR39($c, '/registro.php', $badCsrf)['status'] === 403, 'LEGAL_CSRF_REQUIRED');
foreach ([
    'LEGAL_BOTH_MISSING' => [],
    'LEGAL_TERMS_ONLY' => ['legal_terms'=>'1','legal_revision'=>$revision],
    'LEGAL_PRIVACY_ONLY' => ['legal_privacy'=>'1','legal_revision'=>$revision],
    'LEGAL_FORGED_REVISION' => ['legal_terms'=>'1','legal_privacy'=>'1','legal_revision'=>str_repeat('0',64)],
    'LEGAL_ARRAY_REJECTED' => ['legal_terms'=>['1'],'legal_privacy'=>'1','legal_revision'=>$revision],
] as $label => $fields) {
    checkR39(requestR39($c, '/registro.php', $data + $fields)['status'] === 422, $label);
}
checkR39(legalUnusedR54($invite, $data['username'])
    && (int)$db->query('SELECT COUNT(*) FROM usuario_aceptaciones_legales')->fetchColumn() === 0, 'LEGAL_REJECTIONS_NO_ACCOUNT_OR_ACCEPTANCE');
$ok = requestR39($c, '/registro.php', $data + $accept);
checkR39($ok['status'] === 303 && stripos($ok['headers'], 'Location: /registro.php') !== false, 'LEGAL_REGISTRATION_ACCEPTED');
$q = $db->prepare('SELECT a.* FROM usuario_aceptaciones_legales a JOIN usuarios u ON u.id=a.user_id JOIN preferencias_usuario p ON p.user_id=u.id JOIN invitaciones_registro i ON i.utilizado_por_user_id=u.id WHERE u.username=? AND i.token_hash=? AND i.utilizado_at IS NOT NULL');
$q->execute([$data['username'], hash('sha256',$invite)]);
$row = $q->fetch(PDO::FETCH_ASSOC);
checkR39(is_array($row) && $row['terminos_version'] === $docs['terminos']['version']
    && $row['privacidad_version'] === $docs['privacidad']['version']
    && $row['terminos_sha256'] === $docs['terminos']['sha256'] && $row['privacidad_sha256'] === $docs['privacidad']['sha256']
    && (int)$row['adulto_declarado'] === 1 && $row['aceptado_at_utc'] !== '', 'LEGAL_ATOMIC_EVIDENCE_PERSISTED');
$replay = clientR39();
$replayForm = requestR39($replay, '/registro.php');
$replayData = array_replace($data, ['username'=>'r54_legal_replay','csrf_token'=>csrfR39($replayForm['body'])]);
checkR39(requestR39($replay, '/registro.php', $replayData + $accept)['status'] === 422
    && (int)$db->query("SELECT COUNT(*) FROM usuarios WHERE username='r54_legal_replay'")->fetchColumn() === 0, 'LEGAL_INVITATION_REPLAY_DENIED');
$failClient = clientR39();
$failForm = requestR39($failClient, '/registro.php');
$failInvite = legalInviteR54();
$fail = array_replace($data, ['username'=>'r54_legal_failure','invitacion'=>$failInvite,'csrf_token'=>csrfR39($failForm['body'])]);
$failure = requestR39($failClient, '/registro.php', $fail + $accept);
checkR39($failure['status'] === 422 && legalUnusedR54($failInvite, $fail['username'])
    && (int)$db->query('SELECT COUNT(*) FROM usuario_aceptaciones_legales')->fetchColumn() === 1, 'LEGAL_EVIDENCE_FAILURE_ROLLS_BACK_ACCOUNT_AND_INVITE');
checkR39((int)$db->query('SELECT COUNT(*) FROM usuario_aceptaciones_legales WHERE user_id IN (91001,91002,91003)')->fetchColumn() === 0, 'LEGAL_NO_RETROACTIVE_ACCEPTANCE');
$login = clientR39();
$loginForm = requestR39($login, '/login.php');
$result = requestR39($login, '/login.php', ['username'=>$data['username'],'password'=>$password,'csrf_token'=>csrfR39($loginForm['body'])]);
checkR39($result['status'] === 303 && requestR39($login,'/api/search.php?q=R39H2C3')['status'] === 200, 'LEGAL_CREATED_ACCOUNT_CAN_LOGIN');
checkR39(taskExistsR39($accounts['a']['task_id'], $accounts['a']['id']) && taskExistsR39($accounts['b']['task_id'], $accounts['b']['id']), 'LEGAL_OTHER_TENANTS_PRESERVED');
$loginView = requestR39(clientR39(), '/login.php');
checkR39($loginView['status'] === 200 && str_contains($loginView['body'], 'href="/privacidad.php"') && str_contains($loginView['body'], 'href="/terminos.php"'), 'LEGAL_LOGIN_LINKS');
$accountView = requestR39($login, '/mi-cuenta.php');
checkR39($accountView['status'] === 200 && str_contains($accountView['body'], 'href="/privacidad.php"') && str_contains($accountView['body'], 'href="/terminos.php"'), 'LEGAL_ACCOUNT_LINKS');
if ($checks !== 20) throw new RuntimeException('LEGAL_ASSERTION_COUNT_MISMATCH');
echo "R54_LEGAL_ASSERTIONS=PASS_20_TESTS\n";
echo "R54_LEGAL_REGISTRATION=PASS\n";
