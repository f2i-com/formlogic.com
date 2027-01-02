"""Join guarded API workload receipts without counting a repeated fixture as another app."""
import argparse
from collections import Counter
from hashlib import sha256
import json
from pathlib import Path
import re

from qualify import DOC, HERE, ROOT, WORK, digest, read, require

OUT = DOC/'operational-guests.json'


def totals(cases, models):
    groups = {k: v['apps'] for k,v in read(DOC/'progress.json')['presets'].items() if v['kind']=='core'}
    groups.update({k:[k] for k in sorted(set(models)-{i for app in groups.values() for i in app})})
    require(len(groups)==186 and set(cases)==set(groups), 'Missing suite or standalone workload')
    result = Counter()
    fingerprints = {}
    for key, rows in cases.items():
        require(sorted(r['id'] for r in rows)==sorted(groups[key]), 'App mismatch '+key)
        for r in rows:
            model = models[r['id']]
            require(r['start']==key and r['done'] is True and not r.get('failed') and r['requests']>=r['writes']>0
                    and r['assertions']>0 and r['last']>=r['first']>0 and r['version']==model['version']
                    and r['archive']==model['archive'] and r.get('schemaAssertion',False) in (False,model['schema'])
                    and re.fullmatch('[a-f0-9]{64}',r['fingerprint'])
                    and fingerprints.setdefault(r['id'],r['fingerprint'])==r['fingerprint'], 'Incomplete guest '+key)
            result.update({k:r[k] for k in ('requests','writes','assertions')})
            result['instances'] += 1
    require(set(fingerprints)==set(models) and result['instances']==287, 'Incomplete workloads')
    return dict(result, distinct=len(fingerprints), coreInstances=126, standaloneInstances=161)


def verify(report, release):
    stamps = report['inputs']
    require(stamps['release']==read(DOC/'operational-installations.json')['inputs'], 'Wrong package set')
    for name, h in release['phpEngine'].items():
        require(stamps['runtime']['wasm/container/'+name]==h, 'Wrong guest engine')
    for file in (HERE/'workloads.py', HERE/'GuestWorkloadsTest.php', HERE/'guest-api.mjs',
                 HERE.parent/'scenarios/InstalledScenarioFixture.php',ROOT/'formlogic/backend/src/Services/NativeAppService.php'):
        require(digest(file)==stamps['api'][file.name], 'Retest changed workload input '+file.name)
    require(report['counts']==totals(report['runs'],release['models']), 'Workload counts drifted')


def collect(inputs, apps, host):
    stamps, groups, batches = {}, {}, []
    driver = HERE/'guest-api.mjs'
    current = digest(driver)
    for f in inputs:
        require(WORK in f.resolve().parents,'Expected scratch proof')
        data = read(f)
        start = data['inputs']
        used = start['api']['guest-api.mjs']
        require(used==current, 'Unknown harness')
        require(data['runs'] and set(data['runs']).isdisjoint(data['failed']), 'Invalid batch')
        for key,rows in data['runs'].items():
            require(key not in groups,'Duplicate workload '+key)
            for row in rows:
                script = apps/row['id']/'tests/container-suite.mjs'
                require(digest(script)==row['fingerprint'], 'Source fixture drift '+key)
            groups[key]=rows
        batches.append(dict(driver=used, cases=sorted(data['runs']), retryRequired=data['failed'], evidence=digest(f)))
        if not stamps:
            stamps=start
        require(start==stamps,'Incompatible releases or tests')
    require(all(k in groups for b in batches for k in b['retryRequired']), 'Unresolved failures')
    # The matrix is compiled from this receipt, so read the packages and the engine from the host itself.
    from matrix import inspect_apps
    native = host/'formlogic/backend/resources/softn-native/wasm/container'
    release = dict(models=inspect_apps(host),phpEngine={name:sha256((native/name).read_bytes()).hexdigest()
                                                       for name in ('zipp-php.wasm','zipp-php.glue.js')})
    result = dict(scope='Installed API sections only. No DOM, cold reload, migration or permission claims.',
                  inputs=stamps,batches=batches,counts=totals(groups,release['models']), runs=dict(sorted(groups.items())))
    verify(result,release)
    return result


if __name__=='__main__':
    cli=argparse.ArgumentParser(description=__doc__)
    cli.add_argument('--apps', type=Path, required=True)
    cli.add_argument('--host', type=Path, required=True)
    cli.add_argument('results', nargs='+', type=Path)
    a=cli.parse_args()
    report=collect(a.results, a.apps, a.host.resolve(strict=True))
    OUT.write_bytes((json.dumps(report,indent=2)+'\n').encode())
    print(report['counts'])
