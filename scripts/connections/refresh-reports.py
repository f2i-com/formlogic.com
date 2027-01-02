"""Record the releases and the test results in the mapping reports after the apps were released again.

Takes the versions and digests from docs/connections/schemas and the counts from the logs of a complete
recheck.py --all --run. Mappings, predicates and limitations are left alone: they are reviewed by hand.
"""
import argparse
import json
from pathlib import Path
import re

from checkpoint import versions
from ledger import BASE, read, emit
from recheck import outcome


def encode(report):
    return (json.dumps(report,indent=2,ensure_ascii=False)+'\n').encode()


def side(row,apps):
    """An endpoint of an *-evidence.json file."""
    app=apps[row['pack']]
    return dict(row,version=app['version'],archive_sha256=app['archive_sha256'],backend_sha256=app['backend_sha256'])


def evidence(report,apps,logs):
    for row in report['routes'].values():
        for key in ('source','destination'):
            row[key]=side(row[key],apps)
    # A repeated part of a suite is covered by the complete run.
    report['runs']={name:run for name,run in report['runs'].items() if '--filter' not in run['command']}
    for name,run in report['runs'].items():
        log=logs/(name+'.log')
        result=outcome(log) if log.is_file() else None
        if not result:
            raise ValueError(f'No passing log for {name} in {logs}')
        run.update(passed=result[0],assertions=result[1])
        run['command']=f'python scripts/connections/recheck.py --all --run (tests/Integration/{name}.php)'
        run.pop('skipped',None)
    return report


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--logs',type=Path,required=True,help='The --logs folder of recheck.py')
    args=parser.parse_args()
    apps=read(BASE/'schemas/index.json')['apps']
    routes={r['id']:{k+'_evidence':apps[r[k]] for k in ('source','destination')}
            for r in read(BASE/'design/connections.json')['connections']}
    for path in sorted(BASE.glob('*.json')):
        report=read(path)
        if path.stem.endswith('-evidence') and 'runs' in report:
            emit(path,encode(evidence(report,apps,args.logs)),False)
        elif report and all(re.fullmatch(r'C\d{3}',key) for key in report):
            changed=False
            for key,row in report.items():
                # An older report had one number for both sides.
                changed|=row.pop('version',None) is not None
                if row.get('installed_pair') and row['installed_pair']!=versions(routes[key]):
                    row['installed_pair']=versions(routes[key])
                    changed=True
            if changed:
                emit(path,encode(report),False)
                print(path.name)


if __name__=='__main__':
    main()
