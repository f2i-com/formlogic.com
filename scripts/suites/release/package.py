"""Create an offline release delta, without deploying, copying server config or exporting a test checkout."""
import argparse
import json
from pathlib import Path
import subprocess
import zipfile

from build import BACKEND, HERE, ROOT, REVIEWED_PINS, check, encoded, normal, read, sha
from evidence import OUTPUT, validate


def sources(host):
    """What the suite release adds to an ordinary release of this checkout, and the ordinary files it was tried with.

    Packages, pins and adapters are the checkout's own. Only the files compiled by build.py differ from it."""
    api=host/'formlogic/backend'
    marker=read(host/'candidate-build.json')
    data={}
    check((ROOT/'.git/workspace').resolve() in host.parents and not (api/'.env').exists()
          and (api/'config/suite-candidate-guard.php').is_file(),'Expected guarded input')
    pins='resources/suites/pack-pins.json'
    check(marker['pins']==sha(normal(api/pins))==REVIEWED_PINS,'Unexpected package identity')
    # Build release entry points from ordinary reviewed source only. The disposable
    # test bootstrap, guard, test roots, database and test settings stay together.
    for path in [pins,'public/index.php','src/Controllers/SuiteSetupController.php','src/Services/NativeAppVersions.php',
                 'src/Services/SoftnAppTools.php','src/Services/Suites/SuitePackage.php','src/Services/Workspace/ReviewedApps.php',
                 *['src/Services/SuiteSetup/'+f+'.php' for f in ('PairForms','OwnerSetup','AuthorityForms')]]:
        data['formlogic/backend/'+path]=normal(BACKEND/path)
    package='src/Services/Suites/SuitePackage.php'
    for f in [api/'resources/suites/blueprints.v1.json',*sorted((api/'src/Services').rglob('*'))]:
        if f.suffix not in ('.php','.json') or not f.is_file() or f==api/package:
            continue
        path=f.relative_to(host).as_posix()
        if not (ROOT/path).is_file() or normal(ROOT/path)!=normal(f):
            data[path]=normal(f)
    compiled={k.removeprefix('formlogic/backend/') for k in data if not (ROOT/k).is_file() or data[k]!=normal(ROOT/k)}
    check(compiled=={'resources/suites/blueprints.v1.json','src/Services/Suites/SuiteBlueprint.php','src/Services/Suites/SuiteRoutes.php',
        *['src/Services/Workspace/'+f for f in ('AcceptedAuthority.php','authority.json','ReleaseInbox.php','RequestCatalogue.php',
                                                'WorkspaceService.php')],
        *['src/Services/Handoffs/private/'+f for f in ('Rule.php','Guest.php')],
        *['src/Services/Handoffs/private/rules/'+g+'.php' for g in ('Custody','Finance','Learning','Staffing','Time','Transfers')]},
        'Review the files that build.py compiles '+str(sorted(compiled)))
    for path in [HERE.parent/'handoffs/001_grants.sql',HERE/'002_setup.sql']:
        data['migrations/'+path.name]=normal(path)
    ui=BACKEND.parent/'ui/src'
    paths=['lib/api.ts','pages/apps/SuiteSetup.tsx','components/suites/ConnectionReview.tsx',
           'components/suites/SuiteWorkspace.tsx','components/apps/OwnerDecisionFields.tsx',
           'components/apps/ownerDecisions.ts','components/apps/workspaceCandidate.ts','components/apps/workspaceManifests.generated.ts']
    paths.extend(f.relative_to(ui).as_posix() for f in sorted((ui/'components/suites/setup').iterdir())
                 if f.suffix in ('.ts','.tsx','.css') and '.test.' not in f.name)
    for path in paths:
        data['formlogic/ui/src/'+path]=normal(ui/path)
    for slug in sorted(marker['apps']):
        code=slug[:6].upper()
        folder='catalogue/'+code+'/pack/'
        for name in ['install.json','pack.json',slug+'.softn']:
            data[folder+name]=(host/folder/name).read_bytes()
    check(all(b'suite-candidate-guard' not in raw for raw in data.values()),'Unexpected test bootstrap')
    return data


def inventory(host):
    return {name:sha(raw) for name,raw in sorted(sources(host).items())}


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--host',type=Path,required=True)
    parser.add_argument('--out',type=Path,required=True)
    a=parser.parse_args()
    host=a.host.resolve(strict=True)
    out=a.out.resolve()
    check((ROOT/'.git/workspace').resolve() in out.parents and host not in out.parents and not out.exists()
          and out.suffix=='.zip','Choose a fresh private output zip')
    proof=validate(read(OUTPUT))
    data=sources(host)
    check({name:sha(raw) for name,raw in data.items()}==proof['files'],'Requalify changed release bytes')
    check(proof['pins']==REVIEWED_PINS,'Changed package pins')
    for name,raw in data.items():
        if name.endswith('.php'):
            subprocess.run(['php','-l'],input=raw,check=True,stdout=subprocess.DEVNULL)
    data['release-37.json']=OUTPUT.read_bytes()
    for name in ('release-37.md','release-legacy.md','release-authorities.md','release-upgrades.md'):
        data['RELEASE.md' if name=='release-37.md' else name]=normal(ROOT/'docs/suites'/name)
    data['manifest.json']=encoded(dict(format=1,base=subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip(),
        requiresUiBuild=True,enableByDefault=False,pins=REVIEWED_PINS,files={name:sha(raw) for name,raw in sorted(data.items())}))
    out.parent.mkdir(exist_ok=True,parents=True)
    with zipfile.ZipFile(out,'x') as archive:
        for name,raw in sorted(data.items()):
            info=zipfile.ZipInfo(name)
            info.create_system=3
            info.external_attr=0o100644<<16
            archive.writestr(info,raw,compress_type=zipfile.ZIP_DEFLATED,compresslevel=9)
    with zipfile.ZipFile(out) as archive:
        check(sorted(archive.namelist())==sorted(data) and all(archive.read(k)==v for k,v in data.items()),
              'Release archive verification failed')
    print('Verified release delta',len(data),'files',out.stat().st_size,'bytes',sha(out.read_bytes()))


if __name__=='__main__':
    main()
