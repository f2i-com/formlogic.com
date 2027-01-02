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


def folder(root):
    files = sorted(p for p in root.rglob('*') if p.is_file())
    lines = ''.join(f'{digest(p)}  {p.relative_to(root).as_posix()}\n' for p in files)
    return {'files': len(files), 'sha256': hashlib.sha256(lines.encode()).hexdigest()}


def launches(args, suites, packages, homes, receipts, summary):
    """The standard run on its own: what the operations matrix needs about the build that was opened."""
    api = 'formlogic/backend/resources/'
    names = [api + name for name in ('suites/pack-pins.json', 'suites/catalogue.v1.json', 'softn-native/provenance.json',
                                     'softn-native/wasm/container/zipp-php.wasm', 'softn-native/wasm/container/zipp-php.glue.js')]
    return {
        'scope': 'Guarded release build, disposable MySQL and Chromium. Core selection and app launch with sharing disabled.',
        'limit': 'No cross-app business transaction, permission grant, independent review, upgrade or restore tested in this run.',
        'checks': ['Single standard installation confirmation after target selection', 'Refresh queued job and use the CLI worker',
                   'Compare installed apps, KPI values and ungranted core connection inventory',
                   'Open each app in the sandbox at both widths and check interactive guest content',
                   'Repair and compare retained installation and app identifiers'],
        'command': 'python -B scripts/suite-browser.py --business-homes --combined --staged <host>/catalogue --dist <dist> '
                   '--mysql <mysql> --two-workers --industries <selection> --screenshots <output>',
        'widths': WIDTHS, 'files': {name: digest(args.host / name) for name in names},
        'uiIndex': digest(args.dist / 'index.html'), 'uiDist': folder(args.dist), 'catalogue': folder(args.host / 'catalogue'),
        'directoryDigest': 'SHA-256 over sorted files. Each line contains the lowercase SHA-256, two spaces, the relative POSIX path, and LF.',
        'verifier': 'formlogic/ui/scripts/suite-homes-report.py load_runs(..., lifecycle=False)',
        'counts': {'cores': len(homes), 'distinctApps': len(packages),
                   'installedAppLaunches': sum(len(s['core']['apps']) for s in suites.values()),
                   'ungrantedConnectionUses': sum(len(s['core']['routes']) for s in suites.values())},
        'receipts': receipts,
        'timingColumnsMs': ['navigationToPlan', 'confirmationToHome', 'totalIncludingLaunchesAndRepair'],
        'browserTimingsMs': {'navigationToPlan': summary(0), 'confirmationToHome': summary(1)},
        'packages': dict(sorted(packages.items())),
        'verified': {k: dict(opened=sorted(suites[k]['core']['apps']), connections=sorted(suites[k]['core']['routes']),
                             timingMs=homes[k]) for k in sorted(suites)},
    }


def report(args):
    resources = args.host / 'formlogic/backend/resources/suites'
    inventory = resources / 'catalogue.v1.json'
    pin_file = resources / 'pack-pins.json'
    pins = digest(pin_file)
    require(pins == hashlib.sha256((ROOT / 'formlogic/backend/resources/suites/pack-pins.json').read_bytes()
                                   .replace(b'\r\n', b'\n')).hexdigest(), 'Not the reviewed catalogue of this checkout')
    catalogue, versions = read(inventory), read(pin_file)
    suites = {s['id']: s for s in catalogue['suites'].values()}
    require(len(suites) == 25, 'Review changed suite count')
    packages = {app: versions[catalogue['apps'][app]['slug']]['version']
                for suite in suites.values() for app in suite['core']['apps']}
    homes, first = load_runs(args.homes, suites, packages, pins, False)
    def summary(index):
        times = sorted(row[index] for row in homes.values())
        return dict(minimum=times[0], median=statistics.median(times),
                    p95=times[math.ceil(0.95 * len(times)) - 1], maximum=times[-1])

    if args.dist:
        return launches(args, suites, packages, homes, first, summary)
    life, second = load_runs(args.lifecycle, suites, packages, pins, True)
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
    kind = parser.add_mutually_exclusive_group(required=True)
    kind.add_argument('--lifecycle', type=Path, nargs='+', help='Completed lifecycle test directories (suite-homes-evidence.json)')
    kind.add_argument('--dist', type=Path, help='The UI build that was opened. Writes the launch receipt (docs/suites/rc-homes.json) instead')
    parser.add_argument('--out', type=Path, required=True, help='Destination for the anonymised summary')
    args = parser.parse_args()
    checked = report(args)
    args.out.write_text(json.dumps(checked, indent=2) + '\n', encoding='utf8')
    print(json.dumps(checked['counts']))
