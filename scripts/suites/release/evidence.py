"""Record only observed release checks. Never promote their results to public availability."""
import argparse
import hashlib
import json
from pathlib import Path
import re
import subprocess
import sys
import xml.etree.ElementTree as ET

HERE=Path(__file__).resolve().parent
ROOT=HERE.parents[2]
OUTPUT=ROOT/'docs/suites/release-37.json'
API=ROOT/'formlogic/backend'
UI=ROOT/'formlogic/ui/src'
LEGACY={'C004','C371',*('C%d'%n for n in range(153,163))}
AUTHORITIES={'C075','C176','C253','C260','C281'}
EARLIER={'C007','C043','C076','C424','C429'}


def require(ok,why):
    if not ok:
        raise ValueError(why)


def read(file):
    return json.loads(file.read_bytes())


def digest(file):
    return hashlib.sha256(file.read_bytes().replace(b'\r\n',b'\n')).hexdigest()


def inputs():
    paths=set()
    for folder in [HERE,API/'src/Services/SuiteSetup',UI/'components/suites/setup']:
        paths.update(f for f in folder.rglob('*') if f.suffix in ('.py','.sql','.php','.tsx','.ts','.cjs','.css'))
    paths.update(UI/f for f in ('pages/apps/SuiteSetup.tsx','components/suites/ConnectionReview.tsx',
        'components/suites/SuiteWorkspace.tsx','components/apps/ownerDecisions.ts','components/apps/OwnerDecisionFields.tsx',
        'components/apps/workspaceCandidate.ts','components/apps/workspaceManifests.generated.ts','lib/api.ts'))
    paths.update(API/f for f in ['src/Controllers/SuiteSetupController.php','public/index.php','resources/suites/pack-pins.json',
        'resources/suites/catalogue.v1.json','src/Services/Workspace/ReviewedApps.php','src/Services/NativeAppVersions.php',
        'src/Services/SoftnAppTools.php','tests/Unit/NativeAppVersionsTest.php'])
    paths.update(HERE.parent/f for f in ['candidate-guard.php','authorities/stage.py','authorities/AcceptedAuthority.php','handoffs/matrix.py'])
    paths.update(ROOT/'docs/suites'/f for f in ['handoffs.json','authority-trials.json','paired-browser.json'])
    return {f.relative_to(ROOT).as_posix():digest(f) for f in sorted(paths)}


def tests(xml):
    rows=list(ET.parse(xml).iter('testcase'))
    require(rows and all(not len(r) and int(r.get('assertions'))>0 for r in rows),'Failed or missing checks '+str(xml))
    return {r.get('name'):int(r.get('assertions')) for r in rows}


def validate(data):
    require(data['inputs']==inputs(),'Candidate changed. Repeat the affected checks before recording release-37.json')
    inventory=read(API/'resources/suites/catalogue.v1.json')
    keys=set(read(ROOT/'docs/suites/handoffs.json')['cases'])|AUTHORITIES|LEGACY
    require(len(keys)==37 and set(data['routes'])==keys and len(data['apps'])==37,'Incomplete private release')
    require(data['pins']==digest(API/'resources/suites/pack-pins.json') and not data['deployed'],'The pinned packages changed')
    stock=read(API/'resources/suites/pack-pins.json')
    for key,row in data['routes'].items():
        d=inventory['routes'][key]
        for end in ('source','destination'):
            code=d[end]
            version=stock[inventory['apps'][code]['slug']]['version']
            require(row[end]==code and row[end+'Version']==version,key+' pair mismatch')
            require(code not in data['apps'] or data['apps'][code]['version']==version,code+' pin mismatch')
        require(row['assertions']>0 and not row['enabled'],key+' missing result')
        if key in LEGACY:
            require(len(row['checks'])>=2 and 'browser' not in row,key+' legacy tests')
        else:
            expected='standard-wizard' if key in AUTHORITIES else 'lookup' if key=='C442' else 'reviewed'
            require(row['browser']['recipient']==expected and row['browser']['viewports']==[390,1440]
                    and row['browser']['history']=='reopened'
                    and row['browser']['owner']==('sent' if expected=='reviewed' else 'granted'),key+' incomplete browser')
    return data


def record(a):
    from build import REVIEWED_PINS
    from release.families import CASES
    from package import inventory as bundle_files
    host=a.host.resolve()
    root=(ROOT/'.git/workspace').resolve()
    for path in [host,a.legacy,a.setup,a.browser,a.upgrades,a.retained,*a.native,a.families]:
        require(root in path.resolve(strict=True).parents,'Expected isolated evidence')
    marker=read(host/'candidate-build.json')
    require(marker['pins']==REVIEWED_PINS==digest(host/'formlogic/backend/resources/suites/pack-pins.json'),'Unexpected candidate')
    for script in ['catalogue.php','selectors.php']:
        subprocess.run(['php',HERE/script,host if script=='catalogue.php' else host/'catalogue'],check=True)
    legacy=read(a.legacy/'qualified.json')
    prev=tests(a.legacy/'results.xml')
    setup=read(a.setup/'results.json')
    current=tests(a.setup/'setup.xml')
    logs=(a.setup/'setup.log').read_text(encoding='utf8')
    require(set(re.findall(r'^Authority chain proof (C\d{3})$',logs,re.M))==AUTHORITIES,'Missing authority chain')
    require(legacy['pins']==setup['pins']==marker['pins'] and len(current)==25 and set(legacy['legacy'])==LEGACY,'Wrong package set')
    earlier=tests(a.retained)
    require(all(any(key in name for name in earlier) for key in EARLIER),'Missing retained workflows')
    families=tests(a.families)
    require(len(families)==6 and set(families)=={name for _,name in CASES.values()},'Missing named adapter workflows')
    browser=read(a.browser/'owner-results.json')
    require(len(browser)==25 and sorted(r['route'] for r in browser)==setup['routes'],'Partial browser evidence')
    web={r['route']:r for r in browser}
    guest=a.upgrades.read_text(encoding='utf8')
    older=re.findall(r'^Verified upgrades 37 packages 51 populated stores from (\S+) to \S+$',guest,re.M)
    upgrades=re.findall(r'^\S+ (FL-\d+) (\d+) to (\d+) preserved (\d+)$',guest,re.M)
    require(older and len(upgrades)==51*len(older) and all(int(r[3])>0 for r in upgrades),'Incomplete populated matrix')
    # Every older release a customer may still run has both trials: bare databases, and the installed app.
    native=[read(folder/'results.json') for folder in a.native]
    require(len(native)==len(older)==len({n['older'] for n in native}) and all(n['pins']==marker['pins'] for n in native),
            'Unexpected native rehearsal')
    apps={}
    for slug,pin in sorted(marker['apps'].items()):
        code=slug[:6].upper()
        pack=host/'catalogue'/code/'pack'
        meta=read(pack/'pack.json')
        require(hashlib.sha256((pack/(slug+'.softn')).read_bytes()).hexdigest()==meta['softnArchiveSha256']
            and pin['version']==meta['version'] and any(r[0]==code and int(r[2])==pin['schema'] for r in upgrades),code)
        recovery={}
        for run in native:
            trial=run['results'][code]
            require(trial['slug']==slug and trial['candidate']==pin['version'] and trial['newSchema']==pin['schema']
                    and trial['stage']=='complete' and trial['snapshot']=='restored' and trial['history'].startswith('restored'),
                    'Missing upgrade and recovery proof for '+code)
            require(trial['original'] not in recovery,'Repeated older release of '+code)
            recovery[trial['original']]={k:trial[k] for k in ('oldSchema','newSchema','snapshot','history','verifiedMigrations')}
        apps[code]=dict(version=pin['version'],schema=pin['schema'],archive=meta['softnArchiveSha256'],project=pin['project'],
                        recovery=recovery)
    inventory=read(API/'resources/suites/catalogue.v1.json')
    pins=read(host/'formlogic/backend/resources/suites/pack-pins.json')
    routes={}
    for key in sorted(LEGACY|set(web)):
        d=inventory['routes'][key]
        row={'enabled':False,'purpose':d['purpose']}
        for end in ('source','destination'):
            row[end]=d[end]
            row[end+'Version']=pins[inventory['apps'][d[end]]['slug']]['version']
        if key in LEGACY:
            proof=legacy['routes'][key]
            row.update(path='Existing suite wizard',checks=proof['checks'],assertions=sum(prev[k] for k in proof['checks']))
        else:
            cases=[n for n in current if key in n]
            require(len(cases)==1,key)
            screens={}
            for side in ['owner']+([] if key in AUTHORITIES else ['recipient']):
                for size in ['desktop','mobile']:
                    image=a.browser/f'{key}-{side}-{size}.png'
                    require(image.is_file() and image.stat().st_size>1000,'Missing screenshot '+image.name)
                    screens[side+'-'+size]=hashlib.sha256(image.read_bytes()).hexdigest()
            row.update(path='Owner release then suite wizard' if key in AUTHORITIES else 'Scoped lookup' if key=='C442'
                       else 'Owner release and independent review',checks=cases,assertions=current[cases[0]],
                       browser={k:web[key][k] for k in ('owner','recipient','history','viewports','revoked')},screenshots=screens)
        routes[key]=row
    result=dict(schema=2,deployed=False,pins=marker['pins'],inputs=inputs(),files=bundle_files(host),
                scope='Isolated installation, owner consent and defined operations only. No live grants or automated posting.',
                tests={label:dict(count=len(suite),assertions=sum(suite.values())) for label,suite in [
                    ('legacyAndRelated',prev),('ownerSetup',current),('otherAffected',earlier),('namedFamilies',families)]},
                matchingDeclarations=450,wizardRecipes=430,populatedStores=len(upgrades),apps=apps,routes=routes)
    validate(result)
    OUTPUT.write_bytes((json.dumps(result,ensure_ascii=False,indent=2)+'\n').encode())


if __name__=='__main__':
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--check',action='store_true')
    for name in ['host','legacy','setup','browser','upgrades','retained','families']:
        parser.add_argument('--'+name,type=Path)
    parser.add_argument('--native',type=Path,action='append',help='One native-upgrade.py output for each older release')
    args=parser.parse_args()
    if not args.check:
        record(args)
    print('Verified 37 private suite routes',validate(read(OUTPUT))['tests'])
