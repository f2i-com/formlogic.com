"""Repeat pinned customer-independent business regressions in fresh local directories."""
import argparse
from collections import Counter
from concurrent.futures import ThreadPoolExecutor
import os
from pathlib import Path
import runpy
import subprocess
from tempfile import TemporaryDirectory

PROBE = runpy.run_path(str(Path(__file__).with_name('probe-schemas.py')))
BASE = PROBE['OUTPUT'].parent
load = PROBE['load']
digest = PROBE['digest']


PHONE = {
    'FL-149':'bc502181e6f01c1355b2bc7b8f948498ca755b560602c8df26979f8d6dfb2c64',
    'FL-151':'14330e149e4a911f31f000e96b265919a37a161a4dfd987c8bf5bf4923b0612c',
    'FL-188':'fd0e2696e83ec38f7058151cf9efdc67e921106c54d5c830a9b19a1ce3f00fa0',
}


def test(code, app, expected, projects, previous):
    fixture = projects / code / 'tests/acceptance.test.php'
    report = dict(rule=app['original_rule'], fixture=expected['domain']['fixture'],
                  archive=expected['sha256'], version=expected['version'], result='blocked')
    folder = fixture.parents[1] / 'pack'
    try:
        source = fixture.read_bytes()
        if digest(source) != report['fixture']:
            return report | dict(reason='test revision changed')
        files, _, _ = PROBE['verified_archive'](folder, code, load(folder / 'pack.json'), expected)
        if code in PHONE:
            phone = fixture.with_name('phone.test.php').read_bytes()
            if digest(phone) != PHONE[code]:
                return report | dict(reason='phone test revision changed')
            report['phone_fixture'] = PHONE[code]
        # Records some tests work with. A real install starts without them, so they stand beside the test.
        records = fixture.with_name('starting-records.sql')
        if records.is_file():
            report['starting_records'] = digest(records.read_bytes())
        if previous == report | {'result':'passed'}:
            return previous
        with TemporaryDirectory(prefix='fl-cases-') as d:
            root = Path(d).resolve()
            for name, content in files.items():
                path = root / 'source' / name
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_bytes(content)
            (root / 'tests').mkdir()
            (root / 'tests/acceptance.test.php').write_bytes(source)
            if records.is_file():
                (root / 'tests' / records.name).write_bytes(records.read_bytes())
            if code in PHONE:
                (root / 'tests/phone.test.php').write_bytes(phone)
            env = {k: os.environ[k] for k in ('PATH','WINDIR','SystemRoot') if k in os.environ}
            env.update(TEMP=str(root), TMP=str(root), TMPDIR=str(root), XDEBUG_MODE='off')
            command = ['php','-d','open_basedir='+str(root),'-d','allow_url_fopen=0',
                       '-d','disable_functions='+PROBE['DISABLED'], 'tests/acceptance.test.php']
            proc = subprocess.run(command, cwd=root, env=env, capture_output=True, timeout=240)
            if proc.returncode:
                return report | dict(result='failed', reason='PHP acceptance exit '+str(proc.returncode))
    except (OSError, PROBE['Blocked'], subprocess.TimeoutExpired) as e:
        return report | dict(reason=type(e).__name__)
    return report | dict(result='passed')


def main():
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument('--projects', type=Path, required=True)
    cli.add_argument('--resume', action='store_true', help='Only retry changed, missing and unsuccessful fixtures')
    cli.add_argument('--jobs', type=int, default=4, choices=range(1, 9))
    args = cli.parse_args()
    destination = BASE / 'regression.json'
    prior = load(destination)['apps'] if args.resume and destination.is_file() else {}
    apps = load(BASE / 'design/connections.json')['apps']
    rows = PROBE['trusted_revisions']('source')
    with ThreadPoolExecutor(args.jobs) as pool:
        jobs = {k: pool.submit(test, k, app, rows[app['slug']], args.projects, prior.get(k)) for k, app in apps.items()}
        results = {k:v.result() for k,v in jobs.items()}
    counts = Counter(v['result'] for v in results.values())
    PROBE['save'](BASE / 'regression.json', dict(counts=counts, apps=results))
    print(dict(counts))
    if counts['passed'] != 250:
        raise SystemExit(1)


if __name__ == '__main__':
    main()
