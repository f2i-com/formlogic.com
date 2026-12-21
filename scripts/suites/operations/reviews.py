"""Execute the stock inbox regression groups against an isolated combined release.
Uses the actual reviewed catalogue, including the upgraded guest packages, at both endpoints.
"""
import argparse
from concurrent.futures import ThreadPoolExecutor
import importlib.util
import json
from pathlib import Path
import shutil
import sys
from types import SimpleNamespace

from qualify import DOC, HERE, ROOT, WORK, digest, read, require, sources


def main():
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument('--host', type=Path, required=True)
    cli.add_argument('--logs', type=Path, required=True)
    cli.add_argument('--jobs', type=int, choices=range(1, 9), default=3)
    cli.add_argument('--resume', action='store_true')
    cli.add_argument('--group')
    cli.add_argument('--projects', type=Path, required=True)
    a = cli.parse_args()
    host, logs = a.host.resolve(), a.logs.resolve()
    require(WORK in host.parents and WORK in logs.parents and host not in logs.parents, 'Keep tests in scratch')
    stamps = sources(host)
    logs.mkdir(parents=True, exist_ok=a.resume)
    sys.path.insert(0, str(HERE.parent))
    runner = host/'scripts/suites/verify-inbox.py'
    if not runner.exists():
        shutil.copyfile(HERE.parent/runner.name, runner)
    require(digest(runner) == digest(HERE.parent/runner.name), 'Runner drift')
    spec = importlib.util.spec_from_file_location('reviews', runner)
    tests = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(tests)
    registry = tests.inventory()
    groups = tests.cases(registry)
    cases = sorted(k for k,v in registry.items() if v['trial'])
    require(len(cases)==380, 'Reconcile inbox groups')
    tests.BASE = host
    # The stock runner includes the offline registry in its fingerprint.
    registry_path = host / tests.REGISTRY
    if not registry_path.exists():
        shutil.copyfile(ROOT/tests.REGISTRY, registry_path)
    require(digest(registry_path) == digest(ROOT/tests.REGISTRY), 'Registry drift')
    # SpecialistFixture first compares the pre-patch archive, then installs the actual
    # catalogue patch for 052 and 195. Keep both checks and the original source intact.
    catalogue = host/'catalogue'
    source = logs/'projects'
    source.mkdir(exist_ok=True)
    for project in catalogue.glob('FL-*'):
        name = project.name
        folder = (a.projects/name if name in ('FL-052', 'FL-195', 'FL-096') else project)
        target = source/name/'pack'
        if not target.exists():
            shutil.copytree(folder/'pack', target)
        archive = read(target/'pack.json')['softnArchive']
        import hashlib
        sha = hashlib.sha256((target/archive).read_bytes()).hexdigest()
        require(sha==read(host/'docs/connections/schemas'/(name+'.json'))['staged_archive_sha256'],
                'Unreviewed source '+name)
    names = tests.inputs
    tests.inputs = lambda: names() | {'release':sources(host), 'runner':digest(Path(__file__))}
    pins = tests.inputs()
    args = SimpleNamespace(hire=catalogue, catalogue=catalogue, projects=source, logs=logs, resume=a.resume)
    if a.group:
        require(a.group in groups, 'Unknown group')
    pending, rows, errors = {}, [], []
    with ThreadPoolExecutor(max_workers=a.jobs) as pool:
        for group,(ids,files,packs) in groups.items():
            if a.group and a.group != group:
                continue
            n = min(a.jobs,len(ids)) if group in ('requests','supply','release','supplemental','sourcing','media',
                                                  'service','roster','finance','assets') else 1
            for i in range(n):
                pending[pool.submit(tests.work,args,group,i,ids[i::n],files,packs,pins)] = f'{group}-{i}'
        for run,name in pending.items():
            try:
                rows.append(run.result())
            except (ValueError, SystemExit, RuntimeError) as exc:
                errors.append(name)
                print('Review',name,str(exc)[:150],flush=True)
    require(not errors, 'Failed checks '+', '.join(errors))
    require(sources(host)==stamps and all(pins[k]==v for k,v in tests.inputs().items()), 'Retest changed inputs')
    print(sum(r['checks'] for r in rows), 'checks and', sum(r['assertions'] for r in rows), 'assertions')
    if not a.group:
        require(sorted(k for row in rows for k in row['routes'])==cases, 'Incomplete coverage')
        (logs/'combined.json').write_bytes((json.dumps(dict(inputs=pins,runs=rows),indent=2)+'\n').encode())


if __name__ == '__main__':
    main()
