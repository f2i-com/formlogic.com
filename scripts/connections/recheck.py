"""Select the pinned installed-pair suites for one or more connection IDs."""
import argparse
import os
from pathlib import Path
import re
import subprocess
import sys

import ledger


def suites(routes):
    """Keep mining rebuilds, the equipment candidate and regular packs separate."""
    groups={}
    for route in routes:
        if not route.get('checkpoint') or route['stage']=='brief-only':
            raise ValueError(route['id']+' needs a current review before its pair suite can be selected')
        report=ledger.read(ledger.BASE/route['checkpoint'])[route['id']]
        tests=[]
        for path in report['files']:
            match=re.fullmatch(r'formlogic/backend/(tests/Integration/[A-Za-z0-9]+Test\.php)',path)
            if match:
                tests.append(match.group(1))
        if not tests:
            raise ValueError(route['id']+' has no verified pair suite')
        for test in tests:
            mode={'MiningWorkspaceTest.php':'pilot','HireConnectionsTest.php':'hire',
                  'RebuildOperationTest.php':'rebuild','RoadRequestTest.php':'road'}.get(Path(test).name,'projects')
            groups.setdefault(mode,set()).add(test)
    return {mode:sorted(tests) for mode,tests in groups.items()}


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('routes',nargs='*',help='IDs, such as C161 C197. Defaults to the next review.')
    parser.add_argument('--all',action='store_true',help='Recheck all recorded routes')
    parser.add_argument('--run',action='store_true',help='Run the selected suites in isolated test hosts')
    for kind in ['projects','pilot','hire','rebuild']:
        parser.add_argument('--'+kind,type=Path,help='Private '+kind+' tree, containing FL-nnn/pack projects')
    args=parser.parse_args()
    ledger.generate(check=True)
    entries=ledger.read(ledger.BASE/'ledger.json')['connections']
    routes={r['id']:r for r in entries}
    if args.all and args.routes:
        parser.error('Choose IDs or --all')
    keys=list(routes) if args.all else args.routes or ledger.review_queue(entries)[:1]
    if not keys:
        print('No pending reviews')
        return
    if not set(keys)<=set(routes):
        parser.error('Unknown connection ID')
    grouped=suites([routes[k] for k in keys])
    for mode,files in grouped.items():
        print(mode,', '.join(files),flush=True)
    if not args.run:
        return
    env=os.environ.copy()
    for name in ('FORMLOGIC_REFERENCE_PROJECTS','FORMLOGIC_SPECIALIST_PROJECTS','WORKSPACE_TEST_BROWSER'):
        env.pop(name,None)
    if 'road' in grouped:
        args.road=args.pilot
    for mode in set(grouped) | ({'projects'} if 'pilot' in grouped else set()):
        path=getattr(args,mode)
        if not path or not path.is_dir():
            parser.error('Supply a verified --'+('pilot' if mode=='road' else mode)+' directory')
    for mode,files in grouped.items():
        if mode in ('projects','road'):
            extra={'FORMLOGIC_SPECIALIST_PROJECTS':'1'}
        elif mode=='pilot':
            extra={'FORMLOGIC_REFERENCE_PROJECTS':str(args.projects.resolve())}
        else:
            extra={}
        command=[sys.executable,'-B',str(ledger.ROOT/'scripts/test-workspace.py'),
                 '--projects',str(getattr(args,mode).resolve()),*files]
        # The pilot has a separate opt-in Chromium seed method. All other suite
        # cases must execute, including explicit domain refusals.
        if mode=='pilot':
            command+=['--','--filter=^(?!.*testCreateBrowserFixture).*','--fail-on-skipped']
        else:
            command+=['--','--fail-on-skipped']
        subprocess.run(command,env={**env,**extra},cwd=ledger.ROOT,check=True)


if __name__=='__main__':
    main()
