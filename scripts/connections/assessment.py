"""Offline mapping worklist. Column and operation names are evidence, never grants."""
from functools import lru_cache
import json
from pathlib import Path

BASE = Path(__file__).resolve().parents[2]/'docs/connections/schemas'


@lru_cache(maxsize=250)
def recorded(code):
    return json.loads((BASE/(code+'.json')).read_bytes())


def inspect(row, dictionary, index):
    checks={}
    for side in ('source','destination'):
        code=row[side]
        name=row.get('verified_hints',{}).get(side,row[side+'_hint'])
        schema=recorded(code)
        pin=index[code]
        if any(schema.get(k)!=pin.get(k) for k in ('slug','version','source_sha256','backend_sha256','archive_sha256')):
            raise ValueError('Re-probe stale schema '+code)
        table=schema['tables'].get(name,{})
        columns=table.get('columns',{})
        if list(columns)!=pin['tables'].get(name,[]):
            raise ValueError('Drift in '+code+'.'+name)
        handlers={}
        for path,handler in schema['route_handlers'].items():
            method,url=path.split(' ',1)
            if name in url.split('/') and not any(seg in url.split('/') for seg in ('audit','export','delete')):
                if (side=='source' and method=='GET') or (side=='destination' and method in ('POST','PUT','PATCH')):
                    handlers[path]=handler
        checks[side]=dict(table=name,primary_key=table.get('primary_key',[]),
            state_columns=[k for k in columns if k in ('version','status','is_demo','is_internal','updated_at',
                'approved_at','approved_by','voided','published_at','accepted_at','completed_at','cancelled_at')],
            operation_candidates=handlers,roles=schema['install_roles'])
    # Deliberately avoid synonym, suffix, date/currency and name-based matching.
    # A column of the right type is not evidence of approval or publication.
    source=recorded(row['source'])['tables'].get(checks['source']['table'],{}).get('columns',{})
    checks['fields']={}
    for key in row['fields']:
        field={'design_type':dictionary[key]}
        if key in source:
            field['same_name_source_type']=source[key]
        if key in row['paths']:
            field['reviewed_path']=row['paths'][key]
        checks['fields'][key]=field
    checks['unresolved']=[k for k,v in checks['fields'].items() if 'reviewed_path' not in v]
    checks['grant_floor']=['lookup' if row['mode']=='Lookup' else 'propose',*row['policies']]
    return checks


def describe(row, checks):
    print(row['id'],row['purpose'],'('+row['mode']+')')
    for side in ('source','destination'):
        state=checks[side]
        print(' ',row[side],row[side+'_evidence'].get('version','?'),state['table'])
        print('   Rule',row[side+'_evidence'].get('original_rule'))
        print('   Review state columns',', '.join(state['state_columns']) or 'none')
        for path,handler in list(state['operation_candidates'].items())[:6]:
            print('   Candidate',path,handler[0])
    print('  Unresolved fields',', '.join(checks['unresolved']) or 'none')
    print('  Remaining',row['reason'] or 'Individual activation and consent')
