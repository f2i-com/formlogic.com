"""Assemble all 37 adapters into one isolated FormLogic checkout. Never touch installed projects."""
import argparse
import io
import json
from pathlib import Path
import re
import runpy
import shutil
import subprocess
import sys
import zipfile

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE.parent))
from authorities import stage as auth
from authorities.stage import ROOT, BACKEND, SCHEMAS, backend, change, check, encoded, normal, read, sha
from handoffs import matrix
from release import authority_expiry, families, legacy_merge

LEGACY = {'FL-'+n for n in ['001','111','112','113','115','116','117']}
AUTH = {'FL-'+k:v[1] for k,v in auth.CASES.items()}
BOTH = {'FL-117','FL-125'}
REVIEWED_PINS = '36206798c08a661f4bc64b52864570b67ea5be55abc47bdaa86c3827e29e7794'


def files(pack):
    meta = read(pack/'pack.json')
    name = meta['softnArchive']
    check(name == meta['slug']+'.softn' and re.fullmatch('[a-z0-9-]+',meta['slug']), name)
    raw = (pack/name).read_bytes()
    check(sha(raw)==meta['softnArchiveSha256'], name)
    with zipfile.ZipFile(io.BytesIO(raw)) as archive:
        return {k:archive.read(k) for k in archive.namelist() if not k.endswith('/')}


def combine(out, legacy, code, schema):
    pack = out/'catalogue'/code/'pack'
    info, install = read(pack/'pack.json'), read(pack/'install.json')
    data = files(pack)
    manifest = json.loads(data['manifest.json'])
    db = manifest['databases'][0]
    if code=='FL-117':
        repo = 'backend/src/StandbyRepository.php'
        original = files(legacy/code/'pack')
        check(backend(original)==legacy_merge.PILOT_BACKEND, 'Review standby upgrade')
        data[repo] = original[repo]
    else:
        sql = 'backend/migrations/004_authority.sql'
        data[sql] = normal(auth.HERE/code/'003_authority.sql')
        data['backend/src/SuiteAuthority.php'] = normal(auth.HERE/code/'SuiteAuthority.php')
        db['migrations'].append(dict(version=4,file=sql,description='Explicit scoped owner evidence'))
        db['schemaVersion'] = 4
        factory = 'backend/src/AppFactory.php'
        marker = '$db = Db::shared();'
        source,count = re.subn(r"('/migrations',\s*)3,",r'\g<1>4,',data[factory].decode())
        check(count==1 and source.count(marker)==1, 'Review FL-125 migration sequence')
        data[factory] = source.replace(marker,marker + "\n        require_once __DIR__ . '/SuiteAuthority.php';\n"
                                           "        \\App\\SuiteAuthority::register($app, $db);").encode()
    info['version'] = install['packMeta']['version'] = manifest['version'] = '1.0.3'
    data['manifest.json'] = encoded(manifest)
    blob = io.BytesIO()
    with zipfile.ZipFile(blob,'w') as z:
        for path,raw in sorted(data.items()):
            entry = zipfile.ZipInfo(path)
            entry.create_system = 3
            z.writestr(entry,raw,compress_type=zipfile.ZIP_DEFLATED,compresslevel=9)
    info['softnArchiveSha256'] = sha(blob.getvalue())
    (pack/info['softnArchive']).write_bytes(blob.getvalue())
    (pack/'pack.json').write_bytes(encoded(info))
    (pack/'install.json').write_bytes(encoded(install))
    return dict(schema,version='1.0.3',schema_version=db['schemaVersion'],backend_sha256=backend(data),
                staged_archive_sha256=info['softnArchiveSha256'])


def assemble(out, base, legacy):
    projects = {p.parent.parent.name for p in base.glob('*/pack/pack.json')}
    check(projects=={'FL-%03d'%i for i in range(1,251)}|{'DogWalking','FoodOrders'},'Expected 252 projects')
    schemas = {}
    for code in sorted(projects):
        source = (legacy if code in LEGACY else base)/code/'pack'
        dest = out/'catalogue'/code/'pack'
        if code in matrix.APPS:
            schema = matrix.pack(base,out,code)
            schemas[code] = combine(out,legacy,code,schema) if code in BOTH else schema
        elif code in AUTH:
            schemas[code] = auth.prepare(base,out,code[3:])
        else:
            info = read(source/'pack.json')
            check(re.fullmatch('[a-z0-9-]+',info['slug']) and info['softnArchive']==info['slug']+'.softn',code)
            dest.mkdir(parents=True)
            for name in ['pack.json','install.json',info['softnArchive']]:
                shutil.copyfile(source/name,dest/name)
            if code in LEGACY:
                data = files(dest)
                db = json.loads(data['manifest.json'])['databases'][0]
                schemas[code] = dict(read(SCHEMAS/(code+'.json')),version=info['version'],
                    schema_version=db['schemaVersion'],backend_sha256=backend(data),
                    staged_archive_sha256=info['softnArchiveSha256'])
        for name in ['preview-desktop.jpg','preview-mobile.jpg']:
            if (base/code/'pack'/name).is_file():
                shutil.copyfile(base/code/'pack'/name,dest/name)
    check(len(schemas)==37 and set(schemas)==set(matrix.APPS)|LEGACY|AUTH.keys(), 'Candidate coverage')
    return schemas


def host(out, schemas):
    api = out/'formlogic/backend'
    checkout = runpy.run_path(str(HERE.parent/'stage-candidates.py'))['checkout']
    pins = read(BACKEND/'resources/suites/pack-pins.json')
    legacy = read(BACKEND/'tests/fixtures/suites/candidates.json')
    changes = json.loads(subprocess.check_output(['php',auth.HERE/'inspect.php',BACKEND,out/'catalogue',
                         *[s['slug'] for s in schemas.values()]],cwd=out))
    for code,s in schemas.items():
        slug = s['slug']
        pin = changes[slug]
        check(pin['version']==s['version'] and pin['schema']==s['schema_version'],slug)
        if code in LEGACY-BOTH:
            check(pin==legacy[slug],slug)
    data = encoded({**pins,**changes})
    check(sha(data)==REVIEWED_PINS,'Review changed suite release before assembly')
    checkout.__globals__['COMBINED'] = sha(data)
    public = checkout(out,data)
    for code,s in schemas.items():
        (out/'docs/connections/schemas'/(code+'.json')).write_bytes(encoded(s))
    (out/'candidate-build.json').write_bytes(encoded(dict(scope='Loopback release qualification only',
        pins=sha(data),public=public,changes=changes)))
    refresh(out,schemas)
    checkout.__globals__['check_pins'](out,out/'catalogue')


def refresh(out,schemas):
    # A browser hint only. Full package identity is verified independently by FormLogic.
    hints = BACKEND.parent/'ui/src/components/apps/workspaceRelease.generated.ts'
    rows = [json.loads(line.strip().rstrip(',')) for line in normal(hints).decode().splitlines() if line.startswith('  [')]
    expected = [[s['slug'],s['version'],s['schema_version'],'id' if s.get('manifest_id') else 'slug',False]
                for code,s in sorted(schemas.items()) if code not in LEGACY-BOTH]
    check(rows==expected,'Review workspace visibility hints')
    api = out/'formlogic/backend'
    services = api/'src/Services'
    w = services/'Workspace'
    suites = services/'Suites'
    handoff = services/'Handoffs'
    private = handoff/'private'
    private.mkdir(exist_ok=True)
    for name in ['NativeAppVersions.php','SoftnAppTools.php']:
        shutil.copyfile(BACKEND/'src/Services'/name,services/name)
    for name in ['Guest.php','Rule.php']:
        (private/name).write_bytes(normal(matrix.HERE/name))
    shutil.copytree(matrix.HERE/'rules',private/'rules',dirs_exist_ok=True)
    for folder in ['Workspace','Handoffs','Suites','SuiteSetup']:
        for f in (BACKEND/'src/Services'/folder).glob('*.php'):
            (services/folder).mkdir(exist_ok=True)
            if f.name!='SuitePackage.php':
                shutil.copyfile(f,services/folder/f.name)
    for f in (BACKEND/'src/Controllers').glob('SuiteSetup*.php'):
        shutil.copyfile(f,api/'src/Controllers'/f.name)
    entry = api/'public/index.php'
    shutil.copyfile(BACKEND/'public/index.php',entry)
    header = 'declare(strict_types=1);'
    change(entry,[(header,header+"\nrequire_once dirname(__DIR__).'/config/suite-candidate-guard.php';")])
    if (HERE/'SuiteSetupTest.php').is_file():
        shutil.copyfile(HERE/'SuiteSetupTest.php',api/'tests/Integration/SuiteSetupTest.php')
    shutil.copyfile(matrix.HERE/'SuiteHandoffTest.php',api/'tests/Integration/SuiteHandoffTest.php')
    change(api/'tests/Integration/SuiteHandoffTest.php',[
        ("self::assertSame(3,(int)$db->query('PRAGMA user_version')",
         "self::assertSame($id==='C165' && $db===$right?4:3,(int)$db->query('PRAGMA user_version')")])
    legacy_merge.host(api,schemas)
    change(handoff/'SuiteHandoff.php',[
        ('$source!==self::VERSION || $destination!==self::VERSION',
         "$source!==($id==='C168'?'1.0.3':self::VERSION) || $destination!==($id==='C165'?'1.0.3':self::VERSION)"),
        ('$pair[$ik],self::VERSION]', '$pair[$ik],$pin[\'version\']]'),
        ("$pin['version']===self::VERSION && $pin['schema']===3",
         "$pin['version']===$pair[$side==='source'?'av':'bv'] && $pin['schema']===($d[$side]==='FL-125'?4:3)"),
        ("'PRAGMA user_version')->fetchColumn()===3","'PRAGMA user_version')->fetchColumn()===($route==='C165' && $db===$b?4:3)")])
    change(suites/'SuiteRoutes.php',[
        ('        $d = self::localDescriptor($id);',
         '        $candidate = \\FormLogic\\Services\\Handoffs\\SuiteHandoff::capability($id,$sourceVersion,$destinationVersion);\n'
         '        if ($candidate !== null) return $candidate;\n        $d = self::localDescriptor($id);'),
        ('        $additional = match ($id) {', '        $additional = match ($id) {\n'+''.join(
            "            '"+route+"' => ['source'=>'"+schemas[code]['version']+"','destination'=>'1.0.0'],\n"
            for code,route in AUTH.items()))])
    authorities(w,schemas)
    authority_expiry.host(api)
    compatible(services,schemas)
    families.host(api,schemas)
    # The handoff revision covers the actual PHP bytes used in production.
    # Compile on LF even under a Windows checkout so guarded and packaged code agree.
    for f in [handoff/'SuiteHandoff.php', *private.rglob('*.php')]:
        f.write_bytes(normal(f))
    shutil.copytree(BACKEND/'resources/suites/migrations',api/'resources/suites/migrations',dirs_exist_ok=True)
    for f in [BACKEND/'bin/suite-worker.php',BACKEND/'bin/suite-report.php',BACKEND/'bin/suite-migrate.php',
              BACKEND/'src/Controllers/SuiteController.php',
              BACKEND/'src/Database/SuiteSchema.php']:
        shutil.copyfile(f,api/f.relative_to(BACKEND))
        if f.parent==BACKEND/'bin':
            change(api/f.relative_to(BACKEND),[(header,header+"\nrequire_once dirname(__DIR__).'/config/suite-candidate-guard.php';")])
    compiled=json.loads(subprocess.check_output(['php','-d','display_errors=stderr','-d','xdebug.mode=off',
                                                  HERE.parent/'operations/blueprints.php',out]))
    data=encoded(compiled['manifest'])
    (api/'resources/suites/blueprints.v1.json').write_bytes(data)
    change(suites/'SuiteBlueprint.php',[("const HASH = 'uncompiled'", "const HASH = '"+sha(data)+"'")])
    (out/'capabilities.json').write_bytes(encoded(compiled))
    for f in [*w.glob('*.php'),suites/'SuiteRoutes.php',handoff/'SuiteHandoff.php']:
        if f.name in ('AcceptedAuthority.php','ReviewedReader.php','RequestCatalogue.php','ReleaseInbox.php','SuiteRoutes.php','SuiteHandoff.php'):
            subprocess.run(['php','-l',f],check=True,stdout=subprocess.DEVNULL)


def compatible(services,schemas):
    # Preserve the established app family, picker SQL and consent rules. Only the
    # exact assembled backends can supply the additional handoff tables.
    workspace = services/'Workspace'
    handoffs = {code:schemas[code] for code in sorted(schemas) if code in matrix.APPS and code not in BOTH}
    upgrades = ''.join("            '"+code+"'=>['"+item['version']+"',"+str(item['schema_version'])+",'"+
                       item['backend_sha256']+"'],\n" for code,item in handoffs.items())
    pack = workspace/'RequestCatalogue.php'
    marker = '    public static function pack(string $code): array\n    {'
    change(pack,[(marker,
        '    public const UPGRADES=[\n'+upgrades+'    ];\n\n'+marker+"""
        $p=self::originalPack($code);
        if ($p && isset(self::UPGRADES[$code])) [$p['version'],$p['schema'],$p['hash']]=self::UPGRADES[$code];
        return $p;
    }

    private static function originalPack(string $code): array
    {"""),
        ('        foreach ($packs as $code=>$pack) {',"""        foreach ($packs as $code=>$pack) {
            if (isset(self::UPGRADES[$code])) [$pack['version'],$pack['schema']]=self::UPGRADES[$code];""")])
    marker='        $reviewedBackend=self::BACKENDS[$code];'
    change(workspace/'ReviewedReader.php',[(marker,marker+"""
        if (isset(RequestCatalogue::UPGRADES[$code])) {
            [$version,$schema,$reviewedBackend]=RequestCatalogue::UPGRADES[$code];
        }""")])
    routes = services/'Suites/SuiteRoutes.php'
    release = read(BACKEND/'resources/suites/catalogue.v1.json')
    pins = read(services.parents[1]/'resources/suites/pack-pins.json')
    pairs=[]
    for route,d in release['routes'].items():
        if route in matrix.RULES or route in AUTH.values() or not {d['source'],d['destination']}.intersection(handoffs.keys() | AUTH.keys()):
            continue
        versions=[pins[release['apps'][d[end]]['slug']]['version'] for end in ('source','destination')]
        pairs.append("            ['"+route+"','"+versions[0]+"','"+versions[1]+"'],\n")
    marker='        $cause = match (true) {'
    out="            $out[] = ['id'=>$id,'sourceId'"
    change(routes,[(marker,"        if (in_array([$id,$sourceVersion,$destinationVersion], [\n"+''.join(pairs)+
        "        ],true)) $additional=$versions;\n"+marker),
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


def authorities(w,schemas):
    profile = {'routes':list(AUTH.values()),'apps':{}}
    for n,site in auth.SITE.items():
        code = 'FL-'+n
        s = schemas.get(code) or read(SCHEMAS/(code+'.json'))
        profile['apps'][code] = dict(manifest=s['manifest_id'],family=code,slug=s['slug'],version=s['version'],
            schema=s['schema_version'],hash=s['backend_sha256'],settings='app_settings' if n=='129' else 'settings',site=site)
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
    change(w / 'RequestCatalogue.php', [
        ('        if (SuiteFlags::reviewInbox() && isset(DutyReview::packs()[$code]))',
         '        if (isset(AcceptedAuthority::packs()[$code])) return AcceptedAuthority::packs()[$code];\n'
         '        if (SuiteFlags::reviewInbox() && isset(DutyReview::packs()[$code]))'),
        ('        return $cache=$packs;', '        return $cache=AcceptedAuthority::packs()+$packs;')])
    change(w / 'ReleaseInbox.php', [
        ('    public const PLANS=[', '    public const PLANS=AcceptedAuthority::PLANS+['),
        ('return isset(self::PLANS[$id]) && SuiteFlags::releaseReview();',
         'return isset(self::PLANS[$id]) && AcceptedAuthority::ready($id) && SuiteFlags::releaseReview();'),
        ("        $keys=['confirmedRelease'];", "        $keys=['confirmedRelease'];\n"
         "        if ($id==='C075') $keys[]='checkPeriodConfirmed';\n        if (in_array($id,['C253','C176','C260'],true)) $keys[]='confirmedPrivate';"),
        ('$sql=$source?self::source($id):self::destination($id);',
         '$sql=AcceptedAuthority::query($id,$source) ?? ($source?self::source($id):self::destination($id));'),
        ("        $entry=$this->verifyContext(", "        if (isset(AcceptedAuthority::PLANS[$id])) {\n"
         "            $entry=$this->verifyContext($id,$read,AcceptedAuthority::context($id,$c,$p),$fields);\n"
         "            return AcceptedAuthority::project($entry,$c,$p,$op,$read,$a,$b);\n        }\n"
         "        $entry=$this->verifyContext("),
    ])
    marker = '        // The maintenance and conference patch releases only changed the UI.'
    change(w/'ReviewedReader.php',[(read(SCHEMAS/(code+'.json'))['backend_sha256'],schemas[code]['backend_sha256'])
        for code in AUTH]+[(marker,''.join(
        f"        if ($code==='{code}') [$version,$schema]=['{schemas[code]['version']}',{schemas[code]['schema_version']}];\n"
        for code in AUTH)+marker)])


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--out',type=Path,required=True)
    parser.add_argument('--catalogue',type=Path)
    parser.add_argument('--legacy',type=Path)
    parser.add_argument('--refresh',action='store_true')
    args=parser.parse_args()
    out=args.out.resolve()
    check((ROOT/'.git/workspace').resolve() in out.parents,'Expected isolated workspace')
    if args.refresh:
        api=out/'formlogic/backend'
        check((api/'config/suite-candidate-guard.php').is_file() and not (api/'.env').exists()
            and sha((api/'resources/suites/pack-pins.json').read_bytes())==read(out/'candidate-build.json')['pins']==REVIEWED_PINS,
            'Expected a verified, guarded test host')
        refresh(out,{k:read(out/'docs/connections/schemas'/(k+'.json')) for k in set(matrix.APPS)|LEGACY|AUTH.keys()})
    else:
        check(not out.exists() and args.catalogue and args.legacy,'Supply a fresh path and both catalogues')
        host(out,assemble(out,args.catalogue.resolve(strict=True),args.legacy.resolve(strict=True)))
    print('Unified release trial prepared',out,read(out/'candidate-build.json')['pins'])


if __name__=='__main__':
    main()
