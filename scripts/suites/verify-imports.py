"""Qualify each public project with a real isolated MySQL installation and a same-token replay.

A resumed shard is accepted only for the same reviewed catalogue, importer and test.
Each shard gets its own server and credentials through scripts/test-workspace.py.
"""
import argparse
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timezone
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]
API = ROOT / 'formlogic/backend'
TEST = 'tests/Integration/SuiteImporterTest.php'
PINS = API / 'resources/suites/pack-pins.json'


def digest(path):
    return hashlib.sha256(path.read_bytes().replace(b'\r\n', b'\n')).hexdigest()


def main():
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument('--projects', required=True, type=Path)
    cli.add_argument('--out', required=True, type=Path, help='Private output directory for local logs')
    cli.add_argument('--jobs', type=int, default=1, choices=range(1, 9))
    cli.add_argument('--resume', action='store_true')
    cli.add_argument('--report', type=Path)
    args = cli.parse_args()
    work = args.out.resolve()
    work.mkdir(parents=True, exist_ok=args.resume)
    projects = args.projects.resolve(strict=True)
    hidden = getattr(subprocess, 'CREATE_NO_WINDOW', 0)
    subprocess.run(['php', '-d', 'xdebug.mode=off', 'scripts/suites/pin-packs.php',
                    '--projects=' + str(projects)], cwd=ROOT, creationflags=hidden, check=True)

    inputs = {file: digest(API / file) for file in [
        'resources/suites/pack-pins.json', TEST, 'tests/Suites/SuitePackFixture.php',
        'src/Services/Suites/SuiteImporter.php', 'src/Services/Suites/SuitePackage.php',
        'src/Services/PackService.php', 'src/Services/PlanService.php', 'src/Services/SoftnPackCatalog.php',
        'src/Services/SoftnInstallContract.php', 'src/Services/NativeAppService.php',
    ]}
    target = API / 'resources/suites/catalogue.v1.json'
    app_ids = json.loads(target.read_bytes())['apps']
    pins = json.loads(PINS.read_bytes())
    all_ids = sorted(app_ids)
    if len(all_ids) != 281 or {row['slug'] for row in app_ids.values()} != set(pins):
        raise RuntimeError('Reconcile the public release before testing')

    def shard(n):
        output = work / f'shard-{n}.json'
        slugs = {key: app_ids[key]['slug'] for key in all_ids[(n-1)*36:n*36]}
        expected = {key: pins[value]['version'] for key, value in slugs.items()}
        state = {'inputs': inputs, 'ids': expected, 'shard': n}
        if args.resume and output.is_file():
            prior = json.loads(output.read_bytes())
            if all(prior.get(key) == value for key, value in state.items()) and prior.get('status') == 'verified':
                print('Resumed', n, flush=True)
                return prior
        log = work / f'shard-{n}.log'
        state['status'] = 'running'
        output.write_text(json.dumps(state, indent=2), 'utf-8')
        command = [sys.executable, '-B', 'scripts/test-workspace.py', '--projects', projects, TEST,
                   '--', '--fail-on-skipped', '--filter=testCatalogueInstallationShard']
        with log.open('wb') as file:
            result = subprocess.run(command, cwd=ROOT, stdout=file, stderr=subprocess.STDOUT,
                                    env={**os.environ, 'FORMLOGIC_SUITE_IMPORT_SHARD': str(n)},
                                    creationflags=hidden)
        data = log.read_text('utf-8', errors='replace')
        rows = re.findall(r'^verified (\S+) (\S+)$', data, re.M)
        report = re.search(r'OK \(1 test, (\d+) assertions\)', data)
        state['verifiedAt'] = datetime.now(timezone.utc).isoformat(timespec='seconds')
        if result.returncode or len(rows) != len(expected) or dict(rows) != expected or not report:
            state['status'] = 'failed'
        else:
            state['status'] = 'verified'
            state['assertions'] = int(report[1])
        output.write_text(json.dumps(state, indent=2), 'utf-8')
        print(state['status'], n, len(rows), flush=True)
        return state

    with ThreadPoolExecutor(max_workers=args.jobs) as pool:
        proofs = list(pool.map(shard, range(1, 9)))
    if any(p['status'] != 'verified' for p in proofs):
        raise SystemExit('Review failed shards in ' + str(work))
    if any(digest(API / key) != value for key, value in inputs.items()) or json.loads(target.read_bytes())['apps'] != app_ids:
        raise SystemExit('Inputs changed during qualification. Re-run with --resume.')
    report = {
        'scope': 'SoftN-only install and same-token replay in disposable MySQL, one owner per shard. No business transactions or connection approvals.',
        'inputs': inputs,
        'assertions': sum(p['assertions'] for p in proofs),
        'shards': [{k: p[k] for k in ('shard', 'status', 'verifiedAt', 'assertions')} for p in proofs],
        'apps': {name: {'slug': app_ids[name]['slug'], 'version': v, 'shard': proof['shard']}
                 for proof in proofs for name, v in proof['ids'].items()},
    }
    path = args.report or work / 'imports.json'
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_bytes((json.dumps(report, indent=2) + '\n').encode())
    print('Reviewed apps', len(report['apps']), 'assertions', report['assertions'])


if __name__ == '__main__':
    main()
