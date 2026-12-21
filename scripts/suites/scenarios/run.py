"""Exercise real multi-app scenarios on the guarded combined suite candidate only."""
import argparse
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
from xml.etree import ElementTree as ET

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE.parent / 'release'))
from browser import ALLOWED, HIDDEN, WORKSPACE, guarded, check
from browser_runtime import sha, tree

CASES = {
    'S03': 'testS03IssuedDrawingChangesAfterCabinetryApproval',
    'S08': 'testS08OneCakeOneBatchAndOneStagedPickup',
    'S09': 'testS09SpecialOrderPickupIsHistoryOnly',
    'S10': 'testS10ReleasedAssemblyExcludesScrapAndHeldGauge',
    'S12': 'testS12NamedMemberCannotCloseCriticalAction',
    'S19': 'testS19ApprovedActionAndPendingVolunteerRequest',
    'S20': 'testS20ChangedShowCallLeavesPublishedShiftIntact',
    'S21': 'testS21PickupUsesExactRevisionAndRetainsEarlierApproval',
    'S22': 'testS22ApprovedSupportTimeAndSingleTicket',
    'S23': 'testS23PortalSignoffRequiresInternalReview',
    'S25': 'testS25SignedEstimateAndReviewedBenchmark',
}


def files(cases):
    return sorted({HERE / ('DeliveryScenariosTest.php' if i in {'S20','S21','S22','S23'}
                           else 'IndustryScenariosTest.php') for i in cases})


def stamp(host, suites):
    api = guarded(host)
    catalogue = api / 'resources/suites/catalogue.v1.json'
    pins = api / 'resources/suites/pack-pins.json'
    apps = {entry['id']: entry['core']['apps'] for entry in json.loads(catalogue.read_bytes())['suites'].values()}
    archives = {}
    for key in sorted({app for suite in suites for app in apps[suite]}):
        pack = host / 'catalogue' / key / 'pack'
        meta = json.loads((pack / 'pack.json').read_bytes())
        digest = sha(pack / meta['softnArchive'])
        check(digest == meta['softnArchiveSha256'], 'Unexpected archive digest for ' + key)
        archives[key] = {'version': meta['version'], 'archive': digest}
    return {
        'catalogue': sha(catalogue), 'pins': sha(pins), 'archives': archives,
        'guestRuntime': tree(api, (api / 'resources/softn-native').rglob('*')),
        'backend': tree(api, [api / 'composer.lock', *sorted((api / 'src').rglob('*.php')),
                              *sorted((api / 'resources/workspace').rglob('*.json')),
                              api / 'tests/Integration/SpecialistFixture.php', api / 'tests/Integration/SuiteReviewerFixture.php']),
        'tests': tree(HERE.parent, [*files(suites), HERE / 'InstalledScenarioFixture.php', Path(__file__).resolve(), HERE.parent / 'release/002_setup.sql',
                                    HERE.parent / 'handoffs/001_grants.sql']),
        'runner': sha(host / 'scripts/test-workspace.py'),
    }


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--host', type=Path, required=True)
    parser.add_argument('--out', type=Path, required=True)
    parser.add_argument('--only', choices=CASES, action='append')
    args = parser.parse_args()
    host = args.host.resolve(strict=True)
    out = args.out.resolve()
    check(WORKSPACE in out.parents and host not in out.parents and not out.exists(), 'Select fresh scratch output')
    cases = args.only or list(CASES)
    check(len(cases) == len(set(cases)), 'Duplicate test')
    runtime = stamp(host, cases)
    env = {k:v for k,v in os.environ.items() if k.upper() in ALLOWED}
    env.update(FORMLOGIC_SPECIALIST_PROJECTS='1', FORMLOGIC_TEST_CATALOGUE=str(host / 'catalogue'))
    with tempfile.TemporaryDirectory() as tmp:
        report = Path(tmp) / 'result.xml'
        result = subprocess.run([sys.executable, '-B', host / 'scripts/test-workspace.py', '--projects', host / 'catalogue', '--',
                        *files(cases), '--do-not-cache-result', '--fail-on-skipped', '--fail-on-warning', '--fail-on-empty-test-suite',
                        '--filter', '|'.join(CASES[i] for i in cases), '--log-junit', report],
                       env=env, cwd=host, creationflags=HIDDEN, timeout=3000, stdout=subprocess.PIPE,
                       stderr=subprocess.STDOUT)
        sys.stdout.buffer.write(result.stdout)
        if result.returncode:
            raise SystemExit(result.returncode)
        results = {}
        for entry in ET.parse(report).iter('testcase'):
            name = entry.get('name')
            code = next((i for i in cases if CASES[i] == name), None)
            check(code and code not in results and not list(entry) and int(entry.get('assertions')) > 0,
                  'Missing, skipped or failed test ' + name)
            results[code] = {'test': name, 'assertions': int(entry.get('assertions')), 'seconds': float(entry.get('time'))}
    check(sorted(results) == sorted(cases) and runtime == stamp(host, cases), 'Incomplete tests or candidate changed')
    with out.open('x', encoding='utf8') as file:
        json.dump({'runtime': runtime, 'tests': results}, file, indent=2)
        file.write('\n')


if __name__ == '__main__':
    main()
