"""Exercise HTTP to CLI installation with the guarded combined build and isolated MySQL/guest files."""
import argparse
import hashlib
import http.client
import http.cookies
import json
import os
from pathlib import Path
import re
import runpy
import secrets
import shutil
import socket
import subprocess
import tempfile
import time

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[1]
WORK = (ROOT/'.git/workspace').resolve()
SYSTEM = {'PATH','HOME','SYSTEMROOT','USERPROFILE','APPDATA','LOCALAPPDATA','TEMP','TMP','WINDIR','COMSPEC','PATHEXT'}
PHP = ['php','-d','variables_order=EGPCS','-d','xdebug.mode=off','-d','memory_limit=512M',
       '-d','display_errors=stderr','-d','zend.exception_ignore_args=1']
HIDDEN = getattr(subprocess, 'CREATE_NO_WINDOW', 0)
DB = r"""
$root=getenv('WORKSPACE_TEST_ROOT');
$database=getenv('DB_DATABASE');
$port=(int)getenv('DB_PORT');
if (!$root || !is_dir($root.'/data') || !preg_match('/^fl_test_[0-9a-f]{16}$/D',$database)
    || $port<1025 || $port===3306 || getenv('DB_HOST')!=='127.0.0.1') exit(9);
$db=new PDO("mysql:host=127.0.0.1;port=$port;dbname=$database",'root',getenv('DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if (realpath($db->query('SELECT @@datadir')->fetchColumn())!==realpath($root.'/data')) exit(9);
"""
SEED = r"""
define('FORMLOGIC_SUITE_WORKER',true);
$container=require 'public/index.php';
$store=$container->get(\FormLogic\Services\Suites\SuiteStore::class);
$owner=getenv('TEST_OWNER');
$store->sql("INSERT INTO users(id,name,email,password_hash,plan,cloud_until) VALUES(?,'Studio','owner@example.test',?,'personal',DATE_ADD(NOW(),INTERVAL 1 DAY))",
    [$owner,password_hash(getenv('TEST_PASSWORD'),PASSWORD_DEFAULT)]);
$store->sql("INSERT INTO workspace_businesses(id,owner_id,label,created_at) VALUES(?,?,'Studio',?)",
    [getenv('TEST_BUSINESS'),$owner,time()]);
echo 'true';
"""
COUNTS = r"""
$out=[];
foreach (['workspace_links','suite_handoff_grants','suite_setup_requests','suite_import_receipts','suite_installations','apps',
          'suite_route_refs','suite_jobs','workspace_grants'] as $table) $out[$table]=(int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();
echo json_encode($out);
"""


def check(condition, message):
    if not condition:
        raise RuntimeError(message)


def migrations(cli, env):
    def run(command, code=0):
        return cli(['bin/suite-migrate.php',command],code,env)

    check(cli(['-r',DB+"echo json_encode($db->query('SHOW TABLES')->fetchAll());"],0,env)==[], 'Database is populated')
    check(not run('--check',2)['ready'], 'Empty DB passed inspection')
    check(cli(['-r',DB+"echo json_encode($db->query('SHOW TABLES')->fetchAll());"],0,env)==[], 'Inspection modified DB')
    applied = run('--apply')
    recorded = run('--check')
    check(applied['ready'] and recorded['ready'] and len(recorded['migrations'])==2 and
          all(m['state']=='applied' for m in applied['migrations'].values()),'Missing migration')
    check(run('--apply') == recorded, 'Replaying schema changed receipts')
    site = json.loads((ROOT/'docs/suites/site-14.json').read_bytes())
    for name, source in [('001_grants.sql','handoffs'),('002_setup.sql','release')]:
        digest = hashlib.sha256((HERE/source/name).read_bytes().replace(b'\r\n',b'\n')).hexdigest()
        check(digest == site['migrations']['migrations/'+name] == recorded['migrations'][name]['sha256'],
              'DDL mismatch '+name)
    # A second disposable database simulates the previously deployed DDL without receipts.
    second = 'fl_test_'+secrets.token_hex(8)
    cli(['-r',DB+"$db->exec('CREATE DATABASE "+second+" CHARACTER SET utf8mb4');echo 'true';"],0,env)
    prior = dict(env,DB_DATABASE=second)
    cli(['-r',DB+r"""
foreach (['001_grants.sql','002_setup.sql'] as $name) $db->exec(file_get_contents('resources/suites/migrations/'.$name));
$db->exec("INSERT INTO suite_handoff_grants VALUES ('a','suite','C165','owner','member','fixture','{}','e','c',1,2,2)");
echo 'true';
"""],0,prior)
    check(not cli(['bin/suite-migrate.php','--check'],2,prior)['ready'],'Pre-ledger host passed')
    adopted = cli(['bin/suite-migrate.php','--apply'],0,prior)
    check(all(m['state']=='adopted' for m in adopted['migrations'].values()), 'Existing migrations were not adopted')
    check(cli(['-r',DB+"echo (int)$db->query('SELECT revoked_at FROM suite_handoff_grants')->fetchColumn();"],0,prior)==2,
          'Prior revocation changed')
    cli(['-r',DB+"""$db->exec("UPDATE suite_migration_receipts SET digest='wrong' WHERE position=2");echo 'true';"""],0,prior)
    cli(['bin/suite-migrate.php','--apply'],1,prior,expected_error='suite_migration_drift')
    print('PASS verified original DDL, fresh apply, recheck, adoption with revoked grant, changed digest denial',flush=True)


GUEST = r"""
define('FORMLOGIC_SUITE_WORKER',true);
$container=require 'public/index.php';
$app=$db->query("SELECT app_id FROM suite_app_refs WHERE logical_id='FL-113'")->fetchColumn();
$owner=getenv('TEST_OWNER');
$native=$container->get(\FormLogic\Services\NativeAppService::class);
if (!$app || !$owner) exit(10);
$actor=['appId'=>$app,'userId'=>$owner,'roleId'=>'owner'];
$api=function(string $path, array $body) use ($native,$app,$actor) {
    $response=$native->containerRequest($app,[
        'method'=>'POST','path'=>$path,'query'=>'',
        'headers'=>(object)['content-type'=>'application/json','idempotency-key'=>bin2hex(random_bytes(12))],
        'bodyBase64'=>base64_encode(json_encode($body,JSON_THROW_ON_ERROR)),
    ],$actor+['authenticated'=>true,'userRole'=>'owner','formlogic'=>$actor],1);
    if (!in_array($response['status'],[200,201],true)) exit(11);
    return json_decode(base64_decode($response['bodyBase64']),true,64,JSON_THROW_ON_ERROR);
};
if (getenv('SEED_GUEST')==='1') {
    $api('/api/setup',['version'=>1,'business_name'=>'Example','site_name'=>'Main','currency'=>'AUD']);
    $api('/api/machines',['machine_code'=>'RECOVERY-01','name'=>'Fixture truck','smu_hours'=>110]);
}
$machines=$native->withDatabase($app,fn(PDO $sqlite)=>$sqlite->query("SELECT id FROM machines WHERE machine_code='RECOVERY-01'")->fetchAll(PDO::FETCH_COLUMN));
$suites=$db->query("SELECT id FROM suite_installations ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$home=$container->get(\FormLogic\Services\Suites\SuiteHome::class);
$out=[];
foreach ($suites as $id) {
    $view=$home->show($owner,$id);
    $out[]=[count($view['apps']),$view['state'],$view['revision'],$view['bindings']];
}
if (count($machines)!==1 || count($out)!==2 || array_column($out,0)!==[5,5] || array_column($out,1)!==['active','active']) exit(12);
echo json_encode(hash('sha256',json_encode([$machines,$out])));
"""


def backup_restore(tmp, api, cli, env, owner):
    """Writers are offline. Restore into another database and storage root, never over the source."""
    check(tmp in api.parents and tmp.name.startswith('fl-workspace-'),'Unsafe workspace')
    before=cli(['-r',DB+GUEST],0,dict(env,TEST_OWNER=owner,SEED_GUEST='1'))
    original=cli(['-r',DB+COUNTS])
    copied=tmp/'rollback/formlogic/backend'
    for folder in ('resources','vendor','public','src','database','config','bin'):
        # Only immutable build inputs within this throwaway workspace share files.
        shutil.copytree(api/folder,copied/folder,copy_function=os.link)
    (copied/'logs').mkdir()
    snapshot=tmp/'snapshot'
    shutil.copytree(api/'storage',snapshot/'storage')
    guests=list((snapshot/'storage/native-apps').glob('*/private/data/application.sqlite'))
    check(len(guests)==10,'Missing guest store in snapshot')
    shutil.copytree(snapshot/'storage',copied/'storage')
    for db in guests:
        clone=copied/db.relative_to(snapshot)
        check(not db.samefile(clone) and db.read_bytes()==clone.read_bytes(),'Guest snapshot drift')
    mysql=Path(os.getenv('MYSQL_HOME','C:/wamp64/bin/mysql/mysql8.4.7'))/'bin'
    args=['--no-defaults','--no-login-paths','--protocol=TCP','--host=127.0.0.1','--port='+env['DB_PORT'],'--user=root']
    cfg=dict(env,MYSQL_PWD=env['DB_PASSWORD'])
    dump=snapshot/'mysql.sql'
    switch='.exe' if os.name=='nt' else ''
    with dump.open('xb') as output:
        proc=subprocess.run([mysql/('mysqldump'+switch),*args,'--single-transaction','--no-tablespaces',
            '--set-gtid-purged=OFF','--column-statistics=0',env['DB_DATABASE']],stdout=output,stderr=subprocess.PIPE,
            env=cfg,creationflags=HIDDEN,timeout=120)
    check(proc.returncode==0 and dump.stat().st_size>0,'Snapshot failed')
    target='fl_test_'+secrets.token_hex(8)
    cli(['-r',DB+"$db->exec('CREATE DATABASE "+target+" CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');echo 'true';"])
    with dump.open('rb') as data:
        proc=subprocess.run([mysql/('mysql'+switch),*args,'--binary-mode',target],stdin=data,capture_output=True,
                            env=cfg,creationflags=HIDDEN,timeout=120)
    check(proc.returncode==0,'Database restore failed')
    cfg=dict(env,DB_DATABASE=target,TEST_OWNER=owner,SUITES_INSTALL='0',SUITES_ROLLOUT='paused')
    def restored(cmd, settings=cfg):
        return cli(cmd,0,settings,cwd=copied)
    initial=restored(['-r',DB+COUNTS])
    check(initial==original,'Restored grant or identity counts differ')
    check(restored(['bin/suite-migrate.php','--check'])['ready'],'Restored DDL receipts missing')
    check(restored(['-r',DB+GUEST])==before,'Restored app bindings or business data changed')
    check(restored(['bin/suite-migrate.php','--apply'])['ready'],'Migration replay failed on restore')
    check(restored(['bin/suite-worker.php','--once'],dict(env,DB_DATABASE=target))['steps']==0,'Restored worker replayed a job')
    check(restored(['-r',DB+COUNTS])==initial and restored(['-r',DB+GUEST])==before,'Restored worker changed history')
    print('PASS restored MySQL, 10 guest databases, both homes, a machine record and migration receipts in a separate local copy',flush=True)


def exercise(tmp, info, stage, schema_only):
    check(tmp.name.startswith('fl-workspace-') and str(tmp)==info['WORKSPACE_TEST_ROOT'] and
          info['DB_HOST']=='127.0.0.1' and int(info['DB_PORT'])>1024 and int(info['DB_PORT'])!=3306 and
          re.fullmatch('fl_test_[0-9a-f]{16}',info['DB_DATABASE']), 'Loopback database required')
    api = tmp/'formlogic/backend'
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0))
        port = sock.getsockname()[1]
    address = '127.0.0.1:'+str(port)
    base = 'http://'+address
    env = {k:v for k,v in info.items() if k.upper() in SYSTEM or
           k in ['DB_HOST','DB_PORT','DB_DATABASE','DB_PASSWORD','DB_USERNAME','WORKSPACE_TEST_ROOT']}
    env.update(APP_ENV='development',APP_URL=base,CORS_ALLOWED_ORIGINS=base,JWT_SECRET=secrets.token_hex(32),
               AUDIT_HMAC_KEY=secrets.token_hex(32),DATA_ENCRYPTION_KEY=secrets.token_hex(32),
               SUITES_DISCOVERY='1',SUITES_INSTALL='1',SUITES_DELIVERY='0',PILOT_METRICS='0',
               WORKSPACE_READ='0',WORKSPACE_WRITE='0',WORKSPACE_EVENTS='0',WORKSPACE_CONNECTION_EPOCH=secrets.token_hex(24),
               PUBLISHED_SOFTN_PACKS_DIR=(stage/'catalogue').as_posix(),PUBLISHED_SOFTN_PACKS_REVISION='')

    def cli(cmd, code=0, settings=env, expected_error=None, cwd=api):
        p = subprocess.run(PHP+cmd,env=settings,cwd=cwd,creationflags=HIDDEN,capture_output=True,timeout=420)
        # Never print stderr from PHP bootstrap, which can include database configuration.
        check(p.returncode==code,f"{cmd[0]} returned {p.returncode}, expected {code} "
              + (p.stderr.decode().strip() if re.fullmatch(rb'[a-z_]+\s*',p.stderr) else ''))
        if expected_error:
            check(p.stderr.decode().strip()==expected_error,'Unexpected migration error')
            return None
        return json.loads(p.stdout)

    migrations(cli,env)
    if schema_only:
        return 0
    owner,business,password = secrets.token_hex(16),secrets.token_hex(16),secrets.token_hex(20)
    cli(['-r',DB+SEED],0,dict(env,TEST_OWNER=owner,TEST_BUSINESS=business,TEST_PASSWORD=password))
    worker='bin/suite-worker.php'
    dry = cli([worker,'--dry-run'])
    check(dry['install'] and not dry['delivery'] and dry['suites']==25,'CLI switches')
    env['SUITES_ROLLOUT']=json.dumps([dict(ownerId=owner,businessId=business,siteId='Main',selections=[suite],
                                   release=dry['catalogue'],pins=dry['pins']) for suite in ('S16','S12')])
    check(cli([worker,'--dry-run'])['rollout']=='pilot','Pilot rollout')
    check('stale_heartbeat' in cli([worker,'--health'],1)['alerts'],'Health accepted absent worker')
    inventory=cli(['bin/suite-report.php','--inventory'])
    check(inventory['designs']==481 and inventory['presetUsages']==479 and inventory['mappingsCompiled']==450,'Unexpected design inventory')
    dist=tmp/'formlogic/ui/dist'
    dist.mkdir(parents=True)
    env['FORMLOGIC_WEB_ROOT']=dist.as_posix()
    router=tmp/'formlogic/ci/router.php'
    router.parent.mkdir()
    shutil.copyfile(ROOT/'formlogic/ci/router.php',router)
    server = subprocess.Popen(PHP+['-S',address,'-t',dist,router],env=env,cwd=tmp,
                              stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,creationflags=HIDDEN)
    try:
        for _ in range(200):
            with socket.socket() as probe:
                if probe.connect_ex(('127.0.0.1',port))==0:
                    break
            check(server.poll() is None,'Router shutdown')
            time.sleep(.1)
        else:
            raise TimeoutError('Loopback router failed')
        cookies=http.cookies.SimpleCookie()

        def call(endpoint, data=None, status=200, key=None):
            headers={'Accept':'application/json','Origin':base,'Content-Type':'application/json',
                     'Cookie':'; '.join(k+'='+v.value for k,v in cookies.items())}
            if 'formlogic_csrf' in cookies:
                headers['X-CSRF-Token']=cookies['formlogic_csrf'].value
            if key:
                headers['Idempotency-Key']=key
            conn=http.client.HTTPConnection('127.0.0.1',port,timeout=90)
            try:
                conn.request('GET' if data is None else 'POST','/api/'+endpoint,
                             None if data is None else json.dumps(data),headers)
                resp=conn.getresponse()
                for name,value in resp.getheaders():
                    if name.lower()=='set-cookie':
                        cookies.load(value)
                raw=resp.read()
                check(resp.status==status,endpoint.split('/')[0]+' returned '+str(resp.status))
                reply=json.loads(raw)
                return reply.get('data',reply)
            finally:
                conn.close()

        def login():
            cookies.clear()
            call('auth/login',{'email':'owner@example.test','password':password})

        login()
        target=dict(businessId=business,siteId='Main')
        denied=call('suite-plans',dict(target,selections=['S12','S16']),403)
        check(denied['code']=='suite_rollout_restricted','Incorrect denial for unapproved combination')
        jobs={}
        times={}
        for suite in ('S16','S12'):
            start=time.perf_counter()
            plan=call('suite-plans',dict(target,selections=[suite]),201)
            ready=time.perf_counter()
            check(len(plan['apps'])==5 and plan['canInstallApps'] and plan['charges']==0,'Blocked pilot')
            path='suite-plans/'+plan['planId']+'/install'
            body={'digest':plan['digest']}
            job=call(path,body,202,plan['planId'])
            ack=time.perf_counter()
            check(call(path,body,202,plan['planId'])==job,'Lost confirmation produced another job')
            jobs[suite]=job['jobId']
            times[suite]={'planMs':round(1000*(ready-start)),'ackMs':round(1000*(ack-ready))}
        check(cli([worker,'--cancel-only'])['cancelSteps']==0,'Cancellation drain claimed an install')
        cookies.clear()
        start=time.perf_counter()
        run=cli([worker,'--once'])
        provisioned=time.perf_counter()
        check(run['steps']==16 and not run['health']['alerts'],'Unexpected worker progress')
        health=cli([worker,'--health'])
        check(health['queue']['queued']==health['queue']['running']==0 and not health['alerts'],'Queue not drained')
        login()
        history=call('suite-context')
        check(len(history['jobs'])==len(history['installations'])==2,'Session could not recover jobs')
        for suite,job in jobs.items():
            completed=call('suite-jobs/'+job)
            check(completed['state']=='setup_required' and completed['completed']==completed['total']==8,'Wrong completion')
            home=call('suite-installations/'+completed['installationId'])
            check(len(home['apps'])==5 and len(home['connections'])==(5 if suite=='S16' else 9)
                  and not home['fullyConnected'] and home['businessId']==business and home['siteId']=='Main',
                  'Home returned incorrect state')
            times[suite]['workMs']=sum(int(step['durationMs']) for step in completed['steps'])
        opened=time.perf_counter()
        check(cli([worker,'--once'])['steps']==0,'Repeated worker found extra work')
        check(cli(['-r',DB+COUNTS])==dict(workspace_links=0,suite_handoff_grants=0,suite_setup_requests=0,
              suite_import_receipts=10,suite_installations=2,apps=10,suite_route_refs=14,suite_jobs=2,workspace_grants=0),
              'Unexpected grant, duplicate or missing reference')
        status=cli(['bin/suite-report.php','--status'])
        check(status['verifiedPackages']==281 and status['healthErrors']==0 and status['reviewedRelease']
              and status['installation'] and not status['delivery'] and status['counts']['active']==0,
              'Status disagrees with installation')
        print(json.dumps(dict(pins=dry['pins'],timings=times,steps=run['steps'],workerMs=round(1000*(provisioned-start)),
                              workerAndReopenMs=round(1000*(opened-start)),verifiedPackages=status['verifiedPackages'],
                              verifiedJobs=len(jobs),grants=0,queue=health['queue'])))
    finally:
        server.terminate()
        server.wait(timeout=20)
    backup_restore(tmp,api,cli,env,owner)
    return 0


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--host',type=Path,required=True)
    parser.add_argument('--schema-only',action='store_true')
    args=parser.parse_args()
    stage=args.host.resolve(strict=True)
    source=stage/'formlogic/backend'
    check(WORK in stage.parents and not (source/'.env').exists() and (source/'config/suite-candidate-guard.php').is_file()
          and b'suite-candidate-guard.php' in (source/'public/index.php').read_bytes(), 'Use a guarded candidate in .git/workspace')
    pins=hashlib.sha256((source/'resources/suites/pack-pins.json').read_bytes()).hexdigest()
    check(pins==json.loads((stage/'candidate-build.json').read_bytes())['pins']
          ==json.loads((ROOT/'docs/suites/site-14.json').read_bytes())['packagePins'],'Candidate pins mismatch')
    with tempfile.TemporaryDirectory(prefix='fl-workspace-',dir=WORK) as directory:
        tmp=Path(directory).resolve()
        api=tmp/'formlogic/backend'
        for folder in ['resources','vendor','public','src','database','config','bin']:
            # Composer dependencies are immutable. Keep all configuration, application and data files separate.
            shutil.copytree(source/folder,api/folder,ignore=shutil.ignore_patterns('.env*','*.log'),
                            copy_function=os.link if folder=='vendor' else shutil.copy2)
        for folder in ['logs','storage/forms','storage/native-apps','storage/uploads','storage/hosted-apps',
                       'storage/packs','storage/pack-screenshots']:
            (api/folder).mkdir(parents=True)
        check(not (api/'.env').exists(), 'Never read host dotenv')
        # Reuse the existing temporary MySQL lifecycle. Its migration hook receives only
        # the disposable data directory and child environment after MySQL is listening.
        runner=runpy.run_path(str(ROOT/'scripts/test-workspace.py'))['run_tests']
        runner.__globals__['migration_check']=lambda root,env,_: exercise(root,env,stage,args.schema_only)
        return runner(tmp,stage/'catalogue',[],False,False,migration='suites')


if __name__=='__main__':
    raise SystemExit(main())
