"""Strict opt-in guest compatibility for an assembled private release only."""
from hashlib import sha256
import json
from pathlib import Path
import zipfile

ROOT = Path(__file__).resolve().parents[3]
STANDBY = 'fl-117-heavy-equipment-standby'
PILOT_BACKEND = 'e084895259d574c0812c06168dd5b79ccf34cbf016881f3bc154306a78e1c475'
# The reviewed 1.0.1 StandbyRepository plus the reviewed C168 guest action.
MERGED_BACKEND = '12b644073e20e4bd10a200fadffe48f7f6102e63ad920e144f91971990d6bcf4'
VERSION = '1.0.3'
FACTORY = {
    'FL-091': ('fl-091-factory-work-orders-routing', '343702a890f4c1ac0807fd2337f3f24af73174abd3a1a25298d8fd671983f78d'),
    'FL-242': ('fl-242-online-quotes-options', '6840944e9e0ad6e252106f2acd4f0564e32b1502b01da79956b78184c6af3942'),
    'FL-250': ('fl-250-job-profitability-review', '7499154f4ee95663225eaeee2e191872bff16e4add2565c3a19b06eec09c60d3'),
}
APPS = {
    # slug, version, schema, reviewed PHP source digest, new family, previous family, retained readers
    'FL-001': ('fl-001-equipment-hire', '1.1.1', 3, '149fea0e995b45edbe4465170acf0608767f7f82b0d374d88aa97a47bd2e2924',
               'kitHire', 'hire', ('C002','C003','C248','C303','C304')),
    'FL-111': ('fl-111-mine-shift-handover', '1.0.1', 2, 'ad6fb8e8e529d7e6d558c6db1e77566f847a9e8d4b582d55ae10c2f2ad53e9e2',
               'shift', 'FL-111', ('C370',)),
    'FL-112': ('fl-112-quarry-weighbridge-dockets', '1.0.1', 2, 'adbc25a656a5932b18a967da9936bb7c1f01f913a7870b9a02170dc7904fc195',
               'weighbridge', 'FL-112', ('C163',)),
    'FL-113': ('fl-113-mining-component-rebuilds', '1.0.2', 3, 'be7de2a2ccf696e5dc685f295cd5eedcb84ba7c01a2c6b5d2884dbafba1c7c11',
               'rebuild', 'FL-113', ('C164',)),
    'FL-115': ('fl-115-ore-stockpile-reconciliation', '1.0.1', 2, 'd6325ca478070f7cf54c8c85e4c7e7405d48ae5d758fdacbfa9c0158ed6ef363',
               'stockpile', 'FL-115', ('C166',)),
    'FL-116': ('fl-116-haul-road-maintenance', '1.0.1', 2, 'ee59379432d9719ef9694fb552fe00f86e8636d9c43951dfc575b7e79078d3b1',
               'road', 'FL-116', ('C167','C373')),
    'FL-117': (STANDBY, VERSION, 3, MERGED_BACKEND, 'standby', 'FL-117', ('C167',)),
}


def check(condition, message):
    if not condition:
        raise ValueError(message)


def backend(archive):
    files = {k: archive.read(k).decode('utf8') for k in sorted(archive.namelist())
             if k.startswith('backend/') and not k.endswith('/')}
    return sha256(json.dumps(files, separators=(',', ':')).replace('/', '\\/').encode()).hexdigest()


def merged(api, schema):
    """Validate against an independently reviewed backend digest, not just the supplied metadata."""
    pins = json.loads((api / 'resources/suites/pack-pins.json').read_bytes())
    pin = pins[STANDBY]
    check(schema['version'] == pin['version'] == VERSION and schema['schema_version'] == pin['schema'] == 3
          and schema['backend_sha256'] == MERGED_BACKEND and schema['slug'] == STANDBY, 'Review FL-117 identity')
    pack = api.parents[1] / 'catalogue/FL-117/pack'
    info = json.loads((pack / 'pack.json').read_bytes())
    name = STANDBY + '.softn'
    check(info['softnArchive'] == name and info['slug'] == STANDBY and info['version'] == VERSION
          and sha256((pack / name).read_bytes()).hexdigest() == info['softnArchiveSha256'] == schema['staged_archive_sha256'],
          'Review FL-117 archive')
    with zipfile.ZipFile(pack / name) as archive:
        manifest = json.loads(archive.read('manifest.json'))
        db = manifest['databases'][0]
        check(len(set(archive.namelist())) == len(archive.namelist()) and backend(archive) == MERGED_BACKEND
              and manifest['id'] == STANDBY and manifest['version'] == VERSION and 'workspace' not in manifest
              and manifest['backend']['entry'] == 'backend/index.php' and manifest['backend']['runtime'] == 'php'
              and db['schemaVersion'] == 3 and db['seedSql'] == 'backend/schema.sql'
              and [(v['version'], v['file']) for v in db['migrations']] == [
                  (2, 'backend/migrations/002_shift_targets_and_standby_claims.sql'),
                  (3, 'backend/migrations/003_handoff.sql')], 'Review FL-117 guest and migration order')


def host(api: Path, schemas: dict):
    """Edit only the isolated host. Preserve the original 1.0.1 and 1.0.0 gates."""
    api = api.resolve(strict=True)
    check(api.is_relative_to((ROOT / '.git/workspace').resolve())
          and api.parts[-2:] == ('formlogic', 'backend') and not (api / '.env').exists(),
          'Expected a disposable release checkout')
    merged(api, schemas['FL-117'])
    services = api / 'src/Services'
    workspace = services / 'Workspace'
    approved = json.loads((api / 'resources/workspace/reviewed-backends.json').read_bytes())
    check(approved[STANDBY] == PILOT_BACKEND, 'Review the original standby adapter')
    identity = """    public static function mergedStandby(array $manifest): bool
    {
        return ($manifest['id']??null)==='fl-117-heavy-equipment-standby'
            && ($manifest['version']??null)==='1.0.3' && !array_key_exists('workspace',$manifest)
            && ($manifest['databases'][0]['schemaVersion']??null)===3
            && ($manifest['backend']['runtime']??null)==='php'
            && ($manifest['backend']['entry']??null)==='backend/index.php';
    }

"""
    signature = '    public static function identity(array $manifest, ?string $appId=null): ?string\n    {\n'
    review = "        if (ShiftAssessment::reviewed($manifest)) $reviewed[$manifest['id']]=ShiftAssessment::candidate()['backend'];"
    reason = "        $cause = match (true) {"
    # Exact endpoints only. C371 also has a reviewed 1.0.2 → 1.0.1 pair.
    extra = """        if (in_array([$id,$sourceVersion,$destinationVersion], [
            ['C155','1.0.0','1.0.3'], ['C158','1.0.3','1.0.1'], ['C371','1.0.2','1.0.3'],
            ['C002','1.1.1','1.0.0'], ['C003','1.1.1','1.0.2'], ['C163','1.0.1','1.0.2'],
            ['C164','1.0.2','1.0.0'], ['C166','1.0.1','1.0.2'], ['C167','1.0.1','1.0.3'],
            ['C248','1.0.0','1.1.1'], ['C303','1.1.1','1.0.0'], ['C304','1.1.1','1.0.0'],
            ['C370','1.0.1','1.0.0'], ['C373','1.0.1','1.0.0'],
        ], true)) $additional=$versions;
"""
    # The existing adapter still verifies the actual app's identity and digest.
    # Keep the original family name only for these specific recipe comparisons.
    families = """    private static function releaseFamily(string $recipe,array $instance): string
    {
        return match ([$recipe,$instance['type'],$instance['version']]) {
"""
    readers = "        $reviewedBackend=self::BACKENDS[$code];\n"
    for code, (slug, version, schema, digest, family, old, routes) in APPS.items():
        keys = ','.join(f"['{route}','{family}','{version}']" for route in routes)
        families += f"            {keys}=>'{old}',\n"
        allowed = ','.join(f"'{route}'" for route in routes)
        readers += (f"        if ($code==='{code}' && in_array($route,[{allowed}],true)\n"
                    f"            && ($manifest['id']??null)==='{slug}' && ($manifest['version']??null)==='{version}'\n"
                    "            && ($manifest['backend']['runtime']??null)==='php') {\n"
                    f"            [$version,$schema,$reviewedBackend]=['{version}',{schema},'{digest}'];\n"
                    "        }\n")
    families += """            default=>$instance['type'],
        };
    }

"""
    service = workspace / 'WorkspaceService.php'
    reader = workspace / 'ReviewedReader.php'
    factory = workspace / 'FactoryReader.php'
    # FactoryReader validates the route's exact ordered PAIRS before calling
    # verify(), and has its own pin table independent of ReviewedReader.
    validate = "        PolicyFailure::check(($manifest['version'] ?? null) === $version"
    candidates = """        $schema=$code==='FL-001'?3:2;
        $digest=self::BACKENDS[$code];
        $extra=match ([$code,$manifest['id']??null,$manifest['version']??null]) {
"""
    for code, (slug, digest) in {**FACTORY, 'FL-001': (APPS['FL-001'][0], APPS['FL-001'][3])}.items():
        version = '1.1.1' if code == 'FL-001' else '1.0.2'
        app = schemas[code]
        check((app['slug'],app['version'],app['schema_version'],app['backend_sha256']) == (slug,version,3,digest),
              'Review factory identity ' + code)
        candidates += f"            ['{code}','{slug}','{version}']=>['{version}',3,'{digest}'],\n"
    candidates += """            default=>null,
        };
        if ($extra && ($manifest['backend']['runtime']??null)==='php' && !array_key_exists('workspace',$manifest)) {
            [$version,$schema,$digest]=$extra;
        }
"""
    match = '    private static function matchesReceiver('
    manifest = "        PolicyFailure::check(($manifest['version']??null)===$version &&"
    edits = [
        (workspace / 'MiningContract.php', signature, identity + signature + "        if (self::mergedStandby($manifest)) return 'standby';\n"),
        (workspace / 'MiningAdapter.php', review,
         review + "\n        if (MiningContract::mergedStandby($manifest)) $reviewed[$manifest['id']]='" + MERGED_BACKEND + "';"),
        # FL-113 1.0.2's assignment authority uses settings.site_name. A
        # business may operate several sites. Preserve 1.0.0's original key
        # for that installed family, distinct from the newer 'rebuild' family.
        (workspace / 'ReleaseInbox.php',
         "'FL-113'=>['fl-113-mining-component-rebuilds','settings','business_name',",
         "'FL-113'=>['fl-113-mining-component-rebuilds','settings','site_name',"),
        (workspace / 'MiningAdapter.php', "                'register' => 'SELECT default_site_name",
         "                'FL-113' => 'SELECT business_name AS site,setup_completed FROM settings',\n"
         "                'register' => 'SELECT default_site_name"),
        (services / 'Suites/SuiteRoutes.php', reason, extra + reason),
        (service, match, families + match),
        (service, "$current['type']===$contract['source']", "self::releaseFamily($in['recipe'],$current)===$contract['source']"),
        (service, "$left['type']===$contract['source']", "self::releaseFamily($recipe,$left)===$contract['source']"),
        (service, "$receiver['type']===$contract['destination']", "self::releaseFamily($recipe,$receiver)===$contract['destination']"),
        (service, "->choices($id,$instance['type'],$after", "->choices($id,self::releaseFamily($in['recipe'],$instance),$after"),
        (workspace / 'IndependentReview.php', "$a['type']===$contract['source']", "self::releaseFamily($recipe,$a)===$contract['source']"),
        (reader, manifest, readers + manifest),
        (reader, "&& self::BACKENDS[$code]===hash(", "&& $reviewedBackend===hash("),
        (factory, validate, candidates + validate),
        (factory, "=== ($code === 'FL-001' ? 3 : 2)", "=== $schema"),
        (factory, "&& self::BACKENDS[$code] === hash(", "&& $digest === hash("),
    ]
    changes = {}
    for path, old, new in edits:
        check(path.resolve().is_relative_to(api) and path.stat().st_nlink == 1, 'Unexpected host file')
        text = changes[path].decode('utf8') if path in changes else path.read_text('utf8')
        check(text.count(old) == 1 and new not in text, f'Review host adapter {path.name}')
        changes[path] = text.replace(old, new).encode()
    for path, data in changes.items():
        path.write_bytes(data)
