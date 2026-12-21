"""Offline SoftN inventory and resumable acceptance runs. Use only trusted checkout fixtures."""
import argparse
import collections
import concurrent.futures
import hashlib
import io
import json
import os
from pathlib import Path
import subprocess
import sys
import time
import zipfile

ROOT = Path(__file__).resolve().parents[1]
BUNDLED = ROOT / 'formlogic/backend/resources/softn-packs'
DOC = ROOT / 'docs/workspace'
PILOTS = ['FL-111','FL-112','FL-113','FL-115','FL-116','FL-117','FL-243']
SHA = lambda b: hashlib.sha256(b).hexdigest()


def read(p):
    return json.loads(p.read_bytes())


def write(p, value):
    tmp = p.with_suffix('.writing')
    tmp.write_text(value, encoding='utf-8', newline='\n')
    tmp.replace(p)


def require(ok, reason):
    if not ok:
        raise ValueError(reason)


def inspect(folder, origin, profiles,legacy):
    t = time.monotonic()
    row = dict(source=origin, evidence=str(folder.name if origin=='bundled' else folder.parent.name+'/pack') + '/pack.json',
               slug=folder.name if origin=='bundled' else folder.parent.name, version=None, category=None,
               sha256=None, profile=None, mode=[], outcome='failed', reason=None)
    try:
        for f in ['pack.json','install.json']:
            require(not (folder/f).is_symlink(), 'linked metadata')
        m=read(folder/'pack.json')
        slug=m['slug']
        row.update(slug=slug,version=m['version'],category=m['category'],profile=profiles.get(slug))
        require(m['itemType']=='softn_app' and slug==m['id'] and m['softnArchive']==slug+'.softn'
                and Path(slug).name==slug and '/' not in slug and '\\' not in slug,'pack identity')
        archive=folder/m['softnArchive']
        require(not archive.is_symlink(), 'linked archive')
        blob=archive.read_bytes()
        row.update(sha256=SHA(blob),installSha256=SHA((folder/'install.json').read_bytes()))
        require(m.get('softnArchiveSha256',row['sha256'])==row['sha256'],'archive digest')
        i=read(folder/'install.json')
        require(i['packMeta']['id']==slug and i['packMeta']['version']==m['version'],'install identity')
        with zipfile.ZipFile(io.BytesIO(blob)) as z:
            names=z.namelist()
            require(len(set(names))==len(names) and not any('..' in Path(n).parts or '\\' in n or ':' in n or n.startswith('/') for n in names)
                    and sum(x.file_size for x in z.infolist())<100_000_000 and z.testzip() is None,'archive integrity')
            a=json.loads(z.read('manifest.json'))
            expected='formlogic.pack.'+slug.removesuffix('-softn') if origin=='bundled' else slug
            require((a.get('id')==expected or ('id' not in a and slug in legacy and origin!='bundled')) and a.get('version')==m['version'],'manifest identity')
            row['manifestId']=a.get('id')
            require(a['main'] in names and a['backend']['entry'] in names,'entry files')
            row['entry']='source' if b'main.tsx' in z.read(a['main']) else 'compiled'
        bindings=[f['settings']['nativeTableBinding'] for f in i['forms']]
        require(len(i['apps'])==m['appCount']==2 and len(bindings)==m['formCount']>0,'install counts')
        require(set(m['tables'])=={x['table'] for x in bindings} and all(x['columns'] and x['primaryKey'] for x in bindings),'table bindings')
        row['mode']=['softn_only','bundle','link_forms']
        if origin!='bundled':
            require(all(any((folder/('preview-'+view+'.'+ext)).is_file() and
                (folder/('preview-'+view+'.'+ext)).read_bytes().startswith((b'\xff\xd8',b'\x89PNG')) for ext in ('png','jpg'))
                for view in ('desktop','mobile')),'preview')
            require(row['profile'] is not None, 'missing profile or reviewed exception')
        else:
            require(bool(m['screenshots']), 'missing screenshot')
        row.update(outcome='passed',demoDeclared=m.get('demoEnabled') is True)
    except (ValueError,KeyError,TypeError,zipfile.BadZipFile,OSError) as exc:
        row['reason']=str(exc)[:120]
    row['durationMs']=round((time.monotonic()-t)*1000)
    return row


def main():
    p=argparse.ArgumentParser(description=__doc__)
    source=p.add_mutually_exclusive_group()
    source.add_argument('--projects',type=Path)
    source.add_argument('--staged',type=Path,help='Read-only metadata audit. Never runs pack code.')
    p.add_argument('--out',required=True,type=Path)
    p.add_argument('--domain', action='store_true')
    p.add_argument('--imports', action='store_true')
    p.add_argument('--resume',action='store_true')
    p.add_argument('--pending-batches',action='store_true',help='Group pending imports into fresh batches of ten after a full pass')
    p.add_argument('--shard',type=int)
    p.add_argument('--bundled',type=Path,help='Matching BundledWorkspaceTest JSON for a local verification run')
    p.add_argument('--workers',type=int,choices=range(1,5),default=1)
    p.add_argument('--evidence',type=Path,action='append',default=[],
                   help='Prior domain or installation matrix for the same catalogue revision')
    p.add_argument('--require-external',action='store_true')
    args=p.parse_args()
    if (args.domain or args.imports or args.evidence) and not args.projects:
        p.error('Trusted --projects required for execution')
    ext=args.projects or args.staged
    out=args.out.resolve()
    if ext and (out.is_relative_to(ext.resolve()) or not ext.is_dir()):
        p.error('Choose an existing pack root and a separate output folder')
    out.mkdir(exist_ok=True,parents=True)
    expected=read(DOC/'expected.json')
    profiles={k:v['mode'] for k,v in read(ROOT/'formlogic/ui/src/data/turnkeyReceptionists.json').items()}
    special={'dog-walking':'booking','food-orders':'order'}
    projects=sorted(ext.glob('*/pack/pack.json')) if ext else []
    sources=[(x.parent,'bundled') for x in sorted(BUNDLED.glob('*/pack.json'))]
    sources.extend((x.parent,'published' if args.staged else 'development') for x in projects)
    require(profiles|special==read(ROOT/'formlogic/backend/resources/catalogue-profiles.json'),'unreviewed receptionist drift')
    rows=[inspect(d,s,profiles|special,expected['legacyWithoutId']) for d,s in sources]
    inventory=[r['slug'] for r in rows]
    slugs={r['slug'] for r in rows if r['source']!='bundled'}
    missing={'bundled':sorted(set(expected['bundled'])-{r['slug'] for r in rows if r['source']=='bundled'}),
             'external':sorted(set(expected['external'])-slugs)}
    duplicate=sorted(k for k,v in collections.Counter(inventory).items() if v>1)
    unexpected=sorted(set(inventory)-set(expected['bundled']+expected['external']))
    for kind,ids in missing.items():
        rows.extend(dict(slug=x,source=kind,outcome='unavailable',reason='missing from root') for x in ids)
    run=SHA(json.dumps([(r['slug'],r.get('sha256'),r.get('installSha256')) for r in rows]).encode())[:16]
    summary=dict(runId=run,duplicates=duplicate,missing=missing,unexpected=unexpected,
                 externalWithoutNumberedProfile=sorted(slugs-set(profiles)),specialCases=special,
                 profilesWithoutExternalListing=sorted(set(profiles)-slugs),rows=rows)
    previous=out/'matrix.json'
    old=read(previous) if previous.exists() and args.resume else {}
    cache={r['slug']:r for r in old.get('rows',[])} if old.get('runId')==run else {}
    for r in rows:
        for key in ('domain','imports'):
            r[key]=cache.get(r['slug'],{}).get(key,{'outcome':'skipped','reason':'not executed'})
    for path in args.evidence:
        data=read(path)
        require(data['runId']==run,'different catalogue revision')
        for row,prior in zip(rows,data['rows'],strict=True):
            require(row['slug']==prior['slug'] and row.get('sha256')==prior.get('sha256'),'different pack')
            for key in ('domain','imports'):
                if prior[key]['outcome']!='skipped':
                    row[key]=prior[key]
            record=prior.get('imports',{})
            if record.get('outcome')=='passed' and row['source']=='development':
                name=record['evidence']
                require(Path(name).name==name and name.startswith('imports-'),'invalid report path')
                case=prior['evidence'].split('/')[0]
                source_report=read(path.parent/name)['results'][case]
                require(source_report.get('sha256')==row['sha256'] and source_report.get('installSha256')==row['installSha256']
                        and source_report.get('uninstalled')==3 and source_report.get('ok')
                        and all(source_report.get(k) is True for k in row['mode']),'invalid import evidence')
                target=out/name
                results=read(target)['results'] if target.is_file() else {}
                results[case]={k:source_report[k] for k in ['sha256','installSha256','uninstalled','ok',*row['mode']]}
                write(target,json.dumps({'results':results},indent=2)+'\n')
    if args.bundled:
        bundled=read(args.bundled)
        require(set(bundled)==set(expected['bundled']),'bundled qualification inventory mismatch')
        for r in rows:
            if r['source']!='bundled':
                continue
            a=bundled[r['slug']]
            require(a['sha256']==r['sha256'] and a['installSha256']==r['installSha256'] and
                    a['version']==r['version'] and a['outcome']=='passed' and a['uninstalled']==3 and
                    sorted(a['mode'])==sorted(r['mode']) and a['reopened'] and a['csv'] and a['staleRejected']
                    and a['fixture']==SHA((ROOT/'formlogic/backend/tests/Qualification/BundledWorkspaceTest.php').read_bytes()),
                    'bundled evidence mismatch for '+r['slug'])
            r['imports']=dict(outcome='passed',durationMs=a['durationMs'],evidence='docs/workspace/bundled.json#'+r['slug'],
                              operation='install, setup, edit, reopen, stale rejection, CSV, uninstall',reason=None)
    for project,r in zip(projects,rows[len(sources)-len(projects):]):
        fixture=project.parent.parent/'tests/acceptance.test.php'
        if r['domain']['outcome']=='passed' and (not fixture.exists() or SHA(fixture.read_bytes())!=r['domain']['fixture']):
            r['domain']={'outcome':'blocked','reason':'changed or absent domain fixture'}
    def save():
        for r in rows:
            r['runId']=run
            r['domain']['operation']='PHP business acceptance'
            r['imports'].setdefault('operation','install, open, validate and uninstall in three modes')
        counts={k:dict(collections.Counter((r if k=='inventory' else r[k])['outcome'] for r in rows))
                for k in ('inventory','domain','imports')}
        summary['counts']=counts
        write(previous,json.dumps(summary,indent=2,ensure_ascii=False)+'\n')
        lines=['# SoftN verification '+run,'', 'Inventory covers package structure. Domain runs use each project’s PHP acceptance tests. Imports exercise the three install modes and uninstall in isolated MySQL. A skipped stage is unverified.', '',
               '| Slug | Origin | Version | Profile | Structure | Domain | Imports |',
               '| --- | --- | --- | --- | --- | --- | --- |']
        lines.insert(3, 'See [machine-readable details](matrix.json) for archive and fixture hashes, category, test mode, operations, timing and failure evidence. Batch timings include shared MySQL startup. A structural pass does not exercise a browser.\n')
        for r in rows:
            cells=[r['slug'],r['source'],r.get('version') or '—',r.get('profile') or '—',r['outcome'],r['domain']['outcome'],r['imports']['outcome']]
            lines.append('| '+' | '.join(cells)+' |')
        write(out/'matrix.md','\n'.join(lines)+'\n')
        print(run,counts,flush=True)
    save()
    invalid=duplicate or unexpected or missing['bundled'] or (missing['external'] and (ext or args.require_external))
    if invalid or any(r['outcome']=='failed' for r in rows):
        return 1
    tasks=[(f.parent.parent,r) for f,r in zip(projects,rows[len(sources)-len(projects):])]
    tasks.sort(key=lambda v:(PILOTS.index(v[0].name) if v[0].name in PILOTS else 99,v[0].name))
    def domain(pair):
        folder,r=pair
        if not args.domain or r['domain']['outcome']=='passed':
            return
        test=folder/'tests/acceptance.test.php'
        if not test.is_file():
            r['domain']=dict(outcome='blocked',reason='missing domain fixture')
            return
        started=time.monotonic()
        try:
            proc=subprocess.run(['php','-d','error_reporting=E_ALL',test.resolve()],cwd=folder,capture_output=True,timeout=180)
            code=proc.returncode
        except subprocess.TimeoutExpired:
            code=124
        r['domain']=dict(outcome='failed' if code else 'passed',evidence=folder.name+'/tests/acceptance.test.php',
            fixture=SHA(test.read_bytes()),durationMs=round((time.monotonic()-started)*1000),reason='exit '+str(code) if code else None)
    if args.shard is not None and not 0 <= args.shard * 10 < len(tasks):
        p.error('Invalid ten-pack shard number')
    queue=tasks
    if args.pending_batches:
        if args.shard is not None or not args.imports or args.domain:
            p.error('Pending batches require --imports without --shard or --domain')
        queue=[(f,r) for f,r in tasks if r['imports']['outcome']!='passed']
    for start in range(0,len(queue),10):
        if args.shard is not None and start//10!=args.shard:
            continue
        batch=queue[start:start+10]
        with concurrent.futures.ThreadPoolExecutor(4) as pool:
            list(pool.map(domain,batch))
        pending=[(f,r) for f,r in batch if args.imports and r['imports']['outcome']!='passed']
        if pending:
            prefix='imports-retry-' if args.pending_batches else 'imports-'
            target=out/f'{prefix}{start//10:02}.json'
            prior=read(target)['results'] if target.exists() and cache else {}
            temp=target.with_suffix('.new.json')
            if temp.is_file():
                temp.unlink()
            starttime=time.monotonic()
            res=subprocess.run([sys.executable,(args.projects/'_shared/tools/test-mysql-packs.py').resolve(),
                                '--report',temp,*[f.name for f,r in pending]],
                                env={**os.environ,'FORMLOGIC_BACKEND_DIR':str(ROOT/'formlogic/backend'),'PACK_WORKERS':str(args.workers)},capture_output=True)
            results=read(temp)['results'] if temp.is_file() else {}
            report=dict(prior)
            for folder,_ in pending:
                a=results.get(folder.name,{})
                report[folder.name]={k:a[k] for k in ('sha256','installSha256','forms','bundle','softn_only','link_forms','uninstalled','ok') if k in a}
                if not a.get('ok'):
                    message=str(a)
                    report[folder.name]['failure']=next((reason for text,reason in [
                        ('1213 Deadlock','deadlock'),('different SoftN app','incompatible_manifest'),
                        ('no database','database_missing')] if text in message),'installation_failed')
            write(target,json.dumps({'exit':res.returncode,'results':report},indent=2)+'\n')
            if temp.is_file():
                temp.unlink()
            for f,r in pending:
                a=results.get(f.name,{})
                ok=a.get('ok') and all(a.get(mode) is True for mode in r['mode']) and a.get('sha256')==r['sha256'] and a.get('installSha256')==r['installSha256'] and a.get('uninstalled')==3
                r['imports']=dict(outcome='passed' if ok else 'failed',batchMs=round((time.monotonic()-starttime)*1000),
                                  evidence=target.name,reason=None if ok else report[f.name].get('failure','evidence_mismatch'))
        if args.imports or args.domain:
            save()
    return int(any(r[k]['outcome']!='passed' for _,r in tasks if args.shard is None for k in ['imports','domain'] if getattr(args,k)) or
               any(r[k]['outcome'] in ['failed','blocked'] for _,r in tasks for k in ('domain','imports')))


if __name__=='__main__':
    sys.exit(main())
