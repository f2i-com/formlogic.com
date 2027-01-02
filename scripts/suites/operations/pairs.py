"""Qualify the 33 other installed pairs, their suite gates and five manual destination journeys."""
import argparse
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
import re
import subprocess
import sys
from xml.etree import ElementTree as ET

from qualify import DOC, HERE, ROOT, WORK, digest, read, require, sources


def main():
    cli=argparse.ArgumentParser(description=__doc__)
    cli.add_argument('--host',type=Path,required=True)
    cli.add_argument('--logs',type=Path,required=True)
    cli.add_argument('--jobs',type=int,choices=range(1,7),default=4)
    a=cli.parse_args()
    host,logs=a.host.resolve(),a.logs.resolve()
    require(WORK in logs.parents and host not in logs.parents,'Use scratch fixtures')
    logs.mkdir(parents=True)
    api=host/'formlogic/backend'
    reference=host/'catalogue'
    # Use the exact checkpoint test classes, including negative operations.
    sys.path.insert(0,str(ROOT/'scripts/connections'))
    from recheck import suites
    ledger={r['id']:r for r in read(DOC.parent/'connections/ledger.json')['connections']}
    ids=sorted(set(ledger)-set(read(DOC/'inbox.json')['routes'])-set(read(DOC/'release-37.json')['routes']))
    require(len(ids)==33,'Pair count changed')
    contract={k:suites([ledger[k]]) for k in ids}
    classes=sorted({file for group in contract.values() for file in group if not file.endswith('/MiningWorkspaceTest.php')})
    require(contract['C001']==['tests/Integration/MiningWorkspaceTest.php'],'Update mining fixture')
    files=[api/f for f in classes]+[api/contract['C001'][0], ROOT/'formlogic/backend/tests/Integration/SuiteRoutesTest.php',
           HERE/'OperationsTest.php',HERE.parent/'scenarios/InstalledScenarioFixture.php', Path(__file__)]
    def stamps():
        return dict(release=sources(host), tests={f.name:digest(f) for f in files},
                    engine=digest_binary(api/'resources/softn-native/wasm/container/zipp-php.wasm'))
    initial=stamps()
    for code in sorted({ledger[k][end] for k in ids for end in ('source','destination')}):
        pack=read(reference/code/'pack/pack.json')
        require(digest_binary(reference/code/'pack'/pack['softnArchive'])==pack['softnArchiveSha256'],'Archive changed '+code)
    batches={f'projects{i}':classes[i::a.jobs] for i in range(a.jobs)}
    batches.update(register=contract['C001'],suite=[str(files[-4])],business=[str(HERE/'OperationsTest.php')])
    def run(key):
        env=dict(os.environ,FORMLOGIC_SPECIALIST_PROJECTS='1',FORMLOGIC_TEST_CATALOGUE=str(reference),
                 FORMLOGIC_REFERENCE_PROJECTS=str(reference))
        xml=logs/(key+'.xml')
        command=[sys.executable,'-B','scripts/test-workspace.py','--projects',reference,*batches[key],'--',
                 '--fail-on-skipped','--fail-on-warning','--fail-on-empty-test-suite','--log-junit',xml]
        # The other methods of this class run with the connection ledger (scripts/connections/recheck.py).
        if key=='register':
            command.append('--filter=testRegisterReferencesAtReceivingInstallations')
        with (logs/(key+'.log')).open('wb') as out:
            rc=subprocess.run(command,env=env,cwd=host,stdout=out,stderr=subprocess.STDOUT)
        require(rc.returncode==0,'Review '+key)
        tree=ET.parse(xml)
        rows=[dict(test=r.attrib['name'],file=Path(r.attrib['file']).name,assertions=int(r.attrib['assertions']))
              for r in tree.iter('testcase')]
        require(rows and {r['file'] for r in rows}=={Path(f).name for f in batches[key]} and
                not any(t.tag in {'failure','error','skipped'} for t in tree.iter()),'Incomplete '+key)
        print(key,len(rows),sum(r['assertions'] for r in rows),flush=True)
        return rows
    with ThreadPoolExecutor(max_workers=a.jobs) as pool:
        runs=dict(zip(batches,pool.map(run,batches)))
    require(stamps()==initial,'Retest changed inputs')
    for key in ('C246','C415'):
        contract[key].append('tests/Integration/SuiteRoutesTest.php')
        require(any(r['test']=='testConferenceSessionAndHallClosureUseActualGuestRecords' for r in runs['suite']),
                'Missing FL-195 suite run')
    report=dict(inputs=initial,contracts=contract,runs=runs)
    (logs/'result.json').write_bytes((json.dumps(report,indent=2)+'\n').encode())


def digest_binary(file):
    from hashlib import sha256
    return sha256(file.read_bytes()).hexdigest()


if __name__=='__main__':
    main()
