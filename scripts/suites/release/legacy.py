"""Inspect the seven equipment and mining apps and run their 29 installed route checks on a guarded build."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import subprocess
import sys
import xml.etree.ElementTree as ET
import zipfile

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[2]
if not __package__:
    sys.path.insert(0, str(HERE.parent))
from authorities.stage import backend, check

API = ROOT / 'formlogic/backend'
SCRATCH = (ROOT / '.git/workspace').resolve()
PINS = Path('resources/suites/pack-pins.json')
# The seven apps and the older lookup routes that still name their first family: WorkspaceService::recipeFamily.
APPS = {
    'FL-001': ('C002', 'C003', 'C248', 'C303', 'C304'),
    'FL-111': ('C370',),
    'FL-112': ('C163',),
    'FL-113': ('C164',),
    'FL-115': ('C166',),
    'FL-116': ('C167', 'C373'),
    'FL-117': ('C167',),
}
LEGACY = ['C004', *[f'C{n}' for n in range(153, 163)], 'C371']
READERS = sorted({'C001'} | {id for routes in APPS.values() for id in routes})
FACTORY_READERS = ['C133','C134','C135','C142','C302']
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
    check(sha(api / PINS, True) == marker['pins'] == sha(API / PINS, True), 'The pinned inventory changed')
    pins = read(api / PINS)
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
            digest = backend({name: z.read(name) for name in z.namelist() if not name.endswith('/')})
            check(len(set(z.namelist())) == len(z.namelist()) and manifest['version'] == pin['version']
                  and manifest['databases'][0]['schemaVersion'] == pin['schema'], f'Invalid guest {code}')
        if code in APPS:
            check(manifest['id'] == slug and marker['apps'][slug] == pin, f'Unreviewed guest {code}')
        evidence = read(host / 'docs/connections/schemas' / (code + '.json'))
        check(evidence['version'] == pin['version'] and evidence['backend_sha256'] == digest, f'Probe the schema of {code}')
        apps[code] = dict(slug=slug, manifest_id=manifest.get('id'), pack_path=str(folder),
                          archive=str(archive), staged_archive_sha256=sha(archive),
                          backend_sha256=digest, version=pin['version'], schema_version=pin['schema'], pin=pin)
    inspected = json.loads(subprocess.check_output(['php', HERE.parent / 'authorities/inspect.php', API,
                                                  projects, *[r['slug'] for r in apps.values()]], cwd=host))
    check(inspected == {r['slug']: r['pin'] for r in apps.values()}, 'Package inspector rejected a pin')
    return dict(scope='Private trial only', pins=marker['pins'], host=str(host),
                separate=['C168'], factory_readers=FACTORY_READERS,
                legacy=LEGACY, retained=READERS, apps=apps, routes=pairs)


def run(report, out):
    host = Path(report['host'])
    catalogue = str(host / 'catalogue')
    env = dict(os.environ, FORMLOGIC_SPECIALIST_PROJECTS='1', FORMLOGIC_TEST_INBOX='1',
               FORMLOGIC_TEST_CATALOGUE=catalogue, SUITES_EXTRA_LOOKUPS='0',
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
