"""End-to-end installation, owner forms, delivery, independent decision and withdrawal on disposable MySQL."""
import argparse
import json
import os
from pathlib import Path
import re
import subprocess
import sys
from browser import guarded, ROUTES, HERE, WORKSPACE


def run(host, stage, routes, out):
    api = guarded(host)
    if not (stage/'guests').is_dir() or out.exists() or WORKSPACE not in out.parents or host in out.parents:
        raise ValueError('Use a pinned authority fixture stage and fresh separate output directory')
    out.mkdir(parents=True)
    env = dict(os.environ, FORMLOGIC_SPECIALIST_PROJECTS='1', FORMLOGIC_TEST_CATALOGUE=str(host/'catalogue'),
               FORMLOGIC_HANDOFF_ROOT=str(HERE.parent/'handoffs'), FORMLOGIC_RELEASE_ROOT=str(HERE),
               FORMLOGIC_AUTHORITY_STAGE=str(stage), FORMLOGIC_HANDOFF_IDS=','.join(routes))
    cmd = [sys.executable,'-B','scripts/test-workspace.py','--projects',env['FORMLOGIC_TEST_CATALOGUE'],
           'tests/Integration/SuiteSetupTest.php','--','--do-not-cache-result','--fail-on-warning','--fail-on-skipped',
           '--display-warnings','--log-junit',str(out/'setup.xml')]
    results=[]
    with subprocess.Popen(cmd,env=env,cwd=api.parents[1],stdout=subprocess.PIPE,stderr=subprocess.STDOUT) as proc:
        for line in proc.stdout:
            text=line.decode('utf8',errors='replace').rstrip()
            print(text,flush=True)
            results.append(text)
    (out/'setup.log').write_text('\n'.join(results)+'\n',encoding='utf8')
    markers=re.findall(r'^Owner setup proof (C\d{3})$','\n'.join(results),re.M)
    if proc.returncode or sorted(routes)!=sorted(markers):
        raise RuntimeError('Incomplete qualification')
    pin=json.loads((host/'candidate-build.json').read_bytes())['pins']
    (out/'results.json').write_text(json.dumps(dict(pins=pin,routes=sorted(markers)),indent=2)+'\n',encoding='utf8')


if __name__=='__main__':
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--host',type=Path,required=True)
    parser.add_argument('--stage',type=Path,required=True)
    parser.add_argument('--out',type=Path,required=True)
    parser.add_argument('--only',choices=ROUTES,action='append')
    args=parser.parse_args()
    run(args.host.resolve(strict=True),args.stage.resolve(strict=True),args.only or ROUTES,args.out.resolve())
