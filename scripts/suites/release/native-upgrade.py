"""Install an older release of each app, update it to the pinned one, and test its snapshot and version history.

Every app gets a temporary installation of its own. --from names the packages of a release that customers may still
run. The 37 apps with a suite adapter are the default; --all takes the 252 reviewed packages.
"""
import argparse
from concurrent.futures import ThreadPoolExecutor, as_completed
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[2]
WORK = (ROOT / '.git/workspace').resolve()
API = ROOT / 'formlogic/backend'
PINS = 'resources/suites/pack-pins.json'


def check(ok, reason):
    if not ok:
        raise ValueError(reason)


def inventory(host, every):
    marker = json.loads((host / 'candidate-build.json').read_bytes())
    for path in (API / PINS, host / 'formlogic/backend' / PINS):
        data = path.read_bytes().replace(b'\r\n', b'\n')
        check(hashlib.sha256(data).hexdigest() == marker['pins'], 'Release digest changed')
    check((host / 'formlogic/backend/config/suite-candidate-guard.php').is_file()
          and not (host / 'formlogic/backend/.env').exists(), 'Use the guarded local host')
    check(len(marker['apps']) == 37, 'Release adapters changed')
    slugs = {name[:6].upper(): name for name in marker['apps']}
    if every:
        slugs = {p.parent.parent.name: json.loads(p.read_bytes())['slug'] for p in (host / 'catalogue').glob('*/pack/pack.json')}
        check(len(slugs) == 252, 'Expected the 252 reviewed packages')
    return marker, slugs


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('--host', type=Path, default=WORK / 'rc37')
    parser.add_argument('--from', dest='older', type=Path, required=True, help='Packages of the older release')
    parser.add_argument('--all', action='store_true', help='All 252 reviewed packages')
    parser.add_argument('--out', type=Path, required=True)
    parser.add_argument('--jobs', type=int, choices=(1, 2, 3), default=1)
    parser.add_argument('--only', nargs='+', help='Optional subset, e.g. FL-125 FL-117')
    args = parser.parse_args()
    out = args.out.resolve()
    check(out.parent == WORK and out.name.startswith('native-upgrade-') and not out.exists(),
          'Use a new .git/workspace/native-upgrade-* directory')
    host, older = args.host.resolve(strict=True), args.older.resolve(strict=True)
    marker, slugs = inventory(host, args.all)
    selected = args.only or ['FL-125', 'FL-117', *sorted(set(slugs) - {'FL-125', 'FL-117'})]
    check(len(set(selected)) == len(selected) and set(selected) <= slugs.keys(), 'Unknown or duplicate guest')
    out.mkdir()
    report = dict(older=older.name, pins=marker['pins'], scope='Synthetic native apps only', selected=selected, results={})
    def rehearse(code):
        with tempfile.TemporaryDirectory(prefix='fl-native-upgrade-') as folder:
            env = dict(os.environ, APP_ENV='testing', LOCAL_SOFTN_PACKS_DIR='', PUBLISHED_SOFTN_PACKS_DIR='',
                       PUBLISHED_SOFTN_PACKS_REVISION='', XDEBUG_MODE='off', FORMLOGIC_REHEARSAL='1')
            call = subprocess.run(['php', '-d', 'variables_order=EGPCS', '-d', 'zend.exception_ignore_args=1',
                                   HERE / 'native-upgrade.php', Path(folder).resolve(), code, marker['pins'],
                                   older, host],
                                  env=env, cwd=API, capture_output=True, text=True, timeout=240)
            try:
                row = json.loads(call.stdout)
                check(row['code'] == code and row['slug'] == slugs[code], 'Incorrect app returned')
            except (ValueError, KeyError) as exc:
                raise RuntimeError(f'{code} native runner failed. Inspect PHP runtime configuration.') from exc
            return row

    with ThreadPoolExecutor(max_workers=args.jobs) as pool:
        for done in as_completed([pool.submit(rehearse, code) for code in selected]):
            row = done.result()
            code = row['code']
            report['results'][code] = row
            (out / 'results.json').write_text(json.dumps(report, indent=2) + '\n', 'utf8')
            print(code, row.get('original'), row.get('candidate'), row.get('stage'), row.get('history', ''), row.get('failure', ''), flush=True)
    passed = sum(row['stage'] == 'complete' for row in report['results'].values())
    print(passed, 'of', len(selected), 'passed. Results in', out)
    check(passed == len(selected), 'Inspect the incomplete rows before release')


if __name__ == '__main__':
    main()
