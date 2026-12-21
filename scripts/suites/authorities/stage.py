"""Build private SoftN authority candidates and run installed pair checks on a disposable CLI host."""
import argparse
import hashlib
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
ROOT = HERE.parents[2]
BACKEND = ROOT / 'formlogic/backend'
SCHEMAS = ROOT / 'docs/connections/schemas'
VERSION = '1.0.1'
CASES = {'045': ('098', 'C075'), '202': ('201', 'C253'), '229': ('224', 'C281'),
         '125': ('129', 'C176'), '208': ('201', 'C260')}
SITE = {'045': 'business_name', '202': 'studio_name', '229': 'practice_name', '224': 'practice_name',
        '125': 'org_name', '129': 'organisation_name', '208': 'studio_name'}


def check(ok, reason):
    if not ok:
        raise ValueError(reason)


def sha(data):
    return hashlib.sha256(data).hexdigest()


def normal(path):
    return path.read_text(encoding='utf8').encode()


def read(path):
    return json.loads(path.read_bytes())


def encoded(obj):
    return (json.dumps(obj, ensure_ascii=False, indent=2) + '\n').encode()


def change(path, edits):
    text = normal(path).decode()
    for before, after in edits:
        check(text.count(before) == 1, f'Review changed source {path.name} at {before[:80]}')
        text = text.replace(before, after)
    path.write_bytes(text.encode())


def backend(files):
    source = {key: files[key].decode() for key in sorted(files) if key.startswith('backend/')}
    return sha(json.dumps(source, separators=(',', ':')).replace('/', '\\/').encode())


def prepare(base, out, number):
    key = 'FL-' + number
    origin = base / key / 'pack'
    dest = out / 'catalogue' / key / 'pack'
    dest.mkdir(parents=True)
    schema = read(SCHEMAS / (key + '.json'))
    info = read(origin / 'pack.json')
    install = read(origin / 'install.json')
    check(info['version'] == schema['version'] == install['packMeta']['version'] == '1.0.0', key)
    check(info['slug'] == schema['slug'], key)
    name = info['softnArchive']
    check(Path(name).name == name and name.endswith('.softn'), key)
    packed = (origin / name).read_bytes()
    check(sha(packed) == info['softnArchiveSha256'] == schema['staged_archive_sha256'], key)
    with zipfile.ZipFile(io.BytesIO(packed)) as z:
        files = {k: z.read(k) for k in z.namelist() if not k.endswith('/')}
    check(backend(files) == schema['backend_sha256'], 'Verify backend of ' + key)
    if number not in CASES:
        for file in ('install.json', 'pack.json', name):
            shutil.copyfile(origin / file, dest / file)
        return schema
    source = out / 'guests' / key
    for filename, data in files.items():
        path = (source / filename).resolve()
        check(source in path.parents, 'Unexpected guest file path')
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(data)
    manifest = read(source / 'manifest.json')
    db = manifest['databases'][0]
    check(manifest['version'] == '1.0.0' and db['schemaVersion'] == 2, key)
    info['version'] = install['packMeta']['version'] = manifest['version'] = VERSION
    db['schemaVersion'] = 3
    migration = 'backend/migrations/003_authority.sql'
    db['migrations'].append({'version': 3, 'file': migration, 'description': 'Explicit scoped owner evidence'})
    (source / 'manifest.json').write_bytes(encoded(manifest))
    (source / migration).write_bytes(normal(HERE / key / '003_authority.sql'))
    api = source / 'backend'
    (api / 'src/SuiteAuthority.php').write_bytes(normal(HERE / key / 'SuiteAuthority.php'))
    factory = api / 'src/AppFactory.php'
    marker = '$db = Db::shared();' if number in ('045', '125') else 'self::ensureTriggers($db);'
    edits = [(marker, marker + "\n        require_once __DIR__ . '/SuiteAuthority.php';\n"
                              "        \\App\\SuiteAuthority::register($app, $db);")]
    if number in ('202', '208'):
        edits.append(('$targetVersion = 2;', '$targetVersion = 3;'))
    else:
        version = re.findall(r"'/migrations',\s+2,", normal(factory).decode())
        check(len(version) == 1, key)
        edits.append((version[0], version[0].replace('2,', '3,')))
    change(factory, edits)
    if number == '229':
        change(api / 'src/TenderController.php', [("'schema_version' => 2", "'schema_version' => 3")])
    files = {path.relative_to(source).as_posix(): path.read_bytes() for path in source.rglob('*') if path.is_file()}
    blob = io.BytesIO()
    with zipfile.ZipFile(blob, 'w') as z:
        for filename, data in sorted(files.items()):
            entry = zipfile.ZipInfo(filename)
            entry.create_system = 3
            z.writestr(entry, data, compress_type=zipfile.ZIP_DEFLATED, compresslevel=9)
    info['softnArchiveSha256'] = sha(blob.getvalue())
    (dest / name).write_bytes(blob.getvalue())
    (dest / 'pack.json').write_bytes(encoded(info))
    (dest / 'install.json').write_bytes(encoded(install))
    return dict(schema, version=VERSION, schema_version=3, staged_archive_sha256=info['softnArchiveSha256'],
                backend_sha256=backend(files))


def guest_test(out, number):
    folder = 'FL-' + number
    env = {k: v for k, v in os.environ.items() if k.upper() in
           ('PATH', 'SYSTEMROOT', 'TEMP', 'TMP', 'HOME', 'USERPROFILE', 'APPDATA', 'WINDIR', 'COMSPEC')}
    env['APP_ENV'] = 'testing'
    subprocess.run(['php', HERE / folder / 'acceptance.php', out / 'guests' / folder],
                   env=env, cwd=out, check=True, timeout=120)


def host(out, schemas, selected):
    # No dotenv, developer storage, public HTTP routes, CI configuration or worker.
    api = out / 'formlogic/backend'
    for path in ['resources','vendor','src','config','database','tests']:
        shutil.copytree(BACKEND / path, api / path, ignore=shutil.ignore_patterns('.env*','*.log'))
    shutil.copy2(BACKEND / 'phpunit.xml', api / 'phpunit.xml')
    (out / 'scripts').mkdir()
    shutil.copy2(ROOT / 'scripts/test-workspace.py', out / 'scripts/test-workspace.py')
    shutil.copytree(SCHEMAS.parent / 'design', out / 'docs/connections/design')
    fixtures = out / 'docs/connections/schemas'
    fixtures.mkdir()
    for n, item in schemas.items():
        (fixtures / f'FL-{n}.json').write_bytes(encoded(item))
    suites = api / 'src/Services/Suites'
    w = api / 'src/Services/Workspace'
    pins = api / 'resources/suites/pack-pins.json'
    public = read(pins)
    private = json.loads(subprocess.check_output(['php', HERE / 'inspect.php', api, out / 'catalogue',
                                                  *[item['slug'] for item in schemas.values()]], cwd=out))
    for n, record in schemas.items():
        slug = record['slug']
        check(private[slug]['version'] == record['version'], slug)
        if n in selected:
            check(private[slug]['schema'] == 3 and public[slug]['schema'] == 2, slug)
        else:
            check(private[slug] == public[slug], 'Receiver pin mismatch ' + slug)
    old = sha(normal(pins))
    pins.write_bytes(encoded({**public, **private}))
    change(suites / 'SuitePackage.php', [(old, sha(pins.read_bytes()))])
    # Only these three route IDs can use these exact, private source versions.
    routes = ','.join("'"+CASES[n][1]+"'" for n in selected)
    change(suites / 'SuiteRoutes.php', [('        $additional = match ($id) {',
            "        $additional = match ($id) {\n            "+routes+" => ['source'=>'1.0.1','destination'=>'1.0.0'],")])
    hashes = []
    for n in selected:
        hashes.append((read(SCHEMAS / f'FL-{n}.json')['backend_sha256'], schemas[n]['backend_sha256']))
    allowed = ','.join("'FL-"+n+"'=>'"+CASES[n][1]+"'" for n in selected)
    change(w / 'ReviewedReader.php', hashes + [("        [$version,$schema]=match($code) {",
        "        $private=["+allowed+"];\n        if (isset($private[$code])) PolicyFailure::check($route===$private[$code]);\n"
        "        [$version,$schema]=isset($private[$code]) ? ['1.0.1',3] : match($code) {")])
    (w / 'AcceptedAuthority.php').write_bytes(normal(HERE / 'AcceptedAuthority.php'))
    profile = {'routes': [CASES[n][1] for n in selected], 'apps': {}}
    for n, item in schemas.items():
        if n not in SITE:
            continue
        code = 'FL-' + n
        profile['apps'][code] = dict(manifest=item['manifest_id'], family=code, slug=item['slug'],
            version=item['version'], schema=item['schema_version'], hash=item['backend_sha256'],
            settings='app_settings' if n == '129' else 'settings', site=SITE[n])
    (w / 'authority.json').write_bytes(encoded(profile))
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
    shutil.copy2(HERE / 'SuiteAuthorityTest.php', api / 'tests/Integration/SuiteAuthorityTest.php')
    return profile


REPORT = ROOT / 'docs/suites/authority-trials.json'


def inputs():
    files = [p for p in HERE.rglob('*') if p.suffix in ('.py', '.php', '.sql')]
    files.extend((BACKEND / 'src/Services/Workspace').glob('*.php'))
    files.extend((BACKEND / 'src/Services/Suites').glob('*.php'))
    for n in set(CASES) | {item[0] for item in CASES.values()}:
        files.append(SCHEMAS / ('FL-' + n + '.json'))
    files.extend(BACKEND / p for p in ('tests/Integration/SpecialistFixture.php',
        'tests/Integration/SuitePeerFixture.php','tests/Integration/SuiteReviewerFixture.php',
        'tests/Integration/SyntheticGuestRows.php','tests/Suites/SuiteConsentFixture.php',
        'src/Services/AppUserService.php','src/Services/NativeAppService.php',
        'resources/suites/pack-pins.json','resources/workspace/suite-adapters.v1.json'))
    files.append(ROOT / 'scripts/test-workspace.py')
    return {p.relative_to(ROOT).as_posix():sha(normal(p)) for p in sorted(files)}


def installed_report(proof, routes):
    expected = {key: {'source': 'FL-' + n, 'destination': 'FL-' + other}
                for n, (other, key) in CASES.items()}
    check(proof['inputs'] == inputs(), 'Private candidate inputs changed. Repeat the installed trial.')
    check(set(proof['cases']) == set(expected) and proof['tests'] == 2 * len(expected)
          and proof['assertions'] > 0, 'Incomplete private guest verification')
    for key, pair in expected.items():
        case = proof['cases'][key]
        check(all(pair[k] == case[k] for k in pair), key)
        check(case['sourceVersion'] == VERSION and case['destinationVersion'] == '1.0.0'
              and case['decisions'] == ['acknowledge', 'decline']
              and re.fullmatch('[a-f0-9]{64}', case['sourceArchive']), key)
        if routes is not None:
            check(routes[key]['source'] == pair['source'] and routes[key]['destination'] == pair['destination'], key)
    return proof['cases']


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--catalogue', type=Path)
    parser.add_argument('--out', type=Path)
    parser.add_argument('--record', action='store_true')
    parser.add_argument('--check', action='store_true')
    parser.add_argument('--guest-only', action='store_true')
    parser.add_argument('--only', choices=CASES, action='append')
    args = parser.parse_args()
    if args.check:
        check(not args.record and not args.only and not args.guest_only, 'Check the full recorded set separately')
        print('Verified private trials', *installed_report(read(REPORT), None))
        return
    check(args.out and args.catalogue, 'Supply --out and --catalogue')
    check(not args.record or (not args.only and not args.guest_only), 'Record only a complete test run')
    initial = inputs()
    out = args.out.resolve()
    check((ROOT / '.git/workspace').resolve() in out.parents and not out.exists(), 'Use a fresh .git/workspace directory')
    selected = list(dict.fromkeys(args.only or CASES))
    schemas = {n: prepare(args.catalogue.resolve(), out, n) for n in dict.fromkeys(n for src in selected for n in (src, CASES[src][0]))}
    for n in selected:
        guest_test(out, n)
    if args.guest_only:
        return
    profile = host(out, schemas, selected)
    env = dict(os.environ, FORMLOGIC_TEST_INBOX='1', FORMLOGIC_SPECIALIST_PROJECTS='1',
               FORMLOGIC_TEST_CATALOGUE=str(out / 'catalogue'), FORMLOGIC_AUTHORITY_ROOT=str(HERE),
               FORMLOGIC_AUTHORITY_GUESTS=str(out / 'guests'))
    cmd = [sys.executable, '-B', 'scripts/test-workspace.py', '--projects', str(out / 'catalogue'),
           'tests/Integration/SuiteAuthorityTest.php', '--', '--fail-on-skipped', '--fail-on-warning',
           '--filter', '|'.join(profile['routes'])]
    result = subprocess.run(cmd, cwd=out, env=env, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
    raw = result.stdout.decode('utf8', errors='replace')
    print(raw, flush=True)
    result.check_returncode()
    counts = re.search(r'OK \((\d+) tests, (\d+) assertions\)\s*$', raw)
    markers = re.findall(r'^Inbox proof (C\d{3})\s*$', raw, re.M)
    check(counts and int(counts[1]) == 2 * len(selected) and sorted(markers) == sorted(profile['routes'] * 2),
          'Require both isolated decision outcomes for every selected pair')
    if args.record:
        cases = {key: dict(source='FL-'+n,destination='FL-'+other,sourceVersion=VERSION,destinationVersion='1.0.0',
                          sourceArchive=schemas[n]['staged_archive_sha256'],decisions=['acknowledge','decline'])
                 for n,(other,key) in CASES.items()}
        proof = dict(scope='Private CLI guest and host builds only. Synthetic owner evidence. No native transactions.',
                     inputs=initial,cases=cases,tests=int(counts[1]),assertions=int(counts[2]))
        installed_report(proof, None)
        REPORT.write_bytes(encoded(proof))
    print('Private installed review only', *profile['routes'])


if __name__ == '__main__':
    main()
