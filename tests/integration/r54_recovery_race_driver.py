#!/usr/bin/env python3
import json
import os
from pathlib import Path
import re
import secrets
import select
import subprocess
import sys
import tempfile
import time

ROOT = Path(__file__).resolve().parents[2]
if len(sys.argv) != 4 or ROOT != Path('/home/joaquin/repos/agenda-personal'):
    raise RuntimeError('Invalid laboratory invocation')
cid, config, image = sys.argv[1:]
if not re.fullmatch(r'[a-f0-9]{64}', cid) or not re.fullmatch(r'sha256:[a-f0-9]{64}', image):
    raise RuntimeError('Invalid laboratory identifiers')
config = Path(config)
if not config.is_file() or config.is_symlink() or not re.fullmatch(r'/tmp/r39-phpdb\.[A-Za-z0-9]+/agenda\.env',str(config)):
    raise RuntimeError('Invalid temporary config')
if config.stat().st_mode & 0o777 != 0o600:
    raise RuntimeError('Unsafe temporary config mode')
settings = dict(line.split('=',1) for line in config.read_text().splitlines() if '=' in line)
if (settings.get('DB_NAME'),settings.get('DB_HOST'),settings.get('DB_USER')) != ('agenda_r39_staging','127.0.0.1','r39_test_app'):
    raise RuntimeError('Unsafe temporary config')
del settings
D = ['sudo','-n','docker']
meta = json.loads(subprocess.check_output(D+['inspect',cid],text=True))[0]
host = meta['HostConfig']
if not (meta['Name'].startswith('/r39-phpdb-') and meta['State']['Running']
        and (meta['Config']['Labels'] or {}).get('jgg3360.r39') == 'php-db-integration'
        and host['NetworkMode']=='none' and '/var/lib/mysql' in (host.get('Tmpfs') or {})
        and not any(m['Type'] in ('bind','volume') for m in meta.get('Mounts',[]))):
    raise RuntimeError('Unsafe database container')
DB = 'agenda_r39_staging'
SQL = D+['exec','-i',cid,'mariadb','--no-defaults','--skip-ssl','--protocol=socket','-uroot','--batch','--skip-column-names',DB]
checks=0
names=[]
workers=[]
label=secrets.token_hex(8)

def check(ok, name):
    global checks
    if not ok: raise RuntimeError('FAIL: '+name)
    checks+=1
    print('PASS: '+name,flush=True)

def query(statement):
    return subprocess.check_output(SQL+['-e',statement],text=True,timeout=20).strip()

def row(uid):
    return query(f'SELECT id,username,rol,activo,auth_version,password_hash FROM usuarios WHERE id={uid}').split('\t')

def keys():
    return query('SELECT user_id,auth_version,key_hash FROM usuario_password_recuperacion ORDER BY user_id')

def tasks():
    return query('SELECT id,user_id,titulo FROM tareas ORDER BY id')

def command():
    name='r54-recovery-lab-'+label+'-'+str(len(names))
    names.append(name)
    return D+['run','--rm','-i','--pull=never','--name',name,'--label','jgg3360.recovery-lab='+label,
              '--network','container:'+cid,'--read-only','--user',f'{os.getuid()}:{os.getgid()}',
              '--cap-drop=ALL','--security-opt=no-new-privileges','--pids-limit=48','--memory=192m','--cpus=1',
              '--mount',f'type=bind,source={ROOT},target=/work,readonly',
              '--mount',f'type=bind,source={config},target=/run/agenda/agenda.env,readonly',
              '--workdir','/work','--entrypoint','php',image,'/work/tests/integration/r54_recovery_race_probe.php']

def invoke(mode, uid, **kwargs):
    payload=json.dumps(dict(mode=mode,id=uid,**kwargs))+'\n'
    result=subprocess.run(command(),input=payload,capture_output=True,text=True,timeout=45)
    if result.returncode: raise RuntimeError('Recovery worker failed: '+mode)
    return result.stdout.strip()

def launch(mode, uid, **kwargs):
    p=subprocess.Popen(command(),stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True,bufsize=1)
    workers.append(p)
    p.stdin.write(json.dumps(dict(mode=mode,id=uid,**kwargs))+'\n');p.stdin.flush()
    return p

def finish(p):
    out,_=p.communicate(timeout=45)
    if p.returncode: raise RuntimeError('Parallel recovery worker failed')
    return out.strip()

def restore(path):
    with path.open('rb') as f:
        subprocess.run(SQL,stdin=f,stdout=subprocess.DEVNULL,check=True,timeout=45)

try:
    check(query('SELECT DATABASE()')==DB and query('SELECT COUNT(*) FROM usuarios')=='2'
          and row(91001)[1]=='r39_test_a' and row(91002)[1]=='r39_test_b' and keys()=='', 'RECOVERY_RACE_SYNTHETIC_DB')
    # Secrets are random, passed via stdin, and never printed.
    old_a,old_b,new_a,new_b,new_c=(secrets.token_hex(24) for _ in range(5))
    key_a=invoke('seed',91001,password=old_a)
    key_b=invoke('seed',91002,password=old_b)
    a0,b0,t0,k0=row(91001),row(91002),tasks(),keys()
    check(all(re.fullmatch(r'[A-F0-9]{8}(?:-[A-F0-9]{8}){7}',k) for k in [key_a,key_b])
          and key_a!=key_b and len(k0.splitlines())==2,'RECOVERY_RESTORE_KEYS_CREATED')
    os.umask(0o077)
    with tempfile.TemporaryDirectory(prefix='r54-recovery-restore-') as tmp:
        backup=Path(tmp)/'synthetic.sql'
        with backup.open('wb') as out:
            subprocess.run(D+['exec','-i',cid,'mariadb-dump','--no-defaults','--skip-ssl','--protocol=socket','-uroot','--single-transaction','--skip-lock-tables','--triggers','--hex-blob',DB],stdout=out,check=True,timeout=45)
        check(backup.stat().st_size>0 and backup.stat().st_mode&0o777==0o600 and b'usuario_password_recuperacion' in backup.read_bytes(),'RECOVERY_REAL_SYNTHETIC_DUMP')
        lock=launch('lock',91001)
        ready,_,_=select.select([lock.stdout],[],[],20)
        check(bool(ready) and lock.stdout.readline().strip()=='READY','RECOVERY_ROW_LOCK_HELD')
        w1=launch('reset',91001,key=key_a,password=new_a)
        w2=launch('reset',91001,key=key_a,password=new_b)
        overlap=False
        deadline=time.monotonic()+15
        while time.monotonic()<deadline and w1.poll() is None and w2.poll() is None:
            waiting=query("SELECT COUNT(DISTINCT ID) FROM information_schema.PROCESSLIST WHERE ID<>CONNECTION_ID() AND DB=DATABASE() AND INFO LIKE 'SELECT id,username,rol,activo,auth_version FROM usuarios WHERE username=% FOR UPDATE'")
            if waiting=='2': overlap=True;break
            time.sleep(.1)
        lock.stdin.write('RELEASE\n');lock.stdin.flush()
        released=finish(lock)
        check(overlap and released=='RELEASED','RECOVERY_TWO_SIMULTANEOUS_LOCKING_QUERIES')
        results=[finish(w1),finish(w2)]
        check(sorted(results)==['ACCEPTED','DENIED'],'RECOVERY_EXACTLY_ONE_WINNER')
        winner=new_a if results[0]=='ACCEPTED' else new_b
        loser=new_b if results[0]=='ACCEPTED' else new_a
        a1=row(91001)
        check(int(a1[4])==int(a0[4])+1 and query('SELECT COUNT(*) FROM usuario_password_recuperacion WHERE user_id=91001')=='0'
              and invoke('verify',91001,password=winner)=='MATCH' and invoke('verify',91001,password=loser)=='NO_MATCH', 'RECOVERY_WINNER_HASH_AND_VERSION')
        check(row(91002)==b0 and tasks()==t0 and keys()==k0.splitlines()[1],'RECOVERY_RACE_OTHER_TENANT_PRESERVED')
        check(invoke('reset',91001,key=key_a,password=new_c)=='DENIED' and row(91001)==a1,'RECOVERY_RACE_REPLAY_DENIED')
        restore(backup)
        check(row(91001)==a0 and row(91002)==b0 and keys()==k0 and tasks()==t0,'RECOVERY_RESTORE_REWINDS_KEY_STATE')
        # Prove the old key really is usable after an unmitigated restore, in the lab only.
        check(invoke('reset',91001,key=key_a,password=new_c)=='ACCEPTED','RECOVERY_UNMITIGATED_RESTORE_REPLAY_CONFIRMED')
        restore(backup)
        query('START TRANSACTION; DELETE FROM usuario_password_recuperacion; COMMIT;')
        check(keys()=='' and row(91001)==a0 and row(91002)==b0 and tasks()==t0,'RECOVERY_RESTORE_PURGE_PRESERVES_DATA')
        check(invoke('reset',91001,key=key_a,password=new_c)=='DENIED' and invoke('reset',91002,key=key_b,password=new_c)=='DENIED'
              and row(91001)==a0 and row(91002)==b0 and tasks()==t0,'RECOVERY_RESTORED_KEYS_DENIED_AFTER_PURGE')
        fresh=invoke('generate',91001,password=old_a)
        check(fresh!=key_a and invoke('reset',91001,key=fresh,password=new_c)=='ACCEPTED'
              and invoke('verify',91001,password=new_c)=='MATCH' and row(91002)==b0 and tasks()==t0,'RECOVERY_FRESH_KEY_AFTER_RESTORE_WORKS')
    check(not backup.exists(),'RECOVERY_SYNTHETIC_DUMP_REMOVED')
finally:
    for p in workers:
        if p.poll() is None:
            p.kill();p.communicate()
    for name in names:
        inspection=subprocess.run(D+['inspect','--format','{{index .Config.Labels "jgg3360.recovery-lab"}}',name],capture_output=True,text=True)
        if inspection.returncode==0:
            if inspection.stdout.strip()!=label: raise RuntimeError('Unexpected laboratory container')
            subprocess.run(D+['rm','-f',name],stdout=subprocess.DEVNULL,check=True,timeout=20)
if checks!=15: raise RuntimeError('Unexpected assertion count')
print('R54_RECOVERY_RACE_RESTORE_ASSERTIONS=PASS_15_TESTS')
print('REAL_BACKUPS_USED=NO')
print('RECOVERY_KEYS_PRINTED=NO')
