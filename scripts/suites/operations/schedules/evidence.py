"""Summarise two completed private PHPUnit runs, keeping local paths and data out of the receipt."""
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
BASE = {
    'testS02FieldService': ['C030', 'C029', 'C283', 'C294', 'C286'],
    'testS13ApplianceRelease': ['C381', 'C139', 'C181', 'C238'],
    'testS14Boarding': ['C188', 'C182', 'C183', 'C297', 'C382'],
    'testS15SignedEquipmentVisit': ['C386', 'C193', 'C199'],
    'testS17SignedApprenticeEntry': ['C218', 'C402'],
    'testS18OneKitIssueForRevisedFixture': ['C232', 'C222', 'C231'],
    'testS24FutureAgencyVacancy': ['C447', 'C442'],
    'testS24Workforce': ['C292', 'C284', 'C283', 'C286'],
}
COURSE = {'testS17Training': ['C401', 'C215', 'C220']}
PINS = ('36206798c08a661f4bc64b52864570b67ea5be55abc47bdaa86c3827e29e7794',
        '3149ab46aec71c4ffb2f6104011c28aa394482702436cc7206d9e8d66b45285a')


def check(value, reason):
    if not value:
        raise ValueError(reason)


def summary(host, report, cases, pins, inventory):
    api = host / 'formlogic/backend'
    check((api / 'config/suite-candidate-guard.php').is_file() and not (api / '.env').exists(), 'Guarded hosts only')
    config = api / 'resources/suites'
    check(sha(config / 'pack-pins.json') == pins, 'Unexpected application pins')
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
    for arg in ('base', 'course', 'base-report', 'course-report'):
        parser.add_argument('--' + arg, type=Path, required=True)
    args = parser.parse_args()
    inventory = {}
    root = args.base.resolve(strict=True)
    a = summary(root, args.base_report, BASE, PINS[0], inventory)
    b = summary(args.course.resolve(strict=True), args.course_report, COURSE, PINS[1], inventory)
    for key in ('engine', 'glue', 'guestRuntime', 'runner'):
        check(a[key] == b[key], 'Different runtimes')
    catalogue = root / 'formlogic/backend/resources/suites/catalogue.v1.json'
    data = {s['id']: s for s in json.loads(catalogue.read_bytes())['suites'].values()}
    for suite, route_ids in inventory.items():
        check(sorted(data[suite]['core']['routes']) == sorted(route_ids), 'Reconcile core routes for ' + suite)
    print(json.dumps(dict(scope='Disposable guest API scenarios only. The two catalogues require separate qualification.',
                          sources={f.name: sha(f) for f in sorted(HERE.glob('*.php'))},
                          site14WithCandidateEngine=a, separateCourseCandidate=b), indent=2))


if __name__ == '__main__':
    main()
