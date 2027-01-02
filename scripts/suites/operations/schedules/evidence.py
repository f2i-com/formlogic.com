"""Summarise one completed private PHPUnit run on the release build, without local paths or data."""
import argparse
import json
import math
from pathlib import Path
import sys
from xml.etree import ElementTree as ET

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE.parents[1] / 'release'))
from browser_runtime import sha, tree

# Each list is the reviewed sequence of contracts asserted by this test case.
CASES = {
    'testS02FieldService': ['C030', 'C029', 'C283', 'C294', 'C286'],
    'testS13ApplianceRelease': ['C381', 'C139', 'C181', 'C238'],
    'testS14Boarding': ['C188', 'C182', 'C183', 'C297', 'C382'],
    'testS15SignedEquipmentVisit': ['C386', 'C193', 'C199'],
    'testS17SignedApprenticeEntry': ['C218', 'C402'],
    'testS17Training': ['C401', 'C215', 'C220'],
    'testS18OneKitIssueForRevisedFixture': ['C232', 'C222', 'C231'],
    'testS24FutureAgencyVacancy': ['C447', 'C442'],
    'testS24Workforce': ['C292', 'C284', 'C283', 'C286'],
}


def check(value, reason):
    if not value:
        raise ValueError(reason)


def summary(host, report, cases, inventory):
    api = host / 'formlogic/backend'
    check((api / 'config/suite-candidate-guard.php').is_file() and not (api / '.env').exists(), 'Guarded hosts only')
    config = api / 'resources/suites'
    pins = sha(config / 'pack-pins.json')
    check(pins == sha(HERE.parents[3] / 'formlogic/backend/resources/suites/pack-pins.json'), 'Unexpected application pins')
    catalogue = config / 'catalogue.v1.json'
    data = {s['id']: s for s in json.loads(catalogue.read_bytes())['suites'].values()}
    native = api / 'resources/softn-native'
    engine = native / 'wasm/container'
    tests = {}
    apps = set()
    for row in ET.parse(report).iter('testcase'):
        attrs = row.attrib
        name = attrs['name']
        check(name in cases and name not in tests and not len(row), 'Unexpected, duplicate or failed test')
        check(attrs['class'] == r'FormLogic\Tests\Integration\ScheduleOutcomesTest', 'Wrong test class')
        actual = Path(attrs['file']).resolve(strict=True).parent
        for file in HERE.glob('*.php'):
            check(sha(actual / file.name) == sha(file), 'Test copy differs from the local sources')
        n, elapsed = int(attrs['assertions']), float(attrs['time'])
        check(n > 0 and elapsed > 0 and math.isfinite(elapsed), 'Missing measurements')
        suite = name[4:7]
        inventory.setdefault(suite, []).extend(cases[name])
        apps.update(data[suite]['core']['apps'])
        tests[name] = dict(suite=suite, routeIds=cases[name], assertions=n, seconds=elapsed)
    check(set(tests) == set(cases), 'Incomplete pass')
    archives = {}
    for code in sorted(apps):
        pack = host / 'catalogue' / code / 'pack'
        info = json.loads((pack / 'pack.json').read_bytes())
        path = (pack / info['softnArchive']).resolve(strict=True)
        check(path.parent == pack and sha(path) == info['softnArchiveSha256'], 'Unexpected archive')
        archives[code] = dict(version=info['version'], archive=info['softnArchiveSha256'])
    backend = [api / 'composer.lock', *sorted((api / 'src').rglob('*.php')),
               *sorted((api / 'resources/workspace').rglob('*.json')),
               api / 'tests/Integration/SpecialistFixture.php', api / 'tests/Integration/SuiteReviewerFixture.php']
    return dict(pins=pins, catalogue=sha(catalogue), archives=archives, engine=sha(engine / 'zipp-php.wasm'),
                glue=sha(engine / 'zipp-php.glue.js'), backend=tree(api, backend), guestRuntime=tree(api, native.rglob('*')),
                runner=sha(host / 'scripts/test-workspace.py'), tests=dict(sorted(tests.items())),
                assertions=sum(test['assertions'] for test in tests.values()))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--host', type=Path, required=True)
    parser.add_argument('--report', type=Path, required=True)
    args = parser.parse_args()
    inventory = {}
    host = args.host.resolve(strict=True)
    release = summary(host, args.report, CASES, inventory)
    data = {s['id']: s for s in json.loads((host / 'formlogic/backend/resources/suites/catalogue.v1.json').read_bytes())['suites'].values()}
    for suite, route_ids in inventory.items():
        check(sorted(data[suite]['core']['routes']) == sorted(route_ids), 'Reconcile core routes for ' + suite)
    print(json.dumps(dict(scope='Disposable guest API scenarios on the release build only.',
                          sources={f.name: sha(f) for f in sorted(HERE.glob('*.php'))},
                          release=release), indent=2))


if __name__ == '__main__':
    main()
