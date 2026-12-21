"""Build a static, offline explorer from public design data and local review evidence."""
import json
from pathlib import Path

def render(design,rows):
    fields=('id','purpose','source','destination','mode','wave','policies','fields','stage','runtime','paths','owner',
            'grants','predicate','scope_note','reason','command','installed_pair','tests','checkpoint','transforms')
    data={
        'apps':{k:{f:v[f] for f in ('name','industry','original_rule')} for k,v in design['apps'].items()},
        'rows':[{f:row.get(f) for f in fields} for row in rows],
    }
    text=json.dumps(data,separators=(',',':'),ensure_ascii=False).replace('<',r'\u003c')
    html=Path(__file__).with_name('explorer.html').read_text(encoding='utf-8')
    return html.replace('<!-- INVENTORY -->',text).encode()
