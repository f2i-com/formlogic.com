"""Join guarded API workload receipts without counting a repeated fixture as another app."""
import argparse
from collections import Counter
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


def collect(inputs, apps):
    stamps, groups, batches = {}, {}, []
    driver = HERE/'guest-api.mjs'
    current = digest(driver)
    # The earlier driver cannot instrument a local assertion or omit the FL-151 import.
    # Keep its identity and accept it only for source files unaffected by either fix.
    prior = '091f6b589fd0e8c5e38f6325e797ec11a4d22a594bb6f67b5c77b87e87ee6225'
    for f in inputs:
        require(WORK in f.resolve().parents,'Expected scratch proof')
        data = read(f)
        start = data['inputs']
        used = start['api']['guest-api.mjs']
        require(used==current or (used==prior and current==
                'b068b98b2da73efc5eff9326acef9dc97a4df2026586dfa7b604e11647871f21'), 'Unknown harness')
        require(data['runs'] and set(data['runs']).isdisjoint(data['failed']), 'Invalid batch')
        for key,rows in data['runs'].items():
            require(key not in groups,'Duplicate workload '+key)
            for row in rows:
                script = apps/row['id']/'tests/container-suite.mjs'
                require(digest(script)==row['fingerprint'], 'Source fixture drift '+key)
                if used!=current:
                    require('FL-151'!=row['id'] and "import { readFileSync } from 'node:fs';" not in script.read_text('utf8'),
                            'Rerun the fixture with the archive import')
                    require('function assert(cond, msg) {' not in script.read_text('utf8'),
                            'Rerun with the metered local assertion')
            groups[key]=rows
        batches.append(dict(driver=used, cases=sorted(data['runs']), retryRequired=data['failed'], evidence=digest(f)))
        start['api']['guest-api.mjs']=current
        if not stamps:
            stamps=start
        require(start==stamps,'Incompatible releases or tests')
    require(all(k in groups for b in batches for k in b['retryRequired']), 'Unresolved failures')
    release = read(DOC/'operational-matrix.json')['release']
    result = dict(scope='Installed API sections only. No DOM, cold reload, migration or permission claims.',
                  inputs=stamps,batches=batches,counts=totals(groups,release['models']), runs=dict(sorted(groups.items())))
    verify(result,release)
    return result


if __name__=='__main__':
    cli=argparse.ArgumentParser(description=__doc__)
    cli.add_argument('--apps', type=Path, required=True)
    cli.add_argument('results', nargs='+', type=Path)
    a=cli.parse_args()
    report=collect(a.results, a.apps)
    OUT.write_bytes((json.dumps(report,indent=2)+'\n').encode())
    print(report['counts'])
