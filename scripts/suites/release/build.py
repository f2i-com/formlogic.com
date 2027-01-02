"""Assemble the guarded test host of the suite release, and copy the pinned packages beside it.

The 252 catalogue packages already hold the handoff and owner-release code they need, so this only verifies them:
each archive against pack-pins.json, and the guest code against scripts/suites/{handoffs,authorities}, byte for byte.
The host is a copy of this checkout with the 25 handoff and owner-release routes turned on, for loopback use only.
Installed projects are never touched.
"""
import argparse
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE.parent))
from authorities import stage as auth
from authorities.stage import ROOT, BACKEND, SCHEMAS, change, check, encoded, normal, package, read, sha
from handoffs import matrix
from release import authority_expiry

PINS = 'resources/suites/pack-pins.json'
LEGACY = {'FL-'+n for n in ['001','111','112','113','115','116','117']}
AUTH = {'FL-'+k:v[1] for k,v in auth.CASES.items()}
BOTH = {'FL-117','FL-125'}
# Apps with a suite adapter of their own: their upgrades and recovery are rehearsed one by one.
ADAPTED = sorted(set(matrix.APPS)|LEGACY|AUTH.keys())
CODES = [*('FL-%03d'%i for i in range(1,251)),'DogWalking','FoodOrders']
REVIEWED_PINS = sha(normal(BACKEND/PINS))
GUARD = "require_once dirname(__DIR__).'/config/suite-candidate-guard.php';"
HEADER = 'declare(strict_types=1);'


def files(pack):
    """The files of one package folder, checked against its own description."""
    return package(pack.parent.parent, pack.parent.name)[1]


def assemble(out, base):
    """Copy the reviewed 252, whatever else the folder holds, and verify the guest code of the 37."""
    for code in CODES:
        source, dest = base/code/'pack', out/'catalogue'/code/'pack'
        check((source/'pack.json').is_file() and not source.is_symlink() and not source.parent.is_symlink(),'Missing package '+code)
        if code in ADAPTED:
            _, data, _ = package(base,code)
            if code in matrix.APPS:
                matrix.guest(data,code)
            if code in AUTH:
                auth.guest(data,code)
        dest.mkdir(parents=True)
        for name in ['pack.json','install.json',read(source/'pack.json')['slug']+'.softn','preview-desktop.jpg','preview-mobile.jpg']:
            if name.endswith('.jpg') and not (source/name).is_file():
                continue
            check((source/name).is_file() and not (source/name).is_symlink(),f'Unexpected file {code} {name}')
            shutil.copyfile(source/name,dest/name)
    check(len(ADAPTED)==37,'Suite adapter coverage')


def check_pins(root, projects):
    subprocess.run(['php','-d','xdebug.mode=off','scripts/suites/pin-packs.php','--projects='+str(projects)],
                   cwd=root,env={**os.environ,'APP_ENV':'testing'},check=True,timeout=240)


def checkout(out):
    """Copy the backend without secrets or data, and refuse to run it as anything but a disposable loopback host."""
    api = out/'formlogic/backend'
    for folder in ('bin','config','database','public','resources','src','tests','vendor'):
        shutil.copytree(BACKEND/folder,api/folder,ignore=shutil.ignore_patterns('.env*','*.log','.phpunit.cache'))
    for name in ('composer.json','composer.lock','phpunit.xml','VERSION'):
        if (BACKEND/name).is_file():
            shutil.copyfile(BACKEND/name,api/name)
    for name in ['scripts/suites/pin-packs.php','scripts/test-workspace.py','scripts/demo-workflows/host.py',
                 'formlogic/ci/router.php','docs/connections/design/connections.json']:
        (out/name).parent.mkdir(exist_ok=True,parents=True)
        shutil.copyfile(ROOT/name,out/name)
    shutil.copytree(SCHEMAS,out/'docs/connections/schemas')
    for path in ['logs','storage/forms','storage/hosted-apps','storage/packs','storage/native-apps','storage/uploads',
                 'storage/pack-screenshots']:
        (api/path).mkdir(parents=True,exist_ok=True)
    (api/PINS).write_bytes(normal(BACKEND/PINS))
    shutil.copyfile(HERE.parent/'candidate-guard.php',api/'config/suite-candidate-guard.php')
    space = 'namespace FormLogic\\Services\\Suites;'
    change(api/'src/Services/Suites/SuitePackage.php',[(space,space+"\nrequire_once dirname(__DIR__,3).'/config/suite-candidate-guard.php';")])


def refused(api):
    """The guard is what keeps this host private, so prove that it stops a production environment."""
    for name in ('public/index.php','bin/suite-worker.php','bin/suite-report.php','bin/suite-migrate.php'):
        result = subprocess.run(['php',name],cwd=api,env={**os.environ,'APP_ENV':'production'},capture_output=True,timeout=20)
        check(result.returncode==1 and b'Local suite trial requires' in result.stdout,'Production environment was not rejected by '+name)


def host(out):
    check(REVIEWED_PINS in normal(BACKEND/'src/Services/Suites/SuitePackage.php').decode(),'Run move-pins.py before assembly')
    checkout(out)
    pins = read(BACKEND/PINS)
    apps = {read(SCHEMAS/(code+'.json'))['slug']:code for code in ADAPTED}
    (out/'candidate-build.json').write_bytes(encoded(dict(scope='Loopback release qualification only',pins=REVIEWED_PINS,
        apps={slug:pins[slug] for slug in sorted(apps)})))
    refresh(out)
    refused(out/'formlogic/backend')
    check_pins(out,out/'catalogue')


def refresh(out):
    """Copy the host code again and turn the private routes on. Packages and pins stay as they are."""
    api = out/'formlogic/backend'
    services = api/'src/Services'
    w = services/'Workspace'
    suites = services/'Suites'
    handoff = services/'Handoffs'
    for name in ['NativeAppVersions.php','SoftnAppTools.php']:
        shutil.copyfile(BACKEND/'src/Services'/name,services/name)
    for folder in ['Workspace','Handoffs','Suites','SuiteSetup']:
        for f in (BACKEND/'src/Services'/folder).glob('*.php'):
            (services/folder).mkdir(exist_ok=True)
            if f.name!='SuitePackage.php':
                shutil.copyfile(f,services/folder/f.name)
    for f in (BACKEND/'src/Controllers').glob('SuiteSetup*.php'):
        shutil.copyfile(f,api/'src/Controllers'/f.name)
    shutil.copytree(BACKEND/'resources/suites/migrations',api/'resources/suites/migrations',dirs_exist_ok=True)
    for name in ['src/Controllers/SuiteController.php','src/Database/SuiteSchema.php']:
        shutil.copyfile(BACKEND/name,api/name)
    for name in ['public/index.php','bin/suite-worker.php','bin/suite-report.php','bin/suite-migrate.php']:
        shutil.copyfile(BACKEND/name,api/name)
        change(api/name,[(HEADER,HEADER+'\n'+GUARD)])
    for f in [HERE/'SuiteSetupTest.php',matrix.HERE/'SuiteHandoffTest.php']:
        shutil.copyfile(f,api/'tests/Integration'/f.name)
    matrix.bundle(api)
    setup(suites/'SuiteRoutes.php')
    authorities(w)
    authority_expiry.host(api)
    # The handoff revision covers the actual PHP bytes used in production.
    # Compile on LF even under a Windows checkout so guarded and packaged code agree.
    for f in [handoff/'SuiteHandoff.php', *(handoff/'private').rglob('*.php')]:
        f.write_bytes(normal(f))
    compiled=json.loads(subprocess.check_output(['php','-d','display_errors=stderr','-d','xdebug.mode=off',
                                                  HERE.parent/'operations/blueprints.php',out]))
    data=encoded(compiled['manifest'])
    (api/'resources/suites/blueprints.v1.json').write_bytes(data)
    change(suites/'SuiteBlueprint.php',[("const HASH = 'uncompiled'", "const HASH = '"+sha(data)+"'")])
    (out/'capabilities.json').write_bytes(encoded(compiled))
    for f in [w/'AcceptedAuthority.php',w/'RequestCatalogue.php',w/'ReleaseInbox.php',suites/'SuiteRoutes.php',handoff/'SuiteHandoff.php']:
        subprocess.run(['php','-l',f],check=True,stdout=subprocess.DEVNULL)


def setup(routes):
    """Say in the suite workspace which of its connections wait for the owner's own release."""
    out="            $out[] = ['id'=>$id,'sourceId'"
    change(routes,[
        ("            } elseif ($cap['ready']) {","""            } elseif ($cap['ready'] && $cap['recipe']===null) {
                if ($suite['state']!=='active' || !in_array($r['state'],['draft','blocked'],true) || $r['link_id']!==null
                    || !hash_equals($r['adapter_revision'],$cap['adapterRevision']))
                    $health=['state'=>'blocked','reason'=>'adapter_revision_changed','ready'=>false];
            } elseif ($cap['ready']) {"""),
        (out,r"""            $health['setupEnabled']=($health['ready']??$cap['ready']) && SuiteFlags::install()
                && \FormLogic\Support\Environment::get('SUITES_OWNER_SETUP')==='1'
                && strlen((string)\FormLogic\Support\Environment::nonEmpty('SUITES_HANDOFF_KEY'))>=32
                && ($cap['recipe']===null || isset(\FormLogic\Services\Workspace\AcceptedAuthority::PLANS[$id]));
"""+out)])


def authorities(w):
    """Register the five owner-release routes. Unlike the trial in authorities/stage.py this is the released form."""
    codes = ['FL-'+n for n in auth.SITE]
    profile = auth.accepted({code:read(SCHEMAS/(code+'.json')) for code in codes},list(AUTH.values()))
    pins = read(BACKEND/PINS)
    for app in profile['apps'].values():
        check((app['version'],app['schema'])==(pins[app['slug']]['version'],pins[app['slug']]['schema']),'Probe the schema of '+app['family'])
    authority = normal(auth.HERE/'AcceptedAuthority.php').decode()
    i = authority.index('        static $profile;')
    j = authority.index('\n    }',i)
    authority = authority[:i]+r"""        $raw=file_get_contents(__DIR__.'/authority.json');
        PolicyFailure::check(hash('sha256',$raw)==='"""+sha(encoded(profile))+r"""');
        $profile=json_decode($raw,true,10,JSON_THROW_ON_ERROR);
        if (\FormLogic\Support\Environment::get('SUITES_OWNER_SETUP')!=='1') $profile['routes']=[];
        return $profile;"""+authority[j:]
    (w/'AcceptedAuthority.php').write_bytes(authority.encode())
    (w/'authority.json').write_bytes(encoded(profile))
    # Reuse the five reviewed adapters, including their exact consent requirements.
    auth.hooks(w)


def main():
    parser=argparse.ArgumentParser(description=__doc__,formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('--out',type=Path,required=True)
    parser.add_argument('--catalogue',type=Path,default=ROOT/'catalogue/apps')
    parser.add_argument('--refresh',action='store_true',help='Rebuild the host of an existing output from the present source')
    args=parser.parse_args()
    out=args.out.resolve()
    check((ROOT/'.git/workspace').resolve() in out.parents,'Expected isolated workspace')
    if args.refresh:
        api=out/'formlogic/backend'
        check((api/'config/suite-candidate-guard.php').is_file() and not (api/'.env').exists()
            and sha((api/PINS).read_bytes())==read(out/'candidate-build.json')['pins']==REVIEWED_PINS,
            'Expected a verified, guarded test host')
        refresh(out)
    else:
        check(not out.exists(),'Supply a fresh path')
        assemble(out,args.catalogue.resolve(strict=True))
        host(out)
    print('Release test host prepared',out,read(out/'candidate-build.json')['pins'])


if __name__=='__main__':
    main()
