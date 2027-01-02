"""Reviewed handoffs between 27 pinned apps, on an isolated FormLogic host. No customer access.

The apps carry scripts/suites/handoffs (Guest.php, Rule.php, rules/, 003_handoff.sql) since their packages were
upgraded. Nothing is patched into an app here: the package must hold exactly these files. Only the host is
private, because the release build is what turns the handoff routes on.
"""
import argparse
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys

HERE = Path(__file__).resolve().parent
if __name__ == '__main__':
    sys.path.insert(0, str(HERE.parent))
from authorities.stage import ROOT, BACKEND, SCHEMAS, change, check, encoded, normal, package, read, sha

DESIGN = SCHEMAS.parent / 'design/connections.json'
REPORT = ROOT / 'docs/suites/handoffs.json'
GROUPS = {
    'Time': ['C026','C356','C388','C389','C402'],
    'Learning': ['C218','C220'],
    'Finance': ['C036','C127','C168','C440'],
    'Transfers': ['C145','C165'],
    'Custody': ['C088','C285','C434','C444'],
    'Staffing': ['C282','C442','C447'],
}
RULES = {key: name for name, keys in GROUPS.items() for key in keys}
DESIGNS = {r['id']: r for r in read(DESIGN)['connections'] if r['id'] in RULES}
APPS = sorted({d[k] for d in DESIGNS.values() for k in ('source','destination')})
check(len(DESIGNS) == 20 and len(APPS) == 27, 'Review the handoff inventory')


def inputs():
    paths = [p for p in HERE.rglob('*') if p.suffix in ('.php','.py','.sql')]
    paths.extend([BACKEND/'src/Controllers/SuiteHandoffController.php',BACKEND/'src/Controllers/Concerns/JsonResponseTrait.php'])
    paths.extend(BACKEND / f for f in ('src/Services/NativeAppService.php','src/Services/AppUserService.php',
        'tests/Integration/SpecialistFixture.php','tests/Integration/SuiteReviewerFixture.php',
        'resources/suites/pack-pins.json','resources/suites/catalogue.v1.json','resources/workspace/suite-adapters.v1.json'))
    paths.extend((BACKEND / 'src/Services/Suites').glob('*.php'))
    paths.extend((BACKEND / 'src/Services/Handoffs').glob('*.php'))
    paths.extend((BACKEND / 'src/Services/Workspace').glob('*.php'))
    paths.extend(SCHEMAS / (code+'.json') for code in APPS)
    paths.extend([DESIGN, ROOT / 'scripts/test-workspace.py', HERE.parent / 'authorities/inspect.php',
                  HERE.parent / 'authorities/stage.py'])
    return {p.relative_to(ROOT).as_posix():sha(normal(p)) for p in sorted(paths)}


def guest(files, code):
    """The reviewed handoff code, byte for byte, registered once for the routes this app sends."""
    outgoing = [key for key,d in DESIGNS.items() if d['source']==code]
    src = 'backend/src/handoff/'
    wanted = {src+name:HERE/name for name in ['Rule.php','Guest.php']
              + ['rules/'+g+'.php' for g in sorted({RULES[key] for key in outgoing})]}
    wanted['backend/migrations/003_handoff.sql'] = HERE/'003_handoff.sql'
    check({k for k in files if k.startswith(src)} == wanted.keys()-{'backend/migrations/003_handoff.sql'}, code+' has other handoff files')
    for name,path in wanted.items():
        check(files.get(name)==normal(path), f'{code} has another {name}')
    steps = json.loads(files['manifest.json'])['databases'][0]['migrations']
    check([s['version'] for s in steps if s['file']=='backend/migrations/003_handoff.sql']==[3], code+' migration')
    found = re.findall(r'\\App\\Handoff\\Guest::register\(\$app,\s*([^,]+),\s*(\[[^\]]*\])\)', files['backend/src/AppFactory.php'].decode())
    check(len(found)==1 and json.loads(found[0][1].replace("'",'"'))==outgoing, code+' registers other routes')


def pack(base, out, code):
    info, files, schema = package(base, code)
    guest(files, code)
    dest = out/'catalogue'/code/'pack'
    dest.mkdir(parents=True)
    for name in ('pack.json','install.json',info['softnArchive']):
        shutil.copyfile(base/code/'pack'/name,dest/name)
    return schema


def prepare(out, schemas):
    api = out/'formlogic/backend'
    for p in ['resources','vendor','src','config','database','tests']:
        shutil.copytree(BACKEND/p,api/p,ignore=shutil.ignore_patterns('.env*','*.log'))
    shutil.copy2(BACKEND/'phpunit.xml',api/'phpunit.xml')
    (out/'scripts').mkdir()
    shutil.copy2(ROOT/'scripts/test-workspace.py',out/'scripts/test-workspace.py')
    shutil.copytree(DESIGN.parent,out/'docs/connections/design')
    shutil.copytree(SCHEMAS,out/'docs/connections/schemas')
    pins = read(api/'resources/suites/pack-pins.json')
    found = json.loads(subprocess.check_output(['php',HERE.parent/'authorities/inspect.php',api,out/'catalogue',
        *[item['slug'] for item in schemas.values()]],cwd=out))
    check(found=={slug:pins[slug] for slug in found} and len(found)==len(schemas),'Use the pinned packages')
    bundle(api)
    shutil.copy2(HERE/'SuiteHandoffTest.php',api/'tests/Integration/SuiteHandoffTest.php')


def bundle(api):
    """Give a private host the handoff code. The ordinary checkout has none, so it can never offer these routes."""
    private = api/'src/Services/Handoffs/private'
    (private/'rules').mkdir(parents=True,exist_ok=True)
    for path in [HERE/'Guest.php',HERE/'Rule.php',*(HERE/'rules').glob('*.php')]:
        (private/path.relative_to(HERE)).write_bytes(normal(path))
    # Only the private build can advertise the new permissions. Never enable a legacy recipe.
    change(api/'src/Services/Suites/SuiteRoutes.php',[
        ('        $d = self::localDescriptor($id);',
         '        $candidate = \\FormLogic\\Services\\Handoffs\\SuiteHandoff::capability($id,$sourceVersion,$destinationVersion);\n'
         '        if ($candidate !== null) return $candidate;\n        $d = self::localDescriptor($id);')])


def verify_report(proof,ledger=None):
    check(proof['inputs']==inputs(),'Handoff implementation changed. Repeat the matrix.')
    check(proof['tests']==39 and proof['assertions']>0 and set(proof['cases'])==set(RULES),'Incomplete handoff trial')
    for key,d in DESIGNS.items():
        case = proof['cases'][key]
        for end in ('source','destination'):
            app = read(SCHEMAS/(d[end]+'.json'))
            check(case[end]==d[end] and case[end+'Version']==app['version']
                  and case[end+'Archive']==app['staged_archive_sha256'],f'{key} was tried on another release of {d[end]}')
            if ledger is not None:
                check(ledger[key][end]==d[end],key)
        check(case['fields']==d['fields'] and case['scope']==RULES[key]
              and case['decisions']==(['lookup'] if key=='C442' else ['reviewed','rejected']),key)
    return proof['cases']


def main():
    p=argparse.ArgumentParser(description=__doc__)
    p.add_argument('--out',type=Path)
    p.add_argument('--catalogue',type=Path,default=ROOT/'catalogue/apps')
    p.add_argument('--only',action='append',choices=RULES)
    p.add_argument('--record',action='store_true')
    p.add_argument('--check',action='store_true')
    args=p.parse_args()
    if args.check:
        check(not args.only and not args.record,'Check all records')
        print('Verified private handoffs',*verify_report(read(REPORT)))
        return
    check(args.out and not (args.record and args.only),'Choose a new output path')
    out=args.out.resolve()
    check((ROOT/'.git/workspace').resolve() in out.parents and not out.exists(),'Use a fresh disposable output folder')
    initial=inputs()
    selected=list(dict.fromkeys(args.only or DESIGNS))
    subprocess.run(['php',HERE/'check.php',*selected],cwd=ROOT,check=True,
                   env=dict(os.environ,FORMLOGIC_TEST_CATALOGUE=str(args.catalogue.resolve())))
    schemas={c:pack(args.catalogue.resolve(),out,c) for c in sorted({DESIGNS[key][k] for key in selected
                                                                  for k in ('source','destination')})}
    prepare(out,schemas)
    env=dict(os.environ,FORMLOGIC_SPECIALIST_PROJECTS='1',FORMLOGIC_TEST_CATALOGUE=str(out/'catalogue'),
             FORMLOGIC_HANDOFF_ROOT=str(HERE),FORMLOGIC_HANDOFF_IDS=','.join(selected))
    cmd=[sys.executable,'-B','scripts/test-workspace.py','--projects',str(out/'catalogue'),
         'tests/Integration/SuiteHandoffTest.php','--','--fail-on-warning','--fail-on-skipped']
    lines=[]
    with subprocess.Popen(cmd,cwd=out,env=env,stdout=subprocess.PIPE,stderr=subprocess.STDOUT) as result:
        for line in result.stdout:
            lines.append(line.decode('utf8',errors='replace').rstrip())
            print(lines[-1],flush=True)
        check(result.wait()==0,'Installed handoff tests failed')
    raw='\n'.join(lines)
    tests=re.search(r'OK \((\d+) tests?, (\d+) assertions\)\s*$',raw)
    markers=re.findall(r'^Handoff proof (C\d{3}) (reviewed|rejected|lookup)\s*$',raw,re.M)
    expected=[(k,op) for k in selected for op in (['lookup'] if k=='C442' else ['reviewed','rejected'])]
    check(tests and int(tests[1])==len(expected) and sorted(markers)==sorted(expected),'Incomplete decisions')
    if args.record:
        cases={}
        for key,d in DESIGNS.items():
            cases[key]=dict(fields=d['fields'],scope=RULES[key],decisions=[o for k,o in expected if k==key])
            for end in ('source','destination'):
                cases[key][end]=d[end]
                cases[key][end+'Version']=schemas[d[end]]['version']
                cases[key][end+'Archive']=schemas[d[end]]['staged_archive_sha256']
        proof=dict(scope='Pinned packages on a private host. Synthetic owner attestations. Review receipts and one read-only lookup.',
                   inputs=initial,cases=cases,tests=len(expected),assertions=int(tests[2]))
        verify_report(proof)
        REPORT.write_bytes(encoded(proof))


if __name__=='__main__':
    main()
