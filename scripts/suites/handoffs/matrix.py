"""Versioned, opt-in SoftN handoffs on an isolated FormLogic host. No live catalogue or customer access."""
import argparse
import io
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import zipfile

HERE = Path(__file__).resolve().parent
if __name__ == '__main__':
    sys.path.insert(0, str(HERE.parent))
from authorities.stage import ROOT, BACKEND, SCHEMAS, backend, change, check, encoded, normal, read, sha

DESIGN = SCHEMAS.parent / 'design/connections.json'
REPORT = ROOT / 'docs/suites/handoffs.json'
VERSION = '1.0.2'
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
    paths = [p for p in HERE.rglob('*') if p.suffix in ('.php','.py','.sql') and p.name!='upgrade.php']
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


def pack(base, out, code):
    schema = read(SCHEMAS / (code+'.json'))
    origin = base / code / 'pack'
    info, install = read(origin/'pack.json'), read(origin/'install.json')
    name = info['softnArchive']
    check(name.endswith('.softn') and Path(name).name == name and info['slug'] == schema['slug'], code)
    raw = (origin / name).read_bytes()
    check(sha(raw) == info['softnArchiveSha256'] == schema['staged_archive_sha256'], code)
    with zipfile.ZipFile(io.BytesIO(raw)) as z:
        files = {k:z.read(k) for k in z.namelist() if not k.endswith('/')}
    check(backend(files) == schema['backend_sha256'] and all(
        sha(files[f]) == h for f,h in schema['sql'].items()), code)
    manifest = json.loads(files['manifest.json'])
    db = manifest['databases'][0]
    check(info['version'] == schema['version'] == install['packMeta']['version'] == manifest['version'] == '1.0.0'
          and db['schemaVersion'] == schema['schema_version'] == 2, code)
    info['version'] = install['packMeta']['version'] = manifest['version'] = VERSION
    db['schemaVersion'] = 3
    sql = 'backend/migrations/003_handoff.sql'
    db['migrations'].append(dict(version=3,file=sql,description='Scoped suite owner releases and review receipts'))
    files['manifest.json'] = encoded(manifest)
    files[sql] = normal(HERE/'003_handoff.sql')
    src = 'backend/src/'
    outgoing = [key for key,d in DESIGNS.items() if d['source']==code]
    for file in ['Rule.php','Guest.php'] + ['rules/'+g+'.php' for g in sorted({RULES[key] for key in outgoing})]:
        files[src+'handoff/'+file] = normal(HERE/file)
    factory = src+'AppFactory.php'
    text = files[factory].decode()
    marker = 'return $app;' if 'return $app;' in text else 'return ['
    check(text.count(marker)==1, code)
    singleton = 'Db::shared()' if code=='FL-091' else '$db'
    text = text.replace(marker,"require_once __DIR__ . '/handoff/Guest.php';\n        "+
        "\\App\\Handoff\\Guest::register($app, "+singleton+", "+json.dumps(outgoing)+");\n        "+marker)
    if code=='FL-167':
        repo = src+'LogbookRepository.php'
        check(files[repo].count(b'$targetVersion = 2;')==1,code)
        files[repo] = files[repo].replace(b'$targetVersion = 2;', b'$targetVersion = 3;')
    elif code=='FL-164':
        check('const SCHEMA_VERSION = 2;' in text,code)
        text = text.replace('const SCHEMA_VERSION = 2;', 'const SCHEMA_VERSION = 3;')
    elif '$targetVersion = 2;' in text:
        text = text.replace('$targetVersion = 2;', '$targetVersion = 3;')
    else:
        text,n = re.subn(r"('/migrations'|\$migrationsDir)(,\s*)2,",r'\1\g<2>3,',text)
        check(n==1,code)
    files[factory] = text.encode()
    blob = io.BytesIO()
    with zipfile.ZipFile(blob,'w') as z:
        for path,raw in sorted(files.items()):
            entry = zipfile.ZipInfo(path)
            entry.create_system = 3
            z.writestr(entry,raw,compress_type=zipfile.ZIP_DEFLATED,compresslevel=9)
    dest = out/'catalogue'/code/'pack'
    dest.mkdir(parents=True)
    info['softnArchiveSha256'] = sha(blob.getvalue())
    (dest/name).write_bytes(blob.getvalue())
    (dest/'pack.json').write_bytes(encoded(info))
    (dest/'install.json').write_bytes(encoded(install))
    return dict(schema,version=VERSION,schema_version=3,backend_sha256=backend(files),
                staged_archive_sha256=info['softnArchiveSha256'])


def prepare(out, schemas):
    api = out/'formlogic/backend'
    for p in ['resources','vendor','src','config','database','tests']:
        shutil.copytree(BACKEND/p,api/p,ignore=shutil.ignore_patterns('.env*','*.log'))
    shutil.copy2(BACKEND/'phpunit.xml',api/'phpunit.xml')
    (out/'scripts').mkdir()
    shutil.copy2(ROOT/'scripts/test-workspace.py',out/'scripts/test-workspace.py')
    shutil.copytree(DESIGN.parent,out/'docs/connections/design')
    tests = out/'docs/connections/schemas'
    tests.mkdir()
    for code,item in schemas.items():
        (tests/(code+'.json')).write_bytes(encoded(item))
    pins = api/'resources/suites/pack-pins.json'
    new = json.loads(subprocess.check_output(['php',HERE.parent/'authorities/inspect.php',api,out/'catalogue',
        *[item['slug'] for item in schemas.values()]],cwd=out))
    prior = read(pins)
    for slug,record in new.items():
        check(record['version']==VERSION and record['schema']==3 and prior[slug]['schema']==2,slug)
    old = sha(normal(pins))
    pins.write_bytes(encoded({**prior, **new}))
    change(api/'src/Services/Suites/SuitePackage.php',[(old,sha(pins.read_bytes()))])
    private = api/'src/Services/Handoffs/private'
    private.mkdir()
    for name in ['Guest.php','Rule.php']:
        (private/name).write_bytes(normal(HERE/name))
    shutil.copytree(HERE/'rules',private/'rules')
    # Only the private build can advertise the new permissions. Never enable a legacy recipe.
    change(api/'src/Services/Suites/SuiteRoutes.php',[
        ('        $d = self::localDescriptor($id);',
         '        $candidate = \\FormLogic\\Services\\Handoffs\\SuiteHandoff::capability($id,$sourceVersion,$destinationVersion);\n'
         '        if ($candidate !== null) return $candidate;\n        $d = self::localDescriptor($id);')])
    shutil.copy2(HERE/'SuiteHandoffTest.php',api/'tests/Integration/SuiteHandoffTest.php')


def verify_report(proof,ledger=None):
    check(proof['inputs']==inputs(),'Handoff implementation changed. Repeat the matrix.')
    check(proof['tests']==39 and proof['assertions']>0 and set(proof['cases'])==set(RULES),'Incomplete handoff trial')
    for key,d in DESIGNS.items():
        case = proof['cases'][key]
        for end in ('source','destination'):
            check(case[end]==d[end] and case[end+'Version']==VERSION and re.fullmatch('[a-f0-9]{64}',case[end+'Archive']),key)
            if ledger is not None:
                check(ledger[key][end]==d[end],key)
        check(case['fields']==d['fields'] and case['scope']==RULES[key]
              and case['decisions']==(['lookup'] if key=='C442' else ['reviewed','rejected']),key)
    return proof['cases']


def main():
    p=argparse.ArgumentParser(description=__doc__)
    p.add_argument('--out',type=Path)
    p.add_argument('--catalogue',type=Path)
    p.add_argument('--only',action='append',choices=RULES)
    p.add_argument('--record',action='store_true')
    p.add_argument('--check',action='store_true')
    args=p.parse_args()
    if args.check:
        check(not args.only and not args.record,'Check all records')
        print('Verified private handoffs',*verify_report(read(REPORT)))
        return
    check(args.out and args.catalogue and not (args.record and args.only),'Choose a new output path and catalogue')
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
                cases[key][end+'Version']=VERSION
                cases[key][end+'Archive']=schemas[d[end]]['staged_archive_sha256']
        proof=dict(scope='Local candidate pairs. Synthetic owner attestations. Review receipts and one read-only lookup.',
                   inputs=initial,cases=cases,tests=len(expected),assertions=int(tests[2]))
        verify_report(proof)
        REPORT.write_bytes(encoded(proof))


if __name__=='__main__':
    main()
