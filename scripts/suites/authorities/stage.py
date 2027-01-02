"""Run the owner-release checks of five pinned apps, and their installed pairs, on a disposable CLI host.

The five source apps carry scripts/suites/authorities/<app>/SuiteAuthority.php and its migration since their
packages were upgraded. Nothing is patched into an app here: the package must hold exactly the reviewed files.
Only the host is private, because the live routes of these five pairs are registered by the release build.
"""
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


def package(base, code):
    """The pinned package of one app: its two descriptions, files and schema evidence, all verified."""
    origin = base / code / 'pack'
    schema = read(SCHEMAS / (code + '.json'))
    info = read(origin / 'pack.json')
    install = read(origin / 'install.json')
    name = info['softnArchive']
    check(Path(name).name == name and name == info['slug'] + '.softn' and info['slug'] == schema['slug'], code)
    packed = (origin / name).read_bytes()
    check(sha(packed) == info['softnArchiveSha256'] == schema['staged_archive_sha256'], 'Probe the schema of ' + code)
    with zipfile.ZipFile(io.BytesIO(packed)) as z:
        names = [k for k in z.namelist() if not k.endswith('/')]
        check(len(names) == len(set(names)), code)
        files = {k: z.read(k) for k in names}
    manifest = json.loads(files['manifest.json'])
    check(info['version'] == schema['version'] == install['packMeta']['version'] == manifest['version'], code)
    check(manifest['databases'][0]['schemaVersion'] == schema['schema_version'], code)
    check(backend(files) == schema['backend_sha256'], 'Verify backend of ' + code)
    return info, files, schema


def guest(files, code):
    """The reviewed owner-release code, byte for byte, registered once and migrated last."""
    folder = HERE / code
    steps = json.loads(files['manifest.json'])['databases'][0]['migrations']
    check(steps[-1]['file'].endswith('_authority.sql') and steps[-1]['version'] >= 3, code + ' migration')
    check(files[steps[-1]['file']] == normal(folder / '003_authority.sql'), code + ' has another authority migration')
    check(files['backend/src/SuiteAuthority.php'] == normal(folder / 'SuiteAuthority.php'), code + ' has another SuiteAuthority.php')
    factory = files['backend/src/AppFactory.php'].decode().replace('\r\n', '\n')
    check(factory.count("require_once __DIR__ . '/SuiteAuthority.php';") == 1
          and factory.count('\\App\\SuiteAuthority::register($app, $db);') == 1, code + ' does not register its owner releases')


def prepare(base, out, number):
    key = 'FL-' + number
    info, files, schema = package(base, key)
    dest = out / 'catalogue' / key / 'pack'
    dest.mkdir(parents=True)
    for file in ('install.json', 'pack.json', info['softnArchive']):
        shutil.copyfile(base / key / 'pack' / file, dest / file)
    if number in CASES:
        guest(files, key)
        source = out / 'guests' / key
        for filename, data in files.items():
            path = (source / filename).resolve()
            check(source in path.parents, 'Unexpected guest file path')
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(data)
    return schema


def guest_test(out, number):
    folder = 'FL-' + number
    env = {k: v for k, v in os.environ.items() if k.upper() in
           ('PATH', 'SYSTEMROOT', 'TEMP', 'TMP', 'HOME', 'USERPROFILE', 'APPDATA', 'WINDIR', 'COMSPEC')}
    env['APP_ENV'] = 'testing'
    subprocess.run(['php', HERE / folder / 'acceptance.php', out / 'guests' / folder],
                   env=env, cwd=out, check=True, timeout=120)


def accepted(schemas, routes):
    """Which installed app answers for each of these routes, and where it keeps its business name."""
    profile = {'routes': routes, 'apps': {}}
    for n, site in SITE.items():
        code = 'FL-' + n
        item = schemas.get(code)
        if item:
            profile['apps'][code] = dict(manifest=item['manifest_id'], family=code, slug=item['slug'],
                version=item['version'], schema=item['schema_version'], hash=item['backend_sha256'],
                settings='app_settings' if n == '129' else 'settings', site=site)
    return profile


def hooks(w):
    """Register the five owner-release routes in the two host classes that know the other release routes."""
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


def host(out, schemas, selected):
    # No dotenv, developer storage, public HTTP routes, CI configuration or worker.
    api = out / 'formlogic/backend'
    for path in ['resources','vendor','src','config','database','tests']:
        shutil.copytree(BACKEND / path, api / path, ignore=shutil.ignore_patterns('.env*','*.log'))
    shutil.copy2(BACKEND / 'phpunit.xml', api / 'phpunit.xml')
    (out / 'scripts').mkdir()
    shutil.copy2(ROOT / 'scripts/test-workspace.py', out / 'scripts/test-workspace.py')
    shutil.copytree(SCHEMAS.parent / 'design', out / 'docs/connections/design')
    shutil.copytree(SCHEMAS, out / 'docs/connections/schemas')
    w = api / 'src/Services/Workspace'
    pins = read(api / 'resources/suites/pack-pins.json')
    found = json.loads(subprocess.check_output(['php', HERE / 'inspect.php', api, out / 'catalogue',
                                                *[item['slug'] for item in schemas.values()]], cwd=out))
    check(found == {slug: pins[slug] for slug in found} and len(found) == len(schemas), 'Use the pinned packages')
    (w / 'AcceptedAuthority.php').write_bytes(normal(HERE / 'AcceptedAuthority.php'))
    profile = accepted({'FL-' + n: item for n, item in schemas.items()}, [CASES[n][1] for n in selected])
    (w / 'authority.json').write_bytes(encoded(profile))
    hooks(w)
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
    check(proof['inputs'] == inputs(), 'Owner-release inputs changed. Repeat the installed trial.')
    check(set(proof['cases']) == set(expected) and proof['tests'] == 2 * len(expected)
          and proof['assertions'] > 0, 'Incomplete private guest verification')
    for key, pair in expected.items():
        case = proof['cases'][key]
        check(all(pair[k] == case[k] for k in pair), key)
        for end in ('source', 'destination'):
            app = read(SCHEMAS / (case[end] + '.json'))
            check(case[end + 'Version'] == app['version'], f'{key} was tried on another release of {case[end]}')
        check(case['decisions'] == ['acknowledge', 'decline']
              and case['sourceArchive'] == read(SCHEMAS / (case['source'] + '.json'))['staged_archive_sha256'], key)
        if routes is not None:
            check(routes[key]['source'] == pair['source'] and routes[key]['destination'] == pair['destination'], key)
    return proof['cases']


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--catalogue', type=Path, default=ROOT / 'catalogue/apps')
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
    check(args.out, 'Supply --out')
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
        cases = {key: dict(source='FL-'+n,destination='FL-'+other,sourceVersion=schemas[n]['version'],destinationVersion=schemas[other]['version'],
                          sourceArchive=schemas[n]['staged_archive_sha256'],decisions=['acknowledge','decline'])
                 for n,(other,key) in CASES.items()}
        proof = dict(scope='Pinned packages on a private CLI host. Synthetic owner evidence. No native transactions.',
                     inputs=initial,cases=cases,tests=int(counts[1]),assertions=int(counts[2]))
        installed_report(proof, None)
        REPORT.write_bytes(encoded(proof))
    print('Private installed review only', *profile['routes'])


if __name__ == '__main__':
    main()
