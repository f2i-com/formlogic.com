"""Verify local, limited suite scopes against disposable MySQL and actual guest installs."""
import argparse
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
import re
import subprocess
import sys

from progress import BASE, DOC, digest, emit, require

REPORT = DOC / 'inbox.json'
REGISTRY = 'scripts/suites/trials.php'
GENERAL = """Checklist DispatchRoutes FieldServiceEvidence FinanceEvidence MaterialsEvidence MediaRoutes
             OperationsReader RequestEvidence ServiceProposal SessionEvidence Support SuiteDuty"""
SPECIAL = 'AuthorityLookup RouteCards ServiceReminder RequestEvidence'
CUSTOM = {'C117': 'testBakeryAdjusts', 'C120': 'testCupReturn', 'C089': 'testRoomReviewRequires',
          'C312': 'testOwnerServiceReview', 'C385': 'testOwnerServiceReview', 'C005': 'testHostHandoff'}


def cases(registry):
    trials = {k: v['trial'] for k, v in registry.items() if v['trial']}
    lookup = {k for k, t in trials.items() if t['group'] == 'lookup'}
    special = {'C041', 'C089', 'C312', 'C385', 'C177', 'C334'}
    return {'requests': (sorted(set(trials) - special - lookup - {'C005'}), GENERAL, 'projects'),
            'special': (sorted(special), SPECIAL, 'projects'),
            'hire': (['C005'], 'HireConnections', 'hire'),
            'lookups': (sorted(lookup), 'SuiteLookup', 'catalogue')}


def inventory():
    return json.loads(subprocess.check_output(['php', REGISTRY], cwd=BASE))


def inputs():
    api = BASE / 'formlogic/backend'
    files = [Path(__file__).resolve(), BASE / REGISTRY, api / 'tests/Suites/SuiteConsentFixture.php']
    for name in ('HireInbox', 'MatchedInbox', 'DutyReview', 'RequestCatalogue', 'RequestInbox', 'DispatchReader',
                 'FactoryLookup', 'FactoryReader', 'SupplementalLookups', 'WorkspaceService', 'MiningAdapter',
                 'MiningContract', 'ReviewedReader'):
        files.append(api / 'src/Services/Workspace' / (name+'.php'))
    for name in ('SuiteFlags', 'SuitePlanner', 'SuiteHome', 'SuiteRoutes'):
        files.append(api / 'src/Services/Suites' / (name+'.php'))
    for name in set((GENERAL + ' ' + SPECIAL + ' HireConnections SuiteLookup').split()):
        files.append(api / 'tests/Integration' / (name+'Test.php'))
    for name in ('SpecialistFixture', 'RequestWizardChecks', 'SuiteHireChecks', 'HireHostChecks'):
        files.append(api / 'tests/Integration' / (name+'.php'))
    for path in ('suites/pack-pins.json', 'workspace/suite-adapters.v1.json', 'workspace/request-pickers.v1.json'):
        files.append(api / 'resources' / path)
    return {p.relative_to(BASE).as_posix(): digest(p) for p in sorted(files)}


def work(args, group, index, ids, suites, packs):
    env = {k: v for k, v in os.environ.items() if k not in
           ['WORKSPACE_TEST_BROWSER', 'FORMLOGIC_REFERENCE_PROJECTS', 'SUITE_ALL_STARTS']}
    env.update(FORMLOGIC_TEST_INBOX='1', FORMLOGIC_SPECIALIST_PROJECTS='1',
               FORMLOGIC_TEST_CATALOGUE=str(args.catalogue.resolve()))
    log = args.logs / f'{group}-{index}.log'
    command = [sys.executable, '-B', 'scripts/test-workspace.py', '--projects', str(getattr(args, packs).resolve())]
    command += [f'tests/Integration/{name}Test.php' for name in suites.split()]
    command += ['--', '--fail-on-skipped']
    if group != 'lookups':
        command += ['--filter', '|'.join(sorted({CUSTOM.get(key, key) for key in ids}))]
    print('Testing', log.name, *ids, flush=True)
    with log.open('wb') as out:
        result = subprocess.run(command, cwd=BASE, env=env, stdout=out, stderr=subprocess.STDOUT)
    require(result.returncode == 0, f'Failed check in {log}')
    return passing(log, ids)


def passing(log, ids):
    raw = log.read_text(encoding='utf8')
    proofs = sorted(re.findall(r'^Inbox proof (C[0-9]{3})\s*$', raw, re.M))
    match = re.search(r'OK \((\d+) tests?, (\d+) assertions\)\s*$', raw)
    # Some integration suites also select denial cases for the same ID.
    # Only a complete, non-duplicated set of installed success markers counts.
    require(match and int(match[1]) >= len(ids) and proofs == sorted(ids),
            f'Incomplete {log.name}, expected {ids}, got {proofs}')
    return dict(checks=len(proofs), tests=int(match[1]), assertions=int(match[2]), routes=proofs)


def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument('--jobs', type=int, default=3, choices=range(1, 9))
    p.add_argument('--logs', type=Path, default=BASE / '.git/workspace/suite-inbox')
    for kind in ['projects', 'hire', 'catalogue']:
        p.add_argument('--'+kind, type=Path)
    p.add_argument('--record', action='store_true', help='Save complete passing evidence')
    p.add_argument('--check', action='store_true', help='Check registered routes, file hashes and recorded evidence offline')
    p.add_argument('--group', choices=['requests', 'special', 'hire', 'lookups'])
    args = p.parse_args()
    registry = inventory()
    pins = inputs()
    trials = {k: v['trial'] for k, v in registry.items() if v['trial']}
    if args.check:
        report = json.loads(REPORT.read_bytes())
        require(not args.record and not args.group and report['inputs'] == pins and trials == report['routes'],
                'Suite trials have changed. Run all isolated inbox checks again.')
        require(sorted(k for row in report['runs'] for k in row['routes']) == sorted(trials) and
                all(r['assertions'] > 0 and r['checks'] == len(r['routes']) for r in report['runs']), 'Missing trial proof')
        print('Current recorded evidence for', len(trials), 'limited opt-in routes')
        return
    require(not (args.record and args.group), 'Record all routes in one verification run')
    require(args.catalogue and args.catalogue.is_dir(), 'Supply --catalogue')
    args.logs.mkdir(parents=True, exist_ok=True)
    runs = []
    with ThreadPoolExecutor(max_workers=args.jobs) as pool:
        for group, (ids, files, packs) in cases(registry).items():
            if args.group and group != args.group:
                continue
            require(getattr(args, packs) and getattr(args, packs).is_dir(), 'Supply --'+packs)
            count = min(args.jobs, len(ids)) if group == 'requests' else 1
            for i in range(count):
                runs.append(pool.submit(work, args, group, i, ids[i::count], files, packs))
        rows = [run.result() for run in runs]
    require(inputs() == pins and inventory() == registry, 'Inputs changed during verification')
    print(sum(r['checks'] for r in rows), 'checks and', sum(r['assertions'] for r in rows), 'assertions')
    if args.record:
        require(sorted(k for r in rows for k in r['routes']) == sorted(trials), 'Incomplete trial coverage')
        emit(REPORT, dict(scope='Installed local limited reviews and lookups. No release or native write approval.',
                          inputs=pins, routes=trials, runs=rows))


if __name__ == '__main__':
    main()
