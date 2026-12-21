"""Rebuild the local route ledger from immutable design + schema and test checkpoints."""
import argparse
import assessment
import explorer
import collections
import hashlib
import json
from pathlib import Path
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]
BASE = ROOT/'docs/connections'
DESIGN = BASE/'design'
STAGES = ['brief-only','schema-verified','fixture-tested','pack-tested','eligible']
REVIEW = BASE/'reviews'
PRIORITY = ['C153','C154','C155','C158','C156','C157','C159','C160']
OUTCOMES = ('passed','blocked','failed','unavailable')


def read(p):
    return json.loads(p.read_bytes())


def digest(p):
    content=p.read_bytes()
    if p.suffix in ('.md','.json','.py','.php','.ts','.tsx'): content=content.replace(b'\r\n',b'\n')
    return hashlib.sha256(content).hexdigest()


def encode(data):
    return (json.dumps(data, ensure_ascii=False, separators=(',',':'))+'\n').encode()


def emit(file, content, check):
    if check:
        if not file.is_file() or file.read_bytes()!=content:
            raise ValueError(f'{file.name} is stale. Regenerate the connection ledger.')
        return
    file.parent.mkdir(parents=True, exist_ok=True)
    temp = file.with_suffix(file.suffix+'.temporary')
    temp.write_bytes(content)
    temp.replace(file)


def verify_design():
    subprocess.run([sys.executable,'-E',str(DESIGN/'validate.py')],check=True)
    data=read(DESIGN/'connections.json')
    blob=subprocess.check_output(['git','hash-object','formlogic/ui/src/data/turnkeyReceptionists.json'],cwd=ROOT,text=True).strip()
    if data['profile_blob'] != blob:
        raise ValueError('Profile identity drift. Reconcile the catalogue before proceeding.')
    routes=data['connections']
    if (len({tuple(sorted([r['source'],r['destination']])) for r in routes})!=425
        or sum(data['apps'][r['source']]['industry']!=data['apps'][r['destination']]['industry'] for r in routes)!=317
        or collections.Counter(r['wave'] for r in routes)!={1:18,2:32,3:188,4:212}):
        raise ValueError('Inventory mismatch')
    return data


def inspect_side(code, hint, app, actual, matrix):
    if not actual or actual['status']!='verified':
        return {'app':code,'status':'unavailable','reason':(actual or {}).get('reason') or 'No verified source'}
    if actual['slug']!=app['slug']:
        raise ValueError(f'{code} changed slug')
    matched=matrix.get(app['slug'],{})
    same=matched.get('sha256')==actual['archive_sha256'] and matched.get('version')==actual['version']
    installed=same and matched['imports']['outcome']=='passed'
    business=same and matched['domain']['outcome']=='passed'
    paths=[op for op in actual['operations'] if hint in op.split('/') and not op.startswith('DELETE')]
    return dict(app=code,status='table-present' if hint in actual['tables'] else 'table-absent',
        table_hint=hint,source_revision=actual['source_sha256'],version=actual['version'],
        installation_test_version=actual['version'] if installed else None,archive_sha256=actual['archive_sha256'],
        operation_candidates=paths,original_rule=app['original_rule'],business_fixture=matched['domain']['evidence'] if business else None,
        evidence=actual['evidence'])


def checkpoint(route, sides, guards, review):
    result=dict(route,stage='brief-only',history=['brief-only'],owner='Unassigned',source_evidence=sides[0],
        destination_evidence=sides[1],policy_fixture=guards,read=None,predicate=None,paths={},transforms={},
        command=None,grants=[],tests=[],evidence=[],installed_pair=None,outcome='blocked',eligible=False)
    if any(s['status']=='unavailable' for s in sides):
        result.update(outcome='unavailable',reason='At least one endpoint has no verified source.')
        return result
    if any(s['status']=='table-absent' for s in sides):
        result['reason']=('Review kit_components against the item and restocking workflow.' if route['source']=='FL-170'
            else 'Verify membership_seasons, renewals and renewal_coverages. Membership alone grants no access.')
        if not review or not review.get('verified_hints'): return result
        result['verified_hints']=review['verified_hints']
    if guards.get('guard_tests')!='passed':
        result.update(outcome='failed',reason='Missing or failed contract guard evidence.')
        return result
    if guards['projection']!='passed':
        result['reason']='Synthetic policy gate blocked this field combination. '+str(guards.get('reason') or '')
        if not review: return result
    if not review:
        result['reason']=f"Verify {route['source']}.{route['source_hint']} eligibility and bind {', '.join(route['fields'])}. "
        result['reason']+=('Check the consumer can request this lookup.' if route['mode']=='Lookup' else
            f"Verify an authorised {route['destination']} domain action or keep the card review-only.")
        if route['wave']==4: result['reason']+=' Specialist approval required.'
        return result
    if review['fingerprint']!=result_fingerprint(route,sides):
        result['reason']='Contract or endpoint changed. Refresh mapping and pack evidence.'
        return result
    stage=review['stage']
    if stage not in STAGES or set(review['paths'])-set(route['fields']):
        raise ValueError(f"Invalid mapping {route['id']}")
    for path,sha in review['files'].items():
        target=(ROOT/path).resolve()
        if not target.is_relative_to(ROOT) or not target.is_file() or digest(target)!=sha:
            result['reason']=f'Evidence changed at {path}. Repeat domain tests before advancing.'
            return result
    for key in ['owner','read','predicate','paths','transforms','command','grants','tests','installed_pair','evidence']:
        result[key]=review[key]
    if not all(result[k] for k in ['read','predicate','paths','tests','evidence','owner','grants','command']):
        raise ValueError(f"Incomplete review {route['id']}")
    if stage in ['pack-tested','eligible'] and not result['installed_pair']:
        raise ValueError('Tested installations required')
    result.update(stage=stage,history=STAGES[:STAGES.index(stage)+1],reason=review['limitations'])
    if 'runtime' in review:
        if stage not in ('pack-tested','eligible') or review['runtime'] not in ('review','lookup','native','return'):
            raise ValueError('Unsupported runtime classification')
        result['runtime']=review['runtime']
    # A passing test does not switch on a route. Eligibility is a separate reviewed decision.
    if stage=='eligible':
        if guards.get('projection')!='passed' or not review.get('approval') or (route['wave']==4 and not review.get('specialist')) or review['limitations']:
            raise ValueError('Missing approval or unresolved limitation')
        result.update(eligible=True,outcome='passed',approval=review['approval'],
            scope_note=review.get('scope_note') or review['command'])
    return result


def result_fingerprint(route,sides):
    revisions=[[s.get(k) for k in ('source_revision','version','archive_sha256')] for s in sides]
    return hashlib.sha256(encode([route,revisions])).hexdigest()


def grouping(rows,field):
    groups={}
    for row in rows:
        for k in field(row):
            out=groups.setdefault(str(k),dict.fromkeys(OUTCOMES,0))
            out[row['outcome']]+=1
    return dict(sorted(groups.items()))


def review_queue(rows):
    """Prefer unexplored mappings, then command/review gaps in tested subsets.
    Existing approvals, unsupported contracts and unverified sources stay separate.
    """
    pending=[r for r in rows if r['outcome']=='blocked' and r['policy_fixture']['projection']=='passed'
             and all(r[side+'_evidence']['status']=='table-present' or side in r.get('verified_hints',{})
                     for side in ('source','destination'))]
    return [r['id'] for stage in ('brief-only','fixture-tested','pack-tested','schema-verified')
            for r in pending if r['stage']==stage]


def generate(check=False, resume=None):
    design=verify_design()
    compiled=dict(design_sha256=digest(DESIGN/'connections.json'),field_types=design['field_types'],
                  routes={q['id']:q for q in design['connections']})
    emit(ROOT/'formlogic/backend/resources/workspace/routes.v1.json',encode(compiled),check)
    ix=read(BASE/'schemas/index.json')['apps']
    if set(ix)!=set(design['apps']): raise ValueError('Unequal source and design inventories')
    old=read(ROOT/'docs/workspace/qualification/source/matrix.json')
    matrix={p['slug']:p for p in old['rows']}
    guards=read(BASE/'policy-evidence.json')['routes']
    reviews={}
    batches={}
    for p in sorted(REVIEW.glob('*.json')):
        entries=read(p)
        if set(reviews)&set(entries): raise ValueError(f'Duplicate review {p.name}')
        reviews.update(entries)
        batches.update({rid:p.stem for rid in entries})
    ids={r['id'] for r in design['connections']}
    if set(reviews)-ids or set(guards)!=ids: raise ValueError('Unknown or missing route evidence')
    rows=[]
    cases=read(BASE/'regression.json')['apps']
    if set(cases)!=set(ix): raise ValueError('Missing endpoint acceptance evidence')
    for code,case in cases.items():
        report=matrix[ix[code]['slug']]
        if case['fixture']!=report['domain']['fixture'] or case['archive']!=ix[code]['archive_sha256'] or (
            case['version']!=ix[code]['version'] or case['rule']!=design['apps'][code]['original_rule']):
            raise ValueError('Refresh business regression for '+code)
    checks={}
    for r in design['connections']:
        guard=guards[r['id']]
        sides=[]
        for side in ['source','destination']:
            key=r[side]
            app=design['apps'][key]
            if guard[side]!=key or guard[side+'_rule_sha256']!=hashlib.sha256(app['original_rule'].encode()).hexdigest():
                raise ValueError(f'Wrong policy fixture {key}')
            evidence=inspect_side(key,r[side+'_hint'],app,ix.get(key),matrix)
            sides.append(evidence|dict(regression=cases[key]['result'],fixture_sha256=cases[key]['fixture']))
        review=reviews.get(r['id'])
        for side,table in (review or {}).get('verified_hints',{}).items():
            if side not in ('source','destination') or table not in ix[r[side]]['tables']:
                raise ValueError('Missing reviewed alternative table')
        record=checkpoint(r,sides,guard,review)
        record['fingerprint']=result_fingerprint(r,sides)
        for endpoint in sides:
            if endpoint['regression']!='passed':
                record.update(outcome=endpoint['regression'],eligible=False,reason='Repeat native fixture for '+endpoint['app'])
        record['checkpoint']='reviews/'+batches[r['id']]+'.json' if review else None
        record['protocol_case']='ReviewJournalTest::testProtocol#'+r['id']
        checks[r['id']]=assessment.inspect(record,design['field_types'],ix)
        record['assessment']='assessment.json#'+r['id']
        rows.append(record)
    emit(BASE/'assessment.json',encode(checks),check)
    rows.sort(key=lambda x:(x['wave'],PRIORITY.index(x['id']) if x['id'] in PRIORITY else len(PRIORITY),x['id']))
    coverage={k:grouping(rows,func) for k,func in dict(
        wave=lambda x:[x['wave']],policy=lambda x:x['policies'],app=lambda x:[x['source'],x['destination']],
        mode=lambda x:[x['mode']],version=lambda x:[x['source_evidence'].get('version','?')+' -> '+x['destination_evidence'].get('version','?')]
    ).items()}
    coverage['installed_pair']=grouping(rows,lambda r:[
        r['installed_pair']['source']+' -> '+r['installed_pair']['destination'] if r['installed_pair'] else 'No installed pair recorded'])
    coverage['runtime']=grouping(rows,lambda r:[r.get('runtime','unregistered')])
    coverage['stage']=grouping(rows,lambda r:[r['stage']])
    needs_work=review_queue(rows)
    summary=dict(stages=collections.Counter(r['stage'] for r in rows),outcomes=collections.Counter(r['outcome'] for r in rows),
        endpoints=collections.Counter(case['result'] for case in cases.values()),
        design_sha256=digest(DESIGN/'connections.json'),enabled=0,coverage=coverage,next_review=needs_work[:10])
    emit(BASE/'coverage.json',encode(summary),check)
    emit(BASE/'explorer.html',explorer.render(design,rows),check)
    emit(BASE/'ledger.json',encode(dict(format=1,design_sha256=summary['design_sha256'],connections=rows)),check)
    lines=['# Connection review queue','',
        'Every design route starts disabled. Eligibility applies only to the approved subset. Inspect each limitation before use. A verified table name alone does not advance the stage.',
        '', '[Per-route evidence](ledger.json) · [Coverage by app, policy, mode, wave and version](coverage.json)', '',
        '| ID | Wave | From → To | Mode | Purpose | Stage | Installed workflow | Remaining check |','| --- | --- | --- | --- | --- | --- | --- | --- |']
    for r in rows:
        reason=str(r['reason'] or r.get('scope_note') or '—').replace('|','/')
        lines.append(f"| {r['id']} | {r['wave']} | {r['source']} → {r['destination']} | {r['mode']} | {r['purpose']} | {r['stage']} | {r.get('runtime','—')} | {reason} |")
    emit(BASE/'ledger.md',('\n'.join(lines)+'\n').encode(),check)
    print(summary['stages'],summary['outcomes'],'Next review',needs_work[:10])
    if resume:
        rid=needs_work[0] if resume=='next' and needs_work else resume
        found=next((x for x in rows if x['id']==rid),None)
        if found:
            print('Stage',found['stage'],'Checkpoint',found['checkpoint'] or 'none')
            assessment.describe(found,checks[rid])
            if found['tests']: print('Recheck',', '.join(found['tests'][:3]))
        elif rid!='next': raise ValueError('Unknown route '+rid)
    if summary['outcomes'].get('failed'): raise SystemExit(1)


if __name__=='__main__':
    p=argparse.ArgumentParser(description=__doc__)
    p.add_argument('--check',action='store_true',help='Fail on stale checkpoints')
    p.add_argument('--resume',nargs='?',const='next',help='Print the next mapping task or a specific ID')
    args=p.parse_args()
    generate(args.check,args.resume)
