"""Build or verify a local candidate. Never deploy it or read a working .env."""
import argparse
import hashlib
import json
from pathlib import Path, PurePosixPath
import re
import shutil
import subprocess
import sys
import tempfile
import zipfile

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[2]
SCRATCH = ROOT/'.git/workspace'
API = ROOT/'formlogic/backend'
sys.path.insert(0,str(HERE.parent/'release'))
import package
from build import LEGACY, REVIEWED_PINS
from evidence import digest, require, read

SITE = read(ROOT/'docs/suites/site-14.json')
STOCK = 'e24cf8874341676c1dc93b02d849ac977e973f4a1cda96c0d80c53ca19d01212'
PINS = 'resources/suites/pack-pins.json'
sha = lambda b: hashlib.sha256(b).hexdigest()
encode = lambda obj: (json.dumps(obj,indent=2,sort_keys=True,ensure_ascii=False)+'\n').encode()


def write_zip(out, data):
    require(SCRATCH in out.parents and not out.exists(), 'Use a new private zip in .git/workspace')
    with zipfile.ZipFile(out,'x') as z:
        for k,v in sorted(data.items()):
            require(re.fullmatch(r'[\w./@ +()-]+',k) and not PurePosixPath(k).is_absolute()
                    and not set(k.split('/')) & {'..','.env','.git','node_modules','storage','logs'},k)
            item=zipfile.ZipInfo(k)
            item.create_system=3
            item.external_attr=(0o100755 if k.endswith('/softn-runner-linux-x86_64') else 0o100644)<<16
            z.writestr(item,v,compress_type=zipfile.ZIP_DEFLATED,compresslevel=6)
    with zipfile.ZipFile(out) as z:
        require(sorted(data)==sorted(z.namelist()) and all(z.read(k)==v for k,v in data.items()),'Archive readback failed')
    checksum=sha(out.read_bytes())
    out.with_suffix('.sha256').write_text(checksum+'  '+out.name+'\n',encoding='ascii')
    print(out.name,checksum,len(data),'files')


def original(overlay):
    require(sha(overlay.read_bytes())==SITE['overlay'],'Supply the original site-14 overlay, never a replacement')
    with zipfile.ZipFile(overlay) as z:
        m=json.loads(z.read('manifest.json'))
        proof=json.loads(z.read('release-37.json'))
        require(m['pins']==SITE['packagePins']==REVIEWED_PINS and proof['publicPins']==STOCK and
                m['enableByDefault'] is False and not proof['deployed'],'Release identity mismatch')
        require(sorted(z.namelist())==sorted([*m['files'],'manifest.json']),'Unexpected overlay entry')
        for k,h in m['files'].items():
            require(sha(z.read(k))==h,'Bad original byte digest '+k)
        require(all(m['files'].get(k)==v for k,v in proof['files'].items()),'Historical evidence mismatch')
        require(set(proof['apps'])==set(SITE['live']['verifiedVersions']),'Missing upgrade')
        for name,h in SITE['migrations'].items():
            require(m['files'][name]==h==digest(API/'resources/suites'/name),'Migration drift '+name)
        require(digest(API/PINS)==STOCK,'Review stock pins before building')
        return m


def inputs(out, base, legacy, overlay):
    original(overlay)
    data={'site14/overlay.zip':overlay.read_bytes()}
    for name,folder,keys in [('stock',base,{f'FL-{i:03d}' for i in range(1,251)}|{'FoodOrders','DogWalking'}),
                             ('legacy',legacy,LEGACY)]:
        for key in keys:
            pack=folder/key/'pack'
            info=read(pack/'pack.json')
            require(info['softnArchive']==info['slug']+'.softn'
                    and re.fullmatch('[a-z0-9-]+',info['slug']),key)
            for f in ['pack.json','install.json',info['softnArchive'],'preview-mobile.jpg','preview-desktop.jpg']:
                p=pack/f
                if f.endswith('.jpg') and not p.is_file(): continue
                require(p.resolve().is_relative_to(folder) and p.is_file(),str(p))
                data[name+'/'+key+'/pack/'+f]=p.read_bytes()
            require(sha((pack/info['softnArchive']).read_bytes())==info['softnArchiveSha256'],key)
    write_zip(out,data)


def candidate(host,overlay):
    old=original(overlay)
    require(SCRATCH in host.parents and not (host/'formlogic/backend/.env').exists(),'Use a guarded checkout')
    parts=package.sources(host)
    require(sha(parts['formlogic/backend/'+PINS])==REVIEWED_PINS,'Refusing downgrade')
    for path,h in old['files'].items():
        if path.startswith(('catalogue/','migrations/')):
            require(sha(parts[path])==h,'Reconcile changed deployed file '+path)
    require(len([x for x in parts if x.endswith('.softn')])==37,'Expected all 37 upgraded packages')
    for key in ('src/Services/Suites/SuitePackage.php','public/index.php'):
        require(b'suite-candidate-guard' not in parts['formlogic/backend/'+key],key)
    require(digest(host/'formlogic/backend'/PINS)==SITE['packagePins'],'Wrong host pins')
    c=read(host/'capabilities.json')
    require(c['manifest']==read(host/'formlogic/backend/resources/suites/blueprints.v1.json')
            and len(c['manifest']['routes'])==450,'Recompile capabilities')
    # Hash the full 252-folder catalogue, including pre-existing entries. No production reads.
    with tempfile.TemporaryDirectory(dir=SCRATCH) as tmp:
        dest=Path(tmp)/'catalogue'
        shutil.copytree(host/'catalogue',dest)
        subprocess.run(['php',API/'bin/index-softn-projects.php',dest],check=True)
        index=(dest/'.formlogic-index.json').read_bytes()
        require(sha(index)==SITE['catalogueIndex'] and len(json.loads(index)['projects'])==252,
                'Catalogue mismatch, do not substitute a stock index')
    subprocess.run(['php','scripts/suites/pin-packs.php','--projects='+str(host/'catalogue')],cwd=host,
                   check=True,env={**__import__('os').environ,'APP_ENV':'testing'})
    print('Verified original archive, migration hashes, combined pins, guest delta and catalogue.')
    return parts,index


def runtime(host):
    root=host/'formlogic/backend/resources/softn-native'
    provenance=read(root/'provenance.json')
    paths={**provenance['modules'], **{'bin/'+k:v for k,v in provenance['runner']['files'].items()},
           **{'wasm/container/'+k:v for k,v in provenance['containerEngines'].items()}}
    for key,expected in paths.items():
        require((root/key).resolve().is_relative_to(root) and sha((root/key).read_bytes())==expected,
                'Runtime identity mismatch '+key)
    for key in ['LICENSE','NOTICE','provenance.json','SOFTN-RUNNER-THIRD-PARTY-LICENSES.txt',
                'ZIPP-THIRD-PARTY-LICENSES.txt','wasm/SOURCE.json','wasm/zipp_wasm.mjs','wasm/zipp_wasm_bg.wasm']:
        paths[key]=sha((root/key).read_bytes())
    require(len(paths)==28 and set(paths)=={f.relative_to(root).as_posix() for f in root.rglob('*') if f.is_file()},
            'Review changed runtime directory')
    require('localPhpBuild' in provenance, 'Require the separately qualified PHP engine before packaging')
    require(all(b'C:\\\\Users' not in (root/key).read_bytes() and b'E:\\\\repos' not in (root/key).read_bytes()
                for key in ('wasm/container/zipp-php.wasm', 'provenance.json')), 'Remap build paths')
    return {'api/resources/softn-native/'+key:(root/key).read_bytes() for key in paths}


def inspect_archive(path):
    checksum=path.with_suffix('.sha256').read_text('ascii').split()[0]
    require(sha(path.read_bytes())==checksum, 'Bundle digest mismatch')
    with zipfile.ZipFile(path) as z:
        manifest=json.loads(z.read('manifest.json'))
        require(manifest['promote'] is False and manifest['stage']=='qualification'
                and manifest['pins']==SITE['packagePins'] and manifest['index']==SITE['catalogueIndex'],
                'Unexpected release or changed promotion policy')
        require(sorted(z.namelist())==sorted(['manifest.json',*manifest['files']]),'Bundle paths changed')
        for key,value in manifest['files'].items():
            require(not PurePosixPath(key).is_absolute() and '\\' not in key and not set(key.split('/')) & {'..','.env','.git'}
                    and sha(z.read(key))==value,'File mismatch '+key)
        require(manifest['files']['api/'+PINS]==manifest['pins'] and
                manifest['files']['catalogue/.formlogic-index.json']==manifest['index'], 'Release identities changed')
        require(sum(k.endswith('.softn') and k.startswith('catalogue/') for k in manifest['files'])==252,
                'Incomplete published catalogue')
        print('Read back',len(manifest['files']),'files including runtime, UI, APIs and catalogue',checksum)


def build(out,host,overlay,dist):
    from browser_runtime import stamp
    subprocess.run([sys.executable,'-B',HERE/'matrix.py','--check'],cwd=ROOT,check=True)
    subprocess.run(['git','diff','--quiet','HEAD','--','formlogic/backend','formlogic/ui','scripts/suites'],
                   cwd=ROOT,check=True)
    baseline=read(ROOT/'docs/suites/owner-journeys.json')['runtime']
    require(stamp(host,dist)==baseline['owner'] and stamp(host,dist,True)==baseline['legacy'],
            'Repeat both browser suites against the final backend and frontend')
    parts,index=candidate(host,overlay)
    m=read(ROOT/'docs/suites/operational-matrix.json')
    require(m['pins']==REVIEWED_PINS and m['blueprints']==sha(parts['formlogic/backend/resources/suites/blueprints.v1.json']),
            'Evidence is for a different package set')
    require(SCRATCH in dist.parents and (dist/'index.html').is_file() and (dist/'sw.js').is_file(),'Build the UI first')
    paths=subprocess.check_output(['git','ls-files','-z','formlogic/backend'],cwd=ROOT).decode().split('\0')
    data={'catalogue/.formlogic-index.json':index,'evidence/operational-matrix.json':encode(m)}
    data.update(runtime(host))
    require(all(sha(data['api/resources/softn-native/wasm/container/'+key])==value
                for key,value in m['release']['phpEngine'].items()),'Different release engine')
    data['api/resources/softn-knowledge.json']=(host/'formlogic/backend/resources/softn-knowledge.json').read_bytes()
    for rel in paths:
        if not rel: continue
        key=rel.removeprefix('formlogic/backend/')
        if not key.startswith(('bin/','src/','config/','database/','resources/','public/')) and key not in (
                'composer.json','composer.lock','VERSION','.htaccess'): continue
        f=ROOT/rel
        require(not f.is_symlink() and not f.name.startswith('.env') and f.suffix not in ('.sqlite','.db','.key','.log'),key)
        if f.suffix=='.pem':
            require(key=='resources/cacert.pem' and set(re.findall(rb'-----BEGIN ([^\\r\\n-]+)-----',f.read_bytes()))
                    =={b'CERTIFICATE'} and b'PRIVATE KEY' not in f.read_bytes(),key)
        data['api/'+key]=f.read_bytes()
    for rel,raw in parts.items():
        if rel.startswith('formlogic/backend/'):
            data['api/'+rel.removeprefix('formlogic/backend/')]=raw
    for f in (host/'catalogue').glob('*/pack/*'):
        require(f.is_file() and not f.is_symlink() and f.suffix in ['.json','.softn','.jpg'],str(f))
        data[f.relative_to(host).as_posix()]=f.read_bytes()
    for f in dist.rglob('*'):
        if not f.is_file(): continue
        key=f.relative_to(dist).as_posix()
        require(not f.is_symlink() and not key.startswith(('api/','extensions/')) and
                f.suffix not in ('.php','.map','.pem','.key','.sqlite','.log') and not f.name.startswith('.env'),key)
        data['public/'+key]=f.read_bytes()
    for name in ('PRODUCTION-READINESS.md','worker-operations.md','suites.env.example'):
        data['operations/'+name]=(ROOT/'docs/suites'/name).read_bytes()
    for name in ('formlogic-suite-worker.timer','formlogic-suite-worker.service'):
        data['operations/'+name]=(HERE.parent/'worker'/name).read_bytes()
    for name in ('rc-homes.json','owner-journeys.json','installed-scenarios.json','operational-installations.json',
                 'operational-pairs.json','operational-guests.json','operational-imports.json','operational-reviews.json'):
        data['evidence/'+name]=(ROOT/'docs/suites'/name).read_bytes()
    require(all(b'suite-candidate-guard' not in raw for k,raw in data.items() if k.endswith('.php')),
            'Found a test bootstrap')
    require('api/bin/suite-migrate.php' in data and 'api/src/Services/Suites/SuiteRollout.php' in data,'Untracked lifecycle sources')
    data['manifest.json']=encode(dict(schema=1,version='2026-12-22.rc2',stage='qualification',promote=False,
        source=subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip(),
        prior=SITE['applicationCommit'],originalOverlay=SITE['overlay'],pins=REVIEWED_PINS,index=SITE['catalogueIndex'],
        migrations=SITE['migrations'],files={k:sha(v) for k,v in data.items()}))
    write_zip(out,data)
    inspect_archive(out)


if __name__=='__main__':
    cli=argparse.ArgumentParser(description=__doc__)
    cli.add_argument('mode',choices=['inputs','verify','build','inspect'])
    for key in ('host','overlay','base','legacy','dist','out'):
        cli.add_argument('--'+key,type=lambda p:Path(p).resolve())
    a=cli.parse_args()
    needed={'inputs':['out','base','legacy','overlay'],'verify':['host','overlay'],'build':['host','overlay','dist','out'],'inspect':['out']}
    for name in needed[a.mode]:
        if not getattr(a,name): cli.error('Supply --'+name)
    if a.mode=='inspect': inspect_archive(a.out)
    elif a.mode=='inputs': inputs(a.out,a.base,a.legacy,a.overlay)
    elif a.mode=='verify': candidate(a.host,a.overlay)
    else: build(a.out,a.host,a.overlay,a.dist)
