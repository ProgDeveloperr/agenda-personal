<?php
require_once '/var/www/app/personal_export_service.php';

function exportVersion(PDO $pdo, int $id): string {
    $q=$pdo->prepare('SELECT auth_version FROM usuarios WHERE id=?');
    $q->execute([$id]);
    return (string)$q->fetchColumn();
}
function exportDenied(callable $fn): bool {
    try { $fn(); return false; } catch (DomainException) { return true; }
}
function exportFind(array $rows, string $id): array {
    foreach ($rows as $row) if (($row['id'] ?? null) === $id) return $row;
    throw new RuntimeException('Missing synthetic row');
}
function exportKeysSafe(mixed $value): bool {
    if (!is_array($value)) return true;
    $forbidden=['password_hash','auth_version','key_hash','token_hash','code_hash','secret_nonce','secret_cipher','bucket_hash','clave_hash','clave_unica','actor_user_id','target_user_id','creado_por_user_id','revocada_por_user_id','version_before','version_after','failed_count','last_used_step','blocked_until'];
    foreach ($value as $k=>$v) {
        if (in_array($k,$forbidden,true) || !exportKeysSafe($v)) return false;
    }
    return true;
}
checkR39($db->query('SELECT DATABASE()')->fetchColumn()==='agenda_r39_staging', 'EXPORT_SYNTHETIC_DB');
$a=$accounts['a']; $b=$accounts['b']; $admin=$accounts['admin'];
$av=exportVersion($db,91001); $bv=exportVersion($db,91002); $mv=exportVersion($db,91003);
$secret=hash('sha256','synthetic-export-key-never-return');
$db->exec("INSERT INTO preferencias_usuario (user_id,fecha_nacimiento,horizonte_vida_anios) VALUES (91001,'2000-01-01',85),(91002,'2001-01-01',90)");
$db->exec("INSERT INTO calendario_vida (user_id,indice_mes,nivel,nota) VALUES (91001,1,1,'EXPORT_A_LIFE'),(91002,1,2,'EXPORT_B_LIFE')");
$db->exec("INSERT INTO eventos_academicos (id,user_id,materia_id,titulo,tipo,fecha) VALUES (94001,91001,92001,'EXPORT_A_EVENT','TP','2026-12-10'),(94002,91002,92002,'EXPORT_B_EVENT','TP','2026-12-10'),(94003,91001,92002,'EXPORT_A_BAD_LINK','TP','2026-12-10')");
$db->exec("INSERT INTO series_tareas (id,user_id,materia_id,evento_id,titulo,prioridad,frecuencia,intervalo,fecha_inicio,activa) VALUES (95001,91001,92001,94001,'EXPORT_A_SERIES','MEDIA','DIARIA',1,'2026-12-01',1),(95002,91002,92002,94002,'EXPORT_B_SERIES','MEDIA','DIARIA',1,'2026-12-01',1),(95003,91001,92002,94002,'EXPORT_A_BAD_SERIES','MEDIA','DIARIA',1,'2026-12-01',1)");
$db->exec("UPDATE tareas SET evento_id=94001,serie_id=95001,fecha_ocurrencia='2026-12-01' WHERE id=93001");
$db->exec("UPDATE tareas SET materia_id=92002,evento_id=94002,serie_id=95002,fecha_ocurrencia='2026-12-03' WHERE id=93011");
$db->exec("INSERT INTO notificaciones (id,user_id,origen,evento_id,tarea_id,tipo,clave_unica,titulo,mensaje,fecha_objetivo) VALUES (96001,91001,'EVENTO',94001,NULL,'TEST','export-a-1','EXPORT_A_NOTICE','A','2026-12-10'),(96002,91002,'EVENTO',94002,NULL,'TEST','export-b-1','EXPORT_B_NOTICE','B','2026-12-10'),(96003,91001,'EVENTO',94002,NULL,'TEST','export-a-2','EXPORT_A_BAD_NOTICE','A','2026-12-10')");
$q=$db->prepare("INSERT INTO usuario_aceptaciones_legales (user_id,terminos_version,terminos_sha256,privacidad_version,privacidad_sha256,adulto_declarado,aceptado_at_utc) VALUES (?, ?, ?, ?, ?,1,UTC_TIMESTAMP(6))");
$q->execute([91001,'test-a',str_repeat('a',64),'test-a',str_repeat('b',64)]);
$q->execute([91002,'test-b',str_repeat('c',64),'test-b',str_repeat('d',64)]);
$q=$db->prepare("INSERT INTO invitaciones_registro (token_hash,creado_por_user_id,utilizado_por_user_id,vence_at,utilizado_at) VALUES (?,91003,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 HOUR),UTC_TIMESTAMP())");
$q->execute([$secret,91001]); $q->execute([hash('sha256',$secret),91002]);
$db->exec("INSERT INTO admin_user_audit (actor_user_id,target_user_id,action_name,active_before,active_after,version_before,version_after,created_at_utc) VALUES (91003,91001,'revoke',1,1,1,2,UTC_TIMESTAMP(6))");
$q=$db->prepare('INSERT INTO usuario_password_recuperacion (user_id,auth_version,key_hash,created_at_utc) VALUES (91001,?,?,UTC_TIMESTAMP(6))');
$q->execute([$av,$secret]);
$db->exec("INSERT INTO usuario_mfa (user_id,secret_nonce,secret_cipher,enabled_at,last_used_step) VALUES (91003,UNHEX(REPEAT('12',24)),UNHEX(REPEAT('34',48)),UTC_TIMESTAMP(),100)");
$q=$db->prepare('INSERT INTO usuario_mfa_recuperacion (user_id,code_hash) VALUES (91003,?)'); $q->execute([$secret]);
checkR39(exportDenied(fn()=>personalExportCreate($db,91001,$av,'wrong')), 'EXPORT_REAUTH_REQUIRED');
checkR39(exportDenied(fn()=>personalExportCreate($db,91001,'99999999',$a['password'])), 'EXPORT_STALE_VERSION_DENIED');
checkR39(exportDenied(fn()=>personalExportCreate($db,91002,$bv,$a['password'])), 'EXPORT_OTHER_PASSWORD_DENIED');
$raw=personalExportCreate($db,91001,$av,$a['password']);
$x=json_decode($raw,true,512,JSON_THROW_ON_ERROR); $d=$x['datos'];
checkR39($x['formato']==='zygy.personal-data' && $x['version']===1 && $x['perfil']['id']==='91001' && $x['perfil']['username']===$a['username'], 'EXPORT_VERSIONED_OWN_PROFILE');
checkR39(count($d)===12 && array_keys($d)===array_keys(personalExportQueries()), 'EXPORT_ALL_SECTIONS_PRESENT');
checkR39(count($d['preferencias'])===1 && $d['preferencias'][0]['fecha_nacimiento']==='2000-01-01' && count($d['calendario_vida'])===1 && $d['calendario_vida'][0]['nota']==='EXPORT_A_LIFE', 'EXPORT_PREFERENCES_LIFE');
checkR39(count($d['materias'])===1 && $d['materias'][0]['id']==='92001' && count($d['eventos_academicos'])===2 && exportFind($d['eventos_academicos'],'94001')['materia_id']==='92001', 'EXPORT_SUBJECTS_EVENTS');
checkR39(count($d['series_tareas'])===2 && exportFind($d['series_tareas'],'95001')['evento_id']==='94001' && exportFind($d['tareas'],'93001')['serie_id']==='95001', 'EXPORT_TASK_RELATIONS');
checkR39(exportFind($d['eventos_academicos'],'94003')['materia_id']===null && exportFind($d['series_tareas'],'95003')['materia_id']===null && exportFind($d['series_tareas'],'95003')['evento_id']===null, 'EXPORT_FOREIGN_EVENT_SERIES_LINKS_REDACTED');
$bad=exportFind($d['tareas'],'93011');
checkR39($bad['materia_id']===null && $bad['evento_id']===null && $bad['serie_id']===null && exportFind($d['notificaciones'],'96003')['evento_id']===null, 'EXPORT_FOREIGN_TASK_NOTICE_LINKS_REDACTED');
checkR39(count($d['notificaciones'])===2 && exportFind($d['notificaciones'],'96001')['evento_id']==='94001', 'EXPORT_OWN_NOTIFICATIONS');
checkR39(count($d['aceptaciones_legales'])===1 && $d['aceptaciones_legales'][0]['terminos_sha256']===str_repeat('a',64) && $d['aceptaciones_legales'][0]['terminos_version']==='test-a', 'EXPORT_OWN_LEGAL_EVIDENCE');
checkR39(count($d['registro_por_invitacion'])===1 && array_keys($d['registro_por_invitacion'][0])===['utilizado_at'] && count($d['acciones_administrativas_sobre_mi_cuenta'])===1 && $d['acciones_administrativas_sobre_mi_cuenta'][0]['action_name']==='revoke', 'EXPORT_REDACTED_INVITATION_AUDIT');
checkR39(count($d['recuperacion_estado'])===1 && (int)$d['recuperacion_estado'][0]['disponible']===1 && $d['mfa_estado']===[], 'EXPORT_RECOVERY_METADATA_ONLY');
checkR39(exportKeysSafe($x) && !str_contains($raw,$secret) && !str_contains($raw,$a['password']) && !str_contains($raw,$b['marker']) && !str_contains($raw,'EXPORT_B_'), 'EXPORT_NO_SECRETS_OR_FOREIGN_CONTENT');
$other=personalExportCreate($db,91002,$bv,$b['password']);
checkR39(str_contains($other,$b['marker']) && !str_contains($other,$a['marker']) && !str_contains($other,'EXPORT_A_'), 'EXPORT_OTHER_TENANT_INDEPENDENT');
$administrator=json_decode(personalExportCreate($db,91003,$mv,$admin['password']),true,512,JSON_THROW_ON_ERROR);
checkR39($administrator['perfil']['id']==='91003' && (int)$administrator['datos']['mfa_estado'][0]['habilitado']===1 && $administrator['datos']['acciones_administrativas_sobre_mi_cuenta']===[] && $administrator['datos']['registro_por_invitacion']===[] && exportKeysSafe($administrator), 'EXPORT_ADMIN_OWN_DATA_ONLY');
checkR39(exportVersion($db,91001)===$av && exportVersion($db,91002)===$bv && taskExistsR39(93001,91001) && taskExistsR39(93002,91002) && !$db->inTransaction(), 'EXPORT_NO_ACCOUNT_OR_TASK_MUTATION');
$buf='abc'; $bounded=false;
try { personalExportAppend($buf,'de',4); } catch (PersonalExportLimitException) { $bounded=true; }
checkR39($bounded && $buf==='abc', 'EXPORT_SIZE_LIMIT_FAILS_CLOSED');
$db->exec("UPDATE usuarios SET activo=0 WHERE id=91001");
checkR39(exportDenied(fn()=>personalExportCreate($db,91001,exportVersion($db,91001),$a['password'])), 'EXPORT_SUSPENDED_ACCOUNT_DENIED');
$q=$db->prepare('INSERT INTO registro_rate_limits (bucket_hash,ventana_slot,intentos) VALUES (?,?,8) ON DUPLICATE KEY UPDATE ventana_slot=VALUES(ventana_slot),intentos=8');
$q->execute([hash('sha256','ZYGY|ACCOUNT|REAUTH|91002'),intdiv(time(),900)]);
$limited=false;
try { personalExportCreate($db,91002,$bv,$b['password']); } catch (AccountRateLimitException) { $limited=true; }
checkR39($limited && !$db->inTransaction(), 'EXPORT_SHARED_REAUTH_LIMIT');
if ($checks!==22) throw new RuntimeException('Export assertion count mismatch: '.$checks);
echo "R54_PERSONAL_EXPORT_ASSERTIONS=PASS_{$checks}_TESTS\n";
echo "R54_PERSONAL_EXPORT_TENANT_ISOLATION=PASS\n";
echo "PERSONAL_EXPORT_CONTENT_PRINTED=NO\n";
