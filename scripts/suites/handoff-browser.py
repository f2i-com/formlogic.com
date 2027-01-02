"""Exercise a real grant, authenticated HTTP controller and built UI on loopback."""
import argparse
import os
import shutil
import subprocess
import sys

from handoffs.matrix import BACKEND, DESIGNS, HERE, ROOT, Path, change, check, pack, prepare

p=argparse.ArgumentParser(description=__doc__)
p.add_argument('--catalogue',type=Path,default=ROOT/'catalogue/apps')
p.add_argument('--out',type=Path,required=True)
p.add_argument('--route',choices=[*DESIGNS,'all'],default='C168')
p.add_argument('--dist',type=Path,help='Current private production build under .git/workspace')
p.add_argument('--decline',action='store_true')
args=p.parse_args()
out=args.out.resolve()
check((ROOT/'.git/workspace').resolve() in out.parents and not out.exists(),'Use a fresh .git/workspace folder')
route=args.route
selected=list(DESIGNS) if route=='all' else [route]
check(route!='C442' or not args.decline,'Lookups have no decisions')
schemas={code:pack(args.catalogue.resolve(),out,code) for code in
         sorted({DESIGNS[key][end] for key in selected for end in ('source','destination')})}
prepare(out,schemas)
home=out/'formlogic'
api=home/'backend'
for folder in ['public','bin']:
    shutil.copytree(BACKEND/folder,api/folder,ignore=shutil.ignore_patterns('.env*','*.log'))
(home/'ci').mkdir()
shutil.copy2(BACKEND.parent/'ci/router.php',home/'ci/router.php')
(home/'ui').mkdir()
# Reuse the ordinary guest release and owner checks. Pause at the pending decision
# in this temporary copy so a real login can complete it. Do not change the suite test.
test=api/'tests/Integration/SuiteHandoffTest.php'
member=r"""
            // Reuse one synthetic recipient for the full browser tour. The member
            // has a distinct role on every installed app and no ownership.
            $file=getenv('WORKSPACE_TEST_ROOT').'/browser.json';
            $seed=is_file($file)?json_decode(file_get_contents($file),true,12,JSON_THROW_ON_ERROR):null;
            if ($seed) {
                $this->db->prepare('UPDATE app_users SET user_id=? WHERE user_id=? AND app_id IN (?,?)')
                    ->execute([$seed['reviewer'],$reviewer,$a,$b]);
                $reviewer=$seed['reviewer'];
                $_ENV['WORKSPACE_CONNECTION_EPOCH']=$seed['epoch'];
            }
"""
seed=r"""
            self::assertSame('1',getenv('WORKSPACE_TEST_BROWSER'));
            if (!$seed) {
                $password=bin2hex(random_bytes(20));
                $this->db->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($password,PASSWORD_DEFAULT),$reviewer]);
                $seed=['files'=>$this->tmp.'/native','email'=>$reviewer.'@example.test','reviewer'=>$reviewer,
                    'password'=>$password,'key'=>$secret,'epoch'=>$epoch,'cases'=>[]];
            }
            $seed['cases'][]=['id'=>$data['id'],'route'=>$id,'files'=>$this->tmp.'/native',
                'purpose'=>$design['purpose'],'finance'=>$finance];
            self::assertGreaterThan(0,file_put_contents($file,json_encode($seed,JSON_THROW_ON_ERROR)));
            fwrite(STDERR,"Browser fixture $id".PHP_EOL);
            return;"""
marker="            if ($decision==='lookup') {"
review="                $received=$member('inspect');"
change(test,[
    ("            $other=$this->assign($a,$b);",member+"            $other=$this->assign($a,$b);"),
    ("$_ENV['SUITES_HANDOFF_KEY']=bin2hex(random_bytes(32));","$_ENV['SUITES_HANDOFF_KEY']=($seed['key']??bin2hex(random_bytes(32)));"),
    (marker,marker+seed),(review,seed+'\n'+review)])
runner=out/'scripts/test-workspace.py'
node=(ROOT/'formlogic/ui/scripts/handoff-browser.cjs').as_posix()
build=(args.dist or ROOT/'formlogic/ui/dist').resolve(strict=True)
check((not args.dist or (ROOT/'.git/workspace').resolve() in build.parents) and (build/'index.html').is_file()
      and not (build/'api').exists() and '"' not in str(build),'Expected a private frontend build without backend files')
dist=build.as_posix()
change(runner,[
    ('suites=["--filter","testCreateBrowserFixture","tests/Integration/MiningWorkspaceTest.php"]',
     'suites=["--filter","-(reviewed|lookup)","--fail-on-skipped","tests/Integration/SuiteHandoffTest.php"]'),
    ('shutil.copytree(native,api/"storage/native-apps")',
     '''if len(seed["cases"]) != '''+str(len(selected))+''': raise ValueError("Incomplete guest setup")
    for case in seed["cases"]:
        files=Path(case["files"]).resolve(strict=True)
        if not files.is_relative_to(tmp): raise ValueError("Not a temporary database")
        shutil.copytree(files,api/"storage/native-apps",dirs_exist_ok=True)'''),
    ('shutil.copytree(backend.parent/"ui/dist",dist)','shutil.copytree("'+dist+'",dist)'),
    ('WORKSPACE_CONNECTION_EPOCH=secrets.token_hex(24),PILOT_METRICS="0")',
     'WORKSPACE_CONNECTION_EPOCH=seed["epoch"],PILOT_METRICS="0",SUITES_HANDOFF_KEY=seed["key"],\n'
     '                    SUITES_DISCOVERY="1",SUITES_INSTALL="1",SUITES_DELIVERY="1",SUITES_REVIEW_INBOX="1",\n'
     '                    SUITES_HANDOFF_REVIEW="1",SUITES_PRIVATE_LOOKUPS="1",SUITES_EXTRA_LOOKUPS="1",SUITES_FINANCE_REVIEW="1")'),
    ('"scripts/workspace-ui/connected.mjs",base,tmp/"browser.json"',
     '"'+node+'",base,tmp/"browser.json","'+out.as_posix()+'","'+('decline' if args.decline else 'review')+'"')])
env=dict(os.environ,FORMLOGIC_SPECIALIST_PROJECTS='1',FORMLOGIC_TEST_CATALOGUE=str(out/'catalogue'),
         FORMLOGIC_HANDOFF_ROOT=str(HERE),FORMLOGIC_HANDOFF_IDS=','.join(selected))
subprocess.run([sys.executable,'-B',runner,'--projects',out/'catalogue','--browser'],env=env,cwd=out,check=True)
