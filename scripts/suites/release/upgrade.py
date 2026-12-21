"""Check the assembled migrations against stock schemas, then reopen each populated app."""
import argparse
import os
import subprocess
import tempfile
from build import HERE, AUTH, LEGACY, BOTH, Path, SCHEMAS, matrix, files, check, read, encoded, sha


def run(base, host, stage):
    changes=read(host/'candidate-build.json')['changes']
    with tempfile.TemporaryDirectory(prefix='fl-workspace-') as folder:
        tmp=Path(folder).resolve()
        revisions={}
        for slug,pin in sorted(changes.items()):
            code=slug[:6].upper()
            stock=base/code/'pack'
            candidate=host/'catalogue'/code/'pack'
            expected=read(SCHEMAS/(code+'.json'))
            approved=read(host/'docs/connections/schemas'/(code+'.json'))
            for pack,schema in [(stock,expected),(candidate,approved)]:
                check(slug==schema['slug'] and sha((pack/(slug+'.softn')).read_bytes())==schema['staged_archive_sha256'],code)
            old=files(stock)
            new=files(candidate)
            library='backend/vendor/softn-kit/Db.php'
            if code=='FL-001':
                check(pin['schema']==expected['schema_version']==3 and
                      {k:v for k,v in old.items() if k.endswith('.sql')}==
                      {k:v for k,v in new.items() if k.endswith('.sql')},'Review equipment hire schema')
            else:
                check(old[library]==new[library],code+' migration runner changed')
                if not (tmp/'Db.php').exists():
                    (tmp/'Db.php').write_bytes(old[library])
                check((tmp/'Db.php').read_bytes()==old[library],code+' alternate runner')
            dest=tmp/code
            dest.mkdir()
            for filename,raw in new.items():
                if filename=='backend/schema.sql' or (filename.startswith('backend/migrations/') and filename.endswith('.sql')):
                    check(filename not in old or old[filename]==raw,code+' existing migration changed')
                    (dest/Path(filename).name).write_bytes(raw)
            revisions[code]=dict(stock=expected['schema_version'],next=pin['schema'])
        groups={k:{d[end]:revisions[d[end]] for end in ('source','destination')} for k,d in matrix.DESIGNS.items()}
        groups.update({route:{c:revisions[c]} for c,route in AUTH.items()})
        groups.update({c:{c:revisions[c]} for c in sorted(LEGACY-BOTH)})
        check(set(revisions)=={k for apps in groups.values() for k in apps},'Missing upgrade test')
        (tmp/'cases.json').write_bytes(encoded(dict(sorted(groups.items(),key=lambda item:len(item[1])))))
        env=dict(os.environ,APP_ENV='testing',WORKSPACE_TEST_ROOT=str(tmp),FORMLOGIC_AUTHORITY_STAGE=str(stage))
        subprocess.run(['php',HERE/'upgrade.php'],cwd=tmp,env=env,check=True)
        print('Verified upgrades',len(revisions),'packages',sum(map(len,groups.values())),'populated stores')


if __name__=='__main__':
    parser=argparse.ArgumentParser(description=__doc__)
    for name in ['catalogue','host','stage']:
        parser.add_argument('--'+name,type=Path,required=True)
    a=parser.parse_args()
    run(a.catalogue.resolve(strict=True),a.host.resolve(strict=True),a.stage.resolve(strict=True))
