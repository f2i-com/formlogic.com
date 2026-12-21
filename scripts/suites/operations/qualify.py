"""Install all selections on independent loopback MySQL services and collect fail-closed receipts."""
import argparse
from concurrent.futures import ThreadPoolExecutor
from hashlib import sha256
import json
import math
import os
from pathlib import Path
import re
import subprocess
import sys

HERE=Path(__file__).resolve().parent
ROOT=HERE.parents[2]
WORK=ROOT/'.git/workspace'
DOC=ROOT/'docs/suites'


def require(value,message):
    if not value:
        raise ValueError(message)


def read(file):
    return json.loads(file.read_bytes())


def digest(file):
    return sha256(file.read_bytes().replace(b'\r\n',b'\n')).hexdigest()


def stats(rows):
    def summary(values):
        ordered=sorted(values)
        return {'median':ordered[(len(values)-1)//2],'p95':ordered[math.ceil(.95*len(values))-1],'max':ordered[-1]}
    return {key:summary([row[key] for row in rows.values()]) for key in ('plan','ack','replay','provision','home','total')}


def sources(host):
    base=host/'formlogic/backend'
    require(not (base/'.env').exists() and WORK in host.parents and (base/'config/suite-candidate-guard.php').is_file(),
            'Use a guarded build in .git/workspace')
    files=[*sorted((base/'src/Services/Suites').glob('*.php')),base/'src/Database/SuiteSchema.php',
           base/'resources/suites/pack-pins.json',base/'resources/suites/blueprints.v1.json',
           base/'resources/suites/catalogue.v1.json',base/'resources/workspace/suite-adapters.v1.json',
           base/'src/Services/Handoffs/SuiteHandoff.php',base/'src/Services/SuiteSetup/OwnerSetup.php']
    return {f.relative_to(base).as_posix():digest(f) for f in files}|{'test':digest(HERE/'InstalledSelectionsTest.php')}


def run(host, ids, out, pilot=False):
    require(WORK in out.parents and not out.exists() and host not in out.parents,'Use a fresh isolated log')
    out.parent.mkdir(parents=True,exist_ok=True)
    env=dict(os.environ,SUITE_CHECK_IDS=json.dumps(ids),SUITE_PILOT_ONLY='1' if pilot else '0',
             FORMLOGIC_SPECIALIST_PROJECTS='1',XDEBUG_MODE='off')
    with out.open('xb') as log:
        subprocess.run([sys.executable,'-B','scripts/test-workspace.py','--projects','catalogue',
                        HERE/'InstalledSelectionsTest.php','--','--fail-on-skipped','--fail-on-warning'],
                       env=env,cwd=host,stdout=log,stderr=subprocess.STDOUT,check=True)


def collect(host, files):
    versions=read(host/'formlogic/backend/resources/suites/pack-pins.json')
    apps=read(host/'formlogic/backend/resources/suites/catalogue.v1.json')['apps']
    presets=read(DOC/'progress.json')['presets']
    starts, populated={}, {}
    assertions=0
    for file in files:
        raw=file.read_text('utf8')
        result=re.search(r'OK \(1 test, (\d+) assertions\)\s*$',raw)
        require(result and int(result[1])>0,'Incomplete test '+file.name)
        assertions+=int(result[1])
        for kind,text in re.findall(r'^(Selection|Populated) (.+)$',raw,re.M):
            row=json.loads(text)
            key=row.pop('id')
            dest=populated if kind=='Populated' else starts
            require(key not in dest and key in presets,'Bad selection '+key)
            preset=presets[key]
            require(row.pop('versions')=={k:versions[apps[k]['slug']]['version'] for k in preset['apps']}
                    and sorted(row.pop('routes'))==sorted(preset['routes']),key+' drifted')
            require(set(row)=={'plan','ack','replay','provision','home','total'}
                    and all(type(v) is int and v>=0 for v in row.values()),key+' invalid sample')
            dest[key]=row
    require(len(starts)==200 and set(starts)==set(presets),'Incomplete starts')
    require(len(populated)==25 and set(populated)=={k for k,p in presets.items() if p['kind']=='core'},'Missing populated runs')
    return dict(inputs=sources(host),shards=[digest(f) for f in files],assertions=assertions,unit='ms',
                starts=starts,populated=populated,summary=stats(starts),reuse=stats(populated))


def main():
    cli=argparse.ArgumentParser(description=__doc__)
    cli.add_argument('--host',type=Path,required=True)
    cli.add_argument('--out',type=Path)
    cli.add_argument('--jobs',type=int,default=3,choices=range(1,9))
    cli.add_argument('--collect',type=Path,nargs='+')
    args=cli.parse_args()
    host=args.host.resolve()
    before=sources(host)
    files=args.collect
    if not files:
        root=args.out.resolve()
        runs=['S16','S12']+[f'S{i:02d}' for i in range(1,26) if i not in [12,16]]
        run(host,runs[:2],root/'pilots.log',True)
        files=[root/f'set{i}.log' for i in range(args.jobs)]
        with ThreadPoolExecutor(max_workers=args.jobs) as pool:
            work=[pool.submit(run,host,runs[i::args.jobs],p) for i,p in enumerate(files)]
            for item in work: item.result()
    report=collect(host,files)
    require(before==report['inputs'],'Host changed mid-test')
    (DOC/'operational-installations.json').write_bytes((json.dumps(report,sort_keys=True,indent=2)+'\n').encode())
    print('200 selections, 25 populated repeats',report['assertions'],'assertions',report['summary'])


if __name__=='__main__':
    main()
