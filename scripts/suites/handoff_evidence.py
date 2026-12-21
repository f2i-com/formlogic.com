"""Record or validate a completed loopback UI pass for every private handoff."""
from pathlib import Path
import argparse
import re
import struct

from handoffs.matrix import DESIGNS, REPORT, ROOT, check, encoded, normal, read, sha, verify_report


def fingerprint():
    names = [
        'formlogic/ui/src/App.tsx', 'formlogic/ui/src/lib/api.ts', 'formlogic/ui/src/lib/suiteHandoffs.ts',
        'formlogic/ui/src/pages/apps/SuiteHandoff.tsx', 'formlogic/ui/scripts/handoff-browser.cjs',
        'formlogic/backend/public/index.php', 'scripts/suites/handoff-browser.py',
        'scripts/suites/handoff_evidence.py', 'docs/suites/handoffs.json'
    ]
    return {name:sha(normal(ROOT/name)) for name in names}


def verify(proof):
    verify_report(read(REPORT))
    check(proof['inputs']==fingerprint() and proof['errors']==[], 'Repeat browser verification')
    check(set(proof['routes'])==set(DESIGNS), 'Missing browser result')
    for key, result in proof['routes'].items():
        check(result['result']==('Read only' if key=='C442' else 'Review recorded'),key)
        check(result['requests'] == [200]*(2 if key=='C442' else 3),key)
        for name in ['mobile','desktop']:
            check(re.fullmatch('[a-f0-9]{64}',result[name]),key)


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--record',type=Path,help='Completed --route all output directory')
    parser.add_argument('--log',type=Path,help='Captured stdout of handoff-browser.py')
    parser.add_argument('--check',action='store_true')
    args=parser.parse_args()
    path=REPORT.with_name('paired-browser.json')
    if args.check:
        check(not args.record and not args.log,'Check recorded evidence separately')
        verify(read(path))
        print('Verified all 20 handoff browser records')
        return
    check(args.record and args.log,'Provide a successful browser directory and log')
    out=args.record.resolve()
    check((ROOT/'.git/workspace').resolve() in out.parents,'Expected disposable run')
    log=args.log.read_text(encoding='utf8')
    check('OK (20 tests,' in log and 'Traceback' not in log,'Incomplete server setup')
    proof=dict(inputs=fingerprint(), scope='Isolated login. 390 px review or lookup and 1440 px reload.',
               errors=[],routes={})
    for key,state,statuses in re.findall(r'^Verified authenticated review (C\d{3}) (Read only|Review recorded) '
                                        r'390 and 1440 px \[ ([0-9, ]+) \]$',log,re.M):
        check(key not in proof['routes'],key)
        row=dict(result=state,requests=[int(status) for status in statuses.split(',')])
        for name,width in [('mobile',390),('desktop',1440)]:
            image=(out/f'{key}-{name}.png').read_bytes()
            check(image[:8]==b'\x89PNG\r\n\x1a\n' and struct.unpack('>I',image[16:20])[0]==width,key)
            row[name]=sha(image)
        proof['routes'][key]=row
    verify(proof)
    path.write_bytes(encoded(proof))
    print('Recorded 20 handoff browser results')


if __name__=='__main__':
    main()
