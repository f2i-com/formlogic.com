"""Offline design checks only. Run with Python 3.10+ from any directory."""
import json,collections,csv
from pathlib import Path
root=Path(__file__).resolve().parent
data=json.loads((root/'connections.json').read_text(encoding='utf-8'))
a=data['apps']; r=data['connections']; types=data['field_types']
assert set(a)=={f'FL-{i:03}' for i in range(1,251)}
assert len({v['slug'] for v in a.values()})==250
assert len({v['industry'] for v in a.values()})==25
assert len(r)==len({q['id'] for q in r})==450
assert len({(q['source'],q['source_hint'],q['destination'],q['destination_hint']) for q in r})==450
assert len({q['purpose'] for q in r})==450
for q in r:
 x,y=q['source'],q['destination'];f=q['fields']
 assert x!=y and q['source_hint'] in a[x]['brief_tables'] and q['destination_hint'] in a[y]['brief_tables'],q
 assert q['enabled'] is False and q['verification']=='brief-only'
 assert q['mode'] in {'Finance','Restricted','Propose','Lookup'} and q['wave'] in range(1,5)
 assert f and len(set(f))==len(f) and set(f)<=types.keys()
 if any(types[k]=='minor' for k in f):assert 'currency' in f and 'finance' in q['policies']
 if any(types[k]=='decimal' for k in f):assert 'unit' in f,q
 if q['mode']=='Restricted':assert 'private' in q['policies']
 if q['mode']=='Lookup':assert 'read-only' in q['policies']
for k,v in a.items():
 assert v['slug'].startswith(k.lower()+'-') and v['original_rule']
 assert v['incoming'] or v['outgoing']
 for field,index in [('incoming','destination'),('outgoing','source')]:
  assert v[field]==[q['id'] for q in r if q[index]==k]
rows=list(csv.DictReader((root/'connections.csv').open(encoding='utf-8-sig')))
assert len(rows)==len(r)
for p,q in zip(rows,r):
 assert [p[k] for k in ['ID','From','To','Task','Allowed fields']]==[q['id'],q['source'],q['destination'],q['purpose'],', '.join(q['fields'])]
assert (root/'App-directory.md').read_text(encoding='utf-8').count('## FL-')==250
print('PASS | 250 apps, 25 industries, 450 routes. Static checks only.')
print('Pairs',len({tuple(sorted((q['source'],q['destination']))) for q in r}))
print('Cross-industry',sum(a[q['source']]['industry']!=a[q['destination']]['industry'] for q in r))
for key in ('mode','wave'):print(key,dict(collections.Counter(q[key] for q in r)))
