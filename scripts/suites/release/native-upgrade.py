"""Test the unchanged public and guarded catalogues on fresh, temporary native installations."""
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
BASE = WORK / 'live7/catalogue'
RC = WORK / 'rc37'
PINS = 'resources/suites/pack-pins.json'


def check(ok, reason):
    if not ok:
        raise ValueError(reason)


def inventory():
    marker = json.loads((RC / 'candidate-build.json').read_bytes())
    for key, path in [('public', API / PINS), ('pins', RC / 'formlogic/backend' / PINS)]:
        data = path.read_bytes().replace(b'\r\n', b'\n')
        check(hashlib.sha256(data).hexdigest() == marker[key], 'Release digest changed')
    check((RC / 'formlogic/backend/config/suite-candidate-guard.php').is_file()
          and not (RC / 'formlogic/backend/.env').exists(), 'Use the guarded local host')
    public = json.loads((API / PINS).read_bytes())
    pins = json.loads((RC / 'formlogic/backend' / PINS).read_bytes())
    changes = marker['changes']
    check(len(changes) == 37 and pins == {**public, **changes}
          and {k for k in public if public[k] != pins[k]} == changes.keys(), 'Release delta changed')
    slugs = {name[:6].upper(): name for name in changes}
    check(len(slugs) == 37 and all(re.fullmatch(r'FL-[0-9]{3}', k) for k in slugs), 'Invalid guest identity')
    return marker, slugs


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--out', type=Path, required=True)
    parser.add_argument('--jobs', type=int, choices=(1, 2, 3), default=1)
    parser.add_argument('--only', nargs='+', help='Optional subset, e.g. FL-125 FL-117')
    args = parser.parse_args()
    out = args.out.resolve()
    check(out.parent == WORK and out.name.startswith('native-upgrade-') and not out.exists(),
          'Use a new .git/workspace/native-upgrade-* directory')
    marker, slugs = inventory()
    selected = args.only or ['FL-125', 'FL-117', *sorted(set(slugs) - {'FL-125', 'FL-117'})]
    check(len(set(selected)) == len(selected) and set(selected) <= slugs.keys(), 'Unknown or duplicate guest')
    out.mkdir()
    report = dict(public=marker['public'], pins=marker['pins'], scope='Synthetic native apps only', selected=selected, results={})
    def rehearse(code):
        with tempfile.TemporaryDirectory(prefix='fl-native-upgrade-') as folder:
            env = dict(os.environ, APP_ENV='testing', LOCAL_SOFTN_PACKS_DIR='', PUBLISHED_SOFTN_PACKS_DIR='',
                       PUBLISHED_SOFTN_PACKS_REVISION='', XDEBUG_MODE='off', FORMLOGIC_REHEARSAL='1')
            call = subprocess.run(['php', '-d', 'variables_order=EGPCS', '-d', 'zend.exception_ignore_args=1',
                                   HERE / 'native-upgrade.php', Path(folder).resolve(), code, marker['pins']],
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
            print(code, row.get('stage'), row.get('history', ''), row.get('failure', ''), flush=True)
    passed = sum(row['stage'] == 'complete' for row in report['results'].values())
    print(passed, 'of', len(selected), 'passed. Results in', out)
    check(passed == len(selected), 'Inspect the incomplete rows before release')


if __name__ == '__main__':
    main()
