"""Point the reviewed suite release at the packages that are in this checkout now.

Run it after new packages were copied to catalogue/apps and formlogic/backend/resources/softn-packs. It writes data
only: the pins and their digest, the endpoint facts of the X proposals (extensions.py), the version, schema and
source digest of each app in the adapters (reviewed-apps.py) and the pin of the private pickup trial. Everything it writes still has to be earned by the trials: see docs/suites/MOVING-PINS.md.

python -B scripts/suites/move-pins.py [--check]
"""
import argparse
from hashlib import sha256
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[2]
API = ROOT / 'formlogic/backend'
PINS = API / 'resources/suites/pack-pins.json'
PACKAGE = API / 'src/Services/Suites/SuitePackage.php'


def digest():
    return sha256(PINS.read_bytes().replace(b'\r\n', b'\n')).hexdigest()


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('--check', action='store_true', help='Compare only, write nothing')
    args = parser.parse_args()
    before = json.loads(PINS.read_bytes())
    pin = ['php', '-d', 'xdebug.mode=off', 'scripts/suites/pin-packs.php', '--projects=' + str(ROOT / 'catalogue/apps')]
    subprocess.run(pin + ([] if args.check else ['--write']), cwd=ROOT, env={**os.environ, 'APP_ENV': 'testing'}, check=True)
    if not args.check:
        text = PACKAGE.read_bytes().decode('utf8').replace('\r\n', '\n')
        text, count = re.subn(r"(public const DIGEST = ')[a-f0-9]{64}(';)", r'\g<1>' + digest() + r'\g<2>', text)
        if count != 1:
            raise ValueError('Review the digest constant in ' + PACKAGE.name)
        PACKAGE.write_bytes(text.encode())
    option = ['--check'] if args.check else []
    apps = ['--projects', str(ROOT / 'catalogue/apps')]
    subprocess.run([sys.executable, '-B', 'scripts/suites/extensions.py', *apps, *option], cwd=ROOT, check=True)
    subprocess.run([sys.executable, '-B', 'scripts/suites/reviewed-apps.py', *option], cwd=ROOT, check=True)
    with tempfile.TemporaryDirectory(prefix='suite-pickup-') as folder:
        subprocess.run([sys.executable, '-B', 'scripts/suites/stage-pickup.py', *apps, '--out', folder], cwd=ROOT, check=True)
        subprocess.run(['php', '-d', 'xdebug.mode=off', 'scripts/suites/pin-packs.php', '--test-output=' + folder + '/pins']
                       + ([] if args.check else ['--write']), cwd=ROOT, check=True,
                       env={**os.environ, 'APP_ENV': 'testing', 'FORMLOGIC_PICKUP_PROJECTS': folder + '/staged'})
    after = json.loads(PINS.read_bytes())
    moved = [slug for slug in after if before.get(slug) != after[slug]]
    schemas = [slug for slug in moved if slug in before and before[slug]['schema'] != after[slug]['schema']]
    print('Pins', digest(), '·', len(after), 'apps,', len(moved), 'moved,', len(schemas), 'with another schema:', *schemas)


if __name__ == '__main__':
    main()
