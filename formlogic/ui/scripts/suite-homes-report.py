"""Verify the completed installed-home and lifecycle runs against the combined package set."""
import argparse
import hashlib
import json
import math
from pathlib import Path
import statistics

ROOT = Path(__file__).resolve().parents[3]
WIDTHS = [390, 1440]
TRANSITIONS = [
    'Cancelled queued upgrade', 'Upgrade suite', 'Apply changes', 'Restore selection',
    'Pause suite', 'Resume suite', 'Detach suite', 'Resume suite',
]


def require(condition, message):
    if not condition:
        raise ValueError(message)


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def read(path):
    return json.loads(path.read_text(encoding='utf8'))


def load_runs(paths, suites, packages, pins, lifecycle):
    timings, receipts = {}, []
    for folder in paths:
        receipt = folder / 'homes.json'
        data = read(receipt)
        require(data['pins'] == pins and data['widths'] == WIDTHS, 'Unexpected catalogue or viewports')
        require(data.get('lifecycle', False) is lifecycle and data['cases'], 'Wrong test mode or empty receipt')
        receipts.append({'sha256': digest(receipt), 'cores': [c['suite'] for c in data['cases']]})
        for case in data['cases']:
            key = case['suite']
            require(key in suites and key not in timings, 'Unexpected or repeated suite ' + key)
            require(case['widths'] == WIDTHS and case['repaired'] is True, 'Incomplete dashboard or repair ' + key)
            require(case.get('lifecycle', []) == (TRANSITIONS if lifecycle else []), 'Missing transitions ' + key)
            opened = case['opened']
            ids = suites[key]['core']['apps']
            require(sorted(row['id'] for row in opened) == sorted(ids), 'Installed app set differs ' + key)
            require(all(row['version'] == packages[row['id']] for row in opened), 'Installed version differs ' + key)
            expected = [f'{kind}-{width}' for width in WIDTHS for kind in ['home', 'lead']]
            if lifecycle:
                expected.append('restore')
            for image in expected:
                with (folder / f'{key}-{image}.png').open('rb') as screenshot:
                    require(screenshot.read(8) == b'\x89PNG\r\n\x1a\n', 'Missing screenshot ' + key)
            times = case['elapsedMs']
            values = [times[field] for field in ['navigationToPlan', 'confirmationToHome', 'total']]
            require(all(isinstance(v, int) and v > 0 for v in values) and values[2] >= sum(values[:2]),
                    'Missing timing or interrupted case ' + key)
            timings[key] = values
    require(set(timings) == set(suites), 'Missing suite(s) ' + ', '.join(sorted(set(suites) - set(timings))))
    return timings, receipts


def report(args):
    resources = args.host / 'formlogic/backend/resources/suites'
    inventory = resources / 'catalogue.v1.json'
    pin_file = resources / 'pack-pins.json'
    pins = digest(pin_file)
    require(pins == read(ROOT / 'docs/suites/site-14.json')['packagePins'], 'Not the reviewed combined catalogue')
    catalogue, versions = read(inventory), read(pin_file)
    suites = {s['id']: s for s in catalogue['suites'].values()}
    require(len(suites) == 25, 'Review changed suite count')
    packages = {app: versions[catalogue['apps'][app]['slug']]['version']
                for suite in suites.values() for app in suite['core']['apps']}
    homes, first = load_runs(args.homes, suites, packages, pins, False)
    life, second = load_runs(args.lifecycle, suites, packages, pins, True)

    def summary(index):
        times = sorted(row[index] for row in homes.values())
        return dict(minimum=times[0], median=statistics.median(times),
                    p95=times[math.ceil(0.95 * len(times)) - 1], maximum=times[-1])

    return {
        'scope': 'Loopback Chromium, disposable PHP and MySQL, sharing disabled. Core app launches and selection recovery only.',
        'limits': 'No business sign-off, app transaction, independent review, schema upgrade or customer data restoration.',
        'pins': pins, 'catalogue': digest(inventory), 'widths': WIDTHS,
        'counts': {'cores': len(homes), 'lifecycle': len(life), 'distinctApps': len(packages),
                   'appOpensPerRun': sum(len(s['core']['apps']) for s in suites.values()),
                   'ungrantedConnectionsPerRun': sum(len(s['core']['routes']) for s in suites.values())},
        'transitions': TRANSITIONS,
        'timingColumnsMs': ['navigationToPlan', 'confirmationToHome', 'totalIncludingAppsAndRecovery'],
        'homeTimingsMs': {'navigationToPlan': summary(0), 'confirmationToHome': summary(1)},
        'inputs': {'homes': first, 'lifecycle': second},
        'packages': dict(sorted(packages.items())),
        'verified': {k: dict(opened=sorted(suites[k]['core']['apps']), homeMs=homes[k], lifecycleMs=life[k]) for k in sorted(suites)},
    }


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--host', type=Path, required=True, help='Guarded combined test host')
    parser.add_argument('--homes', type=Path, required=True, nargs='+', help='Completed standard test directories')
    parser.add_argument('--lifecycle', type=Path, required=True, nargs='+', help='Completed lifecycle test directories')
    parser.add_argument('--out', type=Path, required=True, help='Destination for the anonymised summary')
    args = parser.parse_args()
    checked = report(args)
    args.out.write_text(json.dumps(checked, indent=2) + '\n', encoding='utf8')
    print(json.dumps(checked['counts']))
