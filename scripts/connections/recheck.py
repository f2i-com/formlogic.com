"""Select the pinned installed-pair suites for one or more connection IDs, and run them in isolated test hosts."""
import argparse
from concurrent.futures import ThreadPoolExecutor
import os
from pathlib import Path
import re
import subprocess
import sys

import ledger

# The browser has its own signed-in run. All other cases must execute, including explicit domain refusals.
BROWSER={'MiningWorkspaceTest':'--filter=^(?!.*testCreateBrowserFixture).*'}


def suites(routes):
    """The installed-pair tests behind the given routes. There is one reviewed release of each app, so one catalogue."""
    found=set()
    for route in routes:
        if not route.get('checkpoint') or route['stage']=='brief-only':
            raise ValueError(route['id']+' needs a current review before its pair suite can be selected')
        report=ledger.read(ledger.BASE/route['checkpoint'])[route['id']]
        tests={match.group(1) for path in report['files']
               if (match:=re.fullmatch(r'formlogic/backend/(tests/Integration/[A-Za-z0-9]+Test\.php)',path))}
        if not tests:
            raise ValueError(route['id']+' has no verified pair suite')
        found|=tests
    return sorted(found)


def outcome(log):
    """Only a complete run counts. Returns (tests, assertions)."""
    match=re.search(r'^OK \((\d+) tests?, (\d+) assertions\)\s*$',log.read_text('utf8'),re.M)
    return (int(match[1]),int(match[2])) if match else None


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('routes',nargs='*',help='IDs, such as C161 C197. Defaults to the next review.')
    parser.add_argument('--all',action='store_true',help='Recheck all recorded routes')
    parser.add_argument('--run',action='store_true',help='Run the selected suites')
    parser.add_argument('--moved',action='store_true',help='The apps were released again and the recorded reviews are stale. '
                        'Run their suites first, then refresh-reports.py and checkpoint.py')
    parser.add_argument('--projects',type=Path,default=ledger.ROOT/'catalogue/apps',help='Reviewed packages, FL-nnn/pack')
    parser.add_argument('--logs',type=Path,default=ledger.ROOT/'.git/workspace/connections')
    parser.add_argument('--jobs',type=int,default=1,choices=range(1,9))
    parser.add_argument('--resume',action='store_true',help='Skip suites with a passing log. Use only if nothing changed since')
    args=parser.parse_args()
    if not args.moved:
        ledger.generate(check=True)
    entries=ledger.read(ledger.BASE/'ledger.json')['connections']
    if args.moved:
        entries=[dict(r,stage='recorded') if r.get('checkpoint') else r for r in entries]
    routes={r['id']:r for r in entries}
    if args.all and args.routes:
        parser.error('Choose IDs or --all')
    keys=list(routes) if args.all else args.routes or ledger.review_queue(entries)[:1]
    if not keys:
        print('No pending reviews')
        return
    if not set(keys)<=set(routes):
        parser.error('Unknown connection ID')
    tests=suites([routes[k] for k in keys])
    print(*tests,sep='\n',flush=True)
    if not args.run:
        return
    args.logs.mkdir(parents=True,exist_ok=True)
    projects=str(args.projects.resolve())
    env={k:v for k,v in os.environ.items() if k not in ('WORKSPACE_TEST_BROWSER','FORMLOGIC_REQUEST_BROWSER')}
    env.update(FORMLOGIC_SPECIALIST_PROJECTS='1',FORMLOGIC_REFERENCE_PROJECTS=projects)

    def run(test):
        name=Path(test).stem
        log=args.logs/(name+'.log')
        if args.resume and log.is_file() and outcome(log):
            return name,True
        command=[sys.executable,'-B',str(ledger.ROOT/'scripts/test-workspace.py'),'--projects',projects,test,
                 '--','--fail-on-skipped',*([BROWSER[name]] if name in BROWSER else [])]
        with log.open('wb') as out:
            code=subprocess.run(command,env=env,cwd=ledger.ROOT,stdout=out,stderr=subprocess.STDOUT).returncode
        passed=code==0 and outcome(log) is not None
        print('passed' if passed else 'FAILED',name,*(outcome(log) or ()),flush=True)
        return name,passed

    with ThreadPoolExecutor(args.jobs) as pool:
        failed=[name for name,passed in pool.map(run,tests) if not passed]
    if failed:
        raise SystemExit('Failed: '+', '.join(failed)+f'. See {args.logs}')
    counts=[outcome(args.logs/(Path(t).stem+'.log')) for t in tests]
    print(len(tests),'suites,',sum(c[0] for c in counts),'tests,',sum(c[1] for c in counts),'assertions')


if __name__=='__main__':
    main()
