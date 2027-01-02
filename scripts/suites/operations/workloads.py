"""Run the contiguous API sections of authorised guest suites. Only synthetic data and no production hosts."""
import argparse
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
import re
import subprocess
import sys
from hashlib import sha256

from qualify import DOC, HERE, WORK, digest, read, require, sources


def main():
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument('--host', type=Path, required=True)
    cli.add_argument('--apps', type=Path, required=True)
    cli.add_argument('--logs', type=Path, required=True)
    cli.add_argument('--jobs', type=int, default=3, choices=range(1, 13))
    cli.add_argument('--cases', nargs='+')
    cli.add_argument('--resume', action='store_true')
    a = cli.parse_args()
    host, logs, apps = a.host.resolve(), a.logs.resolve(), a.apps.resolve()
    require(WORK in logs.parents and host not in logs.parents, 'Use a scratch directory')
    logs.mkdir(parents=True, exist_ok=a.resume)
    api = host/'formlogic/backend'
    stamps = sources(host)
    engine = api/'resources/softn-native'
    runner = HERE/'GuestWorkloadsTest.php'
    def inputs():
        return dict(api={p.name:digest(p) for p in [runner, HERE/'guest-api.mjs', Path(__file__),
                    HERE.parent/'scenarios/InstalledScenarioFixture.php', api/'src/Services/NativeAppService.php']},
                    release=sources(host), runtime={p.relative_to(engine).as_posix():sha256(p.read_bytes()).hexdigest()
                    for p in sorted(engine.rglob('*')) if p.is_file()})
    before = inputs()
    groups = {}
    presets = read(DOC/'progress.json')['presets']
    for sid in ['S16','S12']+[f'S{i:02d}' for i in range(1,26) if i not in (12,16)]:
        groups[sid]=presets[sid]['apps']
    core = set(k for v in groups.values() for k in v)
    all_codes = [f'FL-{i:03d}' for i in range(1,251)]
    groups.update({k:[k] for k in all_codes if k not in core})
    ids = a.cases or list(groups)
    def run(key):
        targets = groups[key] if key in groups else [key]
        require(key in groups or key in all_codes, 'Unknown test')
        cases = {k:digest(apps/k/'tests/container-suite.mjs') for k in targets}
        records = {k:digest(f) for k in targets if (f:=apps/k/'tests/starting-records.sql').is_file()}
        fingerprint = sha256(json.dumps([before,cases,records],sort_keys=True).encode()).hexdigest()
        log, stamp = logs/(key+'.log'), logs/(key+'.verified.json')
        if a.resume and log.exists() and stamp.exists() and read(stamp)==[fingerprint,digest(log)]:
            print('Resumed',key,flush=True)
        else:
            env = dict(os.environ, GUEST_TEST_CASES=json.dumps({key:cases}), GUEST_API_SOURCE=str(apps),
                       FORMLOGIC_TEST_CATALOGUE=str(host/'catalogue'), FORMLOGIC_SPECIALIST_PROJECTS='1', XDEBUG_MODE='off')
            with log.open('wb') as out:
                result = subprocess.run([sys.executable,'-B','scripts/test-workspace.py','--projects','catalogue',
                                        runner,'--','--fail-on-warning','--fail-on-skipped'],cwd=host,env=env,
                                        stderr=subprocess.STDOUT,stdout=out)
            if result.returncode:
                print('Failed',key,flush=True)
                return {}
            stamp.write_text(json.dumps([fingerprint,digest(log)]),encoding='utf8')
        raw = log.read_text(encoding='utf8')
        rows = [json.loads(row) for row in re.findall(r'^Guest (.+)$',raw,re.M)]
        require(re.search(r'OK \(1 test, \d+ assertions\)\s*$',raw) and len(rows)==len(cases)
                and {r['id']:r['fingerprint'] for r in rows}==cases and all(r['done'] and r['start']==key for r in rows),key)
        require(inputs()==before,'Release changed during test')
        print('Verified',key,len(rows),sum(r['requests'] for r in rows),flush=True)
        return {key:rows}
    with ThreadPoolExecutor(max_workers=a.jobs) as pool:
        passed={k:v for group in pool.map(run,ids) for k,v in group.items()}
    require(before==inputs() and stamps==before['release'], 'Changed release')
    result=dict(inputs=before, runs=passed, failed=sorted(set(ids)-set(passed)))
    (logs/'result.json').write_bytes((json.dumps(result,indent=2)+'\n').encode())
    require(not result['failed'], 'Review failed workloads')


if __name__ == '__main__':
    main()
