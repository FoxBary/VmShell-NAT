from pathlib import Path
import tempfile,os,json,sqlite3,subprocess,threading,shutil,time
root=Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory() as tmp:
    base=Path(tmp)
    home=base/'live'
    store=base/'backups'
    key=base/'key'
    for d in (home,store):d.mkdir(mode=0o700)
    for f in ('config.json','deployment.json'):shutil.copy(root/'examples'/f,home/f)
    env=dict(os.environ,CLOUDNAT_HOME=str(home),CLOUDNAT_BACKUPS=str(store),CLOUDNAT_BACKUP_KEY=str(key),CLOUDNAT_KEEP='2',CLOUDNAT_DEMO='1')
    env.pop('CLOUDNAT_INVENTORY',None)
    def run(*args,ok=True):
        r=subprocess.run(['php','bin/backup.php',*args],cwd=root,env=env,capture_output=True,text=True,timeout=20)
        assert (r.returncode==0)==ok,(r.stdout,r.stderr)
        return r.stdout
    def php(*args):
        subprocess.run(['php',*args],env=env,cwd=root,check=True,stdout=subprocess.DEVNULL)
    deployment=json.loads((home/'deployment.json').read_text())
    deployment['cn02']=dict(deployment['cn01'],enroll=dict(server=8,products=[102],subnet='10.101.1.0/24',ingress='203.0.113.11',egress='203.0.113.21'))
    (home/'deployment.json').write_text(json.dumps(deployment))
    php('bin/cloudnat.php','preview')
    php('-r',r"""require 'modules/addons/vmshell_nat/src/bootstrap.php';
$p=CloudNAT\pool();$p->setGuard('cn01',$p->syncState('cn01')['revision'],'203.0.113.42',true,1);
$p->registerNode($p->registration('cn02',['sshStart'=>3001,'start'=>10000,'size'=>1000,'slots'=>50,'reserved'=>'','quarantineHours'=>72]),1);
$p->enqueue(2,'suspended',(object)['id'=>2,'userid'=>2,'server'=>7,'packageid'=>101,'dedicatedip'=>'10.100.1.3']);""")
    run('init')
    run('init',ok=False)
    assert key.stat().st_mode&0o077==0
    (home/'signing.key').write_text('excluded')
    db=sqlite3.connect(home/'leases.sqlite')
    db.execute('pragma journal_mode=wal')
    db.execute('create table writes(n integer)')
    db.commit()
    stopped=threading.Event()
    def writer():
        c=sqlite3.connect(home/'leases.sqlite')
        while not stopped.is_set():
            with c:
                c.execute('insert into writes values(1)')
                c.execute('insert into writes values(-1)')
            time.sleep(.001)
        c.close()
    th=threading.Thread(target=writer)
    th.start()
    try:
        time.sleep(.02)
        start=db.execute('select count(*) from writes').fetchone()[0]
        info=json.loads(run('create'))
        assert db.execute('select count(*) from writes').fetchone()[0]>start
    finally:
        stopped.set()
        th.join()
    archive=Path(info['archive'])
    assert info['leases']==4 and set(info['files'])=={'leases.sqlite','config.json','deployment.json'}
    raw=archive.read_bytes()
    assert b'SQLite format' not in raw and b'10.100.1.2' not in raw
    run('verify',archive)
    target=base/'restored'
    bad=base/'bad.cnb'
    for data in [raw[:-1],raw+b'x',raw[:55]+bytes([raw[55]^1])+raw[56:]]:
        bad.write_bytes(data)
        run('restore',bad,target,ok=False)
        assert not target.exists()
    saved=key.read_bytes()
    key.write_bytes(os.urandom(32))
    run('verify',archive,ok=False)
    key.write_bytes(saved)
    run('restore',archive,home,ok=False)
    run('restore',archive,target)
    run('restore',archive,target,ok=False)
    assert not (target/'signing.key').exists()
    copy=sqlite3.connect(target/'leases.sqlite')
    for table in ['cn_registry','cn_maintenance','cn_leases','cn_guard','cn_jobs','cn_events','cn_nodes','cn_notices','cn_sync','cn_subscription']:
        q='select * from '+table
        assert db.execute(q).fetchall()==copy.execute(q).fetchall(),table
    assert copy.execute('select sum(n) from writes').fetchone()==(0,)
    assert copy.execute('select count(*) from writes').fetchone()[0]>0
    copy.close()
    db.close()
    (store/'unrelated.cnb').write_text('keep')
    run('create')
    newest=json.loads(run('create'))['archive']
    assert len(list(store.glob('cloudnat-*.cnb')))==2 and (store/'unrelated.cnb').exists()
    run('verify',newest)
    assert not list(store.glob('.cn-*'))
    print('PASS · encrypted hot backup, concurrent WAL writer, restore parity, corruption, wrong key, retention')
