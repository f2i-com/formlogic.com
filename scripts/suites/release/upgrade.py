"""Upgrade populated databases of the 37 adapted apps from an older release of their packages to the pinned one.

Each database is made and filled with the older package's own schema, migrations and migration runner, then opened
by the new package's. Records, indexes, triggers and the migration journal must survive, and a second opening must
change nothing. Name every older release that a customer may still run: --from <packages> can be repeated.
"""
import argparse
import hashlib
import json
import os
import subprocess
import tempfile
import zipfile
from build import HERE, ADAPTED, AUTH, LEGACY, BOTH, Path, SCHEMAS, matrix, files, check, read, encoded, sha

LIBRARY = 'backend/vendor/softn-kit/Db.php'


def sql(data):
    return {k:v for k,v in data.items() if k=='backend/schema.sql' or (k.startswith('backend/migrations/') and k.endswith('.sql'))}


def older(base, code):
    """A package of an earlier release, checked against its own description."""
    pack = base/code/'pack'
    info = read(pack/'pack.json')
    raw = pack/(info['slug']+'.softn')
    check(info['softnArchive']==raw.name and sha(raw.read_bytes())==info['softnArchiveSha256'],code)
    with zipfile.ZipFile(raw) as archive:
        data = {k:archive.read(k) for k in archive.namelist() if not k.endswith('/')}
    return info, data


def runner(tmp, data):
    """Each package's own migration runner, under a name of its own so that two can be loaded together."""
    raw = data.get(LIBRARY)
    if raw is None:
        return None
    name = 'Kit_'+hashlib.sha256(raw).hexdigest()[:12]
    text = raw.decode().replace('\r\n','\n')
    check(text.count('namespace SoftnKit;')==1 and 'SoftnKit\\' not in text,'Review the migration runner')
    (tmp/(name+'.php')).write_bytes(text.replace('namespace SoftnKit;','namespace '+name+';').encode())
    return name


def run(base, host):
    pins = read(host/'candidate-build.json')['apps']
    check(len(pins)==37,'Expected the guarded host of the 37 adapted apps')
    with tempfile.TemporaryDirectory(prefix='fl-workspace-') as folder:
        tmp = Path(folder).resolve()
        revisions, versions, defaults = {}, {}, []
        for code in ADAPTED:
            info, old = older(base,code)
            new = files(host/'catalogue'/code/'pack')
            slug = info['slug']
            check(slug==read(SCHEMAS/(code+'.json'))['slug'] and slug in pins,code)
            before = json.loads(old['manifest.json'])['databases'][0]['schemaVersion']
            a, b = sql(old), sql(new)
            check(before<=pins[slug]['schema'] and all(b.get(k)==v for k,v in a.items() if k!='backend/schema.sql'),
                  code+' existing migration changed')
            if a['backend/schema.sql']!=b['backend/schema.sql']:
                defaults.append(code)
            for name,data in (('old',a),('new',b)):
                (tmp/code/name).mkdir(parents=True)
                for file,raw in data.items():
                    (tmp/code/name/Path(file).name).write_bytes(raw)
            revisions[code] = dict(before=before,after=pins[slug]['schema'],old=runner(tmp,old),new=runner(tmp,new))
            versions[code] = [info['version'],pins[slug]['version']]
        # FL-001 carries no migration runner of its own. Its schema is the same in every release.
        spare = next(v['new'] for v in revisions.values() if v['new'])
        for code,row in revisions.items():
            check((row['old'] and row['new']) or (code=='FL-001' and row['before']==row['after']==3),code+' has no migration runner')
            row.update(old=row['old'] or spare,new=row['new'] or spare)
        groups = {k:{d[end]:revisions[d[end]] for end in ('source','destination')} for k,d in matrix.DESIGNS.items()}
        groups.update({route:{c:revisions[c]} for c,route in AUTH.items()})
        groups.update({c:{c:revisions[c]} for c in sorted(LEGACY-BOTH)})
        check(set(revisions)=={k for apps in groups.values() for k in apps},'Missing upgrade test')
        (tmp/'cases.json').write_bytes(encoded(dict(sorted(groups.items(),key=lambda item:len(item[1])))))
        env = dict(os.environ,APP_ENV='testing',WORKSPACE_TEST_ROOT=str(tmp),FORMLOGIC_TEST_CATALOGUE=str(host/'catalogue'))
        subprocess.run(['php','-d','xdebug.mode=off',HERE/'upgrade.php'],cwd=tmp,env=env,check=True)
        print('Verified upgrades',len(revisions),'packages',sum(map(len,groups.values())),'populated stores',
              'from',min(v[0] for v in versions.values()),'to',max(v[1] for v in versions.values()))
        print('New installations start from another schema.sql in',len(defaults),'of them:',*defaults,flush=True)


if __name__=='__main__':
    parser=argparse.ArgumentParser(description=__doc__,formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('--from',dest='older',type=Path,required=True,action='append',help='Packages of an older release')
    parser.add_argument('--host',type=Path,required=True)
    a=parser.parse_args()
    for base in a.older:
        run(base.resolve(strict=True),a.host.resolve(strict=True))
