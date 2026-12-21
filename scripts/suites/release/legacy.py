"""Validate the seven legacy releases and run 24 installed route checks on a guarded build."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import subprocess
import sys
import xml.etree.ElementTree as ET
import zipfile

if __package__:
    from .legacy_merge import APPS, ROOT, backend, check, merged
else:
    from legacy_merge import APPS, ROOT, backend, check, merged

HERE = Path(__file__).resolve().parent
API = ROOT / 'formlogic/backend'
SCRATCH = (ROOT / '.git/workspace').resolve()
PINS = Path('resources/suites/pack-pins.json')
LEGACY = ['C004', *[f'C{n}' for n in range(153, 163)], 'C371']
READERS = sorted({'C001'} | {id for *_, routes in APPS.values() for id in routes})
FACTORY_READERS = ['C133','C134','C135','C142','C302']
APPROVED = '8370d2078277e7c755e1751ea21ffbd41bef1232831ff70a8b2cd8353b528002'
MERGED_PROJECT = '4e3bcee17a75283d0b9b131105a288735331167204b6f30e8426beede3419aeb'
WORKFLOWS = {
    'C001': 'testHireUsesExistingRegisterWithoutSerialOrAutomaticRepair',
    'C004': 'testHireReservationAndDamagedReturnThroughSuite',
    'C142': 'testCurrentHold',
    'C161': 'testApproveTransferAndCompensationAsOneExplicitPair',
    'C162': 'testApproveTransferAndCompensationAsOneExplicitPair',
    **{k: 'testOwnerReviewCurrentMappingsAndRecovery' for k in LEGACY[1:9] + ['C371']},
}
TESTS = ['SuiteRoutesTest', 'SuiteQuarryTest', 'SuiteDecisionLookupTest', 'SuitePrivateLookupTest',
         'DispatchRoutesTest', 'SuiteAssetReviewTest', 'SuiteReleaseReviewTest', 'SuiteFinanceReviewTest',
         'MediaRoutesTest', 'MaterialsEvidenceTest', 'SuiteProductionTest', 'SuiteLookupTest']


def sha(path, normal=False):
    data = path.read_bytes()
    return hashlib.sha256(data.replace(b'\r\n', b'\n') if normal else data).hexdigest()


def read(path):
    return json.loads(path.read_bytes())


def metadata(host):
    api = host / 'formlogic/backend'
    projects = host / 'catalogue'
    check(host.is_relative_to(SCRATCH) and not (api / '.env').exists()
          and sha(api / 'config/suite-candidate-guard.php', True) == sha(HERE.parent / 'candidate-guard.php', True)
          and 'suite-candidate-guard.php' in (api / 'src/Services/Suites/SuitePackage.php').read_text(),
          'Expected a guarded trial below .git/workspace')
    marker = read(host / 'candidate-build.json')
    check(sha(api / PINS, True) == marker['pins'] and marker['public'] == sha(API / PINS, True),
          'Release or public inventory changed')
    fixture = API / 'tests/fixtures/suites/candidates.json'
    check(sha(fixture, True) == APPROVED, 'Review the original seven fixture pins')
    base, pins, pilot = read(API / PINS), read(api / PINS), read(fixture)
    routes = read(api / 'resources/workspace/suite-adapters.v1.json')['routes']
    affected = {id for id, row in routes.items() if {row['source'], row['destination']}.intersection(APPS)}
    check(affected == set(LEGACY + READERS + ['C168']), 'Review the affected endpoints and their test ownership')
    pairs = {k: {side: routes[k][side] for side in ('source', 'destination')} for k in LEGACY + READERS + FACTORY_READERS}
    apps = {}
    for code in sorted({code for pair in pairs.values() for code in pair.values()}):
        folder = projects / code / 'pack'
        info = read(folder / 'pack.json')
        slug = info['slug']
        pin = pins[slug]
        name = info['softnArchive']
        archive = (folder / name).resolve(strict=True)
        check(archive.parent == folder and name == slug + '.softn' and sha(archive) == info['softnArchiveSha256']
              and info['version'] == pin['version'], f'Review archive for {code}')
        with zipfile.ZipFile(archive) as z:
            manifest = json.loads(z.read('manifest.json'))
            digest = backend(z)
            check(len(set(z.namelist())) == len(z.namelist()) and manifest['version'] == pin['version']
                  and manifest['databases'][0]['schemaVersion'] == pin['schema'], f'Invalid guest {code}')
        if code in APPS:
            expected, version, schema, reviewed, *_ = APPS[code]
            check(slug == expected == manifest['id'] and digest == reviewed and pin['schema'] == schema
                  and pin['version'] == version and marker['changes'][slug] == pin, f'Unreviewed guest {code}')
            if code == 'FL-117':
                merged(api, read(host / 'docs/connections/schemas/FL-117.json'))
                check(pin['project'] == MERGED_PROJECT, 'Review merged standby project')
            else:
                check(pin == pilot[slug], f'Reviewed pilot changed {code}')
        elif slug not in marker['changes']:
            check(base[slug] == pin, f'Public pin changed {code}')
        apps[code] = dict(slug=slug, manifest_id=manifest.get('id'), pack_path=str(folder),
                          archive=str(archive), staged_archive_sha256=sha(archive),
                          backend_sha256=digest, version=pin['version'], schema_version=pin['schema'], pin=pin)
    inspected = json.loads(subprocess.check_output(['php', HERE.parent / 'authorities/inspect.php', API,
                                                  projects, *[r['slug'] for r in apps.values()]], cwd=host))
    check(inspected == {r['slug']: r['pin'] for r in apps.values()}, 'Package inspector rejected a pin')
    return dict(scope='Private trial only', pins=marker['pins'], public=marker['public'], host=str(host),
                separate=['C168'], factory_readers=FACTORY_READERS,
                legacy=LEGACY, retained=READERS, apps=apps, routes=pairs)


def run(report, out):
    host = Path(report['host'])
    catalogue = str(host / 'catalogue')
    env = dict(os.environ, FORMLOGIC_SUITE_COMBINED='1', FORMLOGIC_SPECIALIST_PROJECTS='1',
               FORMLOGIC_TEST_INBOX='1', FORMLOGIC_TEST_CATALOGUE=catalogue, FORMLOGIC_SUITE_PILOT=catalogue,
               FORMLOGIC_SUITE_HIRE=catalogue, FORMLOGIC_SUITE_REBUILD=catalogue, SUITES_EXTRA_LOOKUPS='0',
               SUITES_REVIEW_INBOX='0', SUITES_X002_TRIAL='0')
    env.pop('FORMLOGIC_PICKUP_PROJECTS', None)
    xml = out / 'results.xml'
    pattern = '|'.join(['testExactRelease', *dict.fromkeys(WORKFLOWS.values()), *READERS[1:], *FACTORY_READERS])
    subprocess.run([sys.executable, '-B', 'scripts/test-workspace.py', '--projects', catalogue,
                    HERE / 'legacyQualificationTest.php', *['tests/Integration/' + t + '.php' for t in TESTS],
                    '--', '--filter=' + pattern, '--fail-on-skipped', '--fail-on-warning', '--log-junit=' + str(xml)],
                   cwd=host, env=env, check=True)
    cases = list(ET.parse(xml).iter('testcase'))
    counts = {row.attrib['name']: int(row.attrib['assertions']) for row in cases}
    check(len(cases) == len(counts) and all(len(row) == 0 for row in cases) and min(counts.values()) > 0,
          'Incomplete qualification')
    for id, detail in report['routes'].items():
        gate = [k for k in counts if id in k and k.startswith('testExactRelease')]
        tests = [k for k in counts if not k.startswith('testExactRelease') and WORKFLOWS.get(id, id) in k]
        require = 2 if id in ('C003', 'C133', 'C135', 'C163', 'C164', 'C166', 'C302', 'C373') else 1
        check(len(gate) == 1 and len(tests) == require, f'Incomplete checks for {id}')
        detail['checks'] = gate + tests
    report.update(tests=len(counts), assertions=sum(counts.values()), results_sha256=sha(xml))


def main():
    arg = argparse.ArgumentParser(description=__doc__)
    arg.add_argument('--host', type=Path, required=True)
    arg.add_argument('--out', type=Path, required=True)
    arg.add_argument('--inventory-only', action='store_true', help='Inspect exact archives and pins without DB tests')
    args = arg.parse_args()
    host = args.host.resolve(strict=True)
    out = args.out.resolve()
    check(out.is_relative_to(SCRATCH) and not out.is_relative_to(host) and not out.exists(), 'Use a new scratch directory')
    report = metadata(host)
    out.mkdir(parents=True)
    (out / 'inventory.json').write_text(json.dumps(report, indent=2) + '\n', 'utf8')
    if not args.inventory_only:
        run(report, out)
        (out / 'qualified.json').write_text(json.dumps(report, indent=2) + '\n', 'utf8')
    status = 'Inventory only.' if args.inventory_only else f"{report['tests']} checks passed."
    print('Inspected', len(report['apps']), 'apps.', status, out)


if __name__ == '__main__':
    main()
