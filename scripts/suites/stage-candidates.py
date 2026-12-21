"""Construct an isolated, non-deployable FormLogic candidate checkout. Never edit the public release."""
import argparse
from hashlib import sha256
import json
import os
from pathlib import Path
import re
import shutil
import sys
import subprocess

ROOT = Path(__file__).resolve().parents[2]
API = ROOT / 'formlogic/backend'
PINS = Path('resources/suites/pack-pins.json')
PACKAGE = Path('src/Services/Suites/SuitePackage.php')
COMBINED = 'bc5be4ed5a486b9fb23ae0756ece6250bbd1a3b138446ccf9ea3da5f7316a180'
STAGES = {
    'pilot': ('FL-111', 'FL-112', 'FL-115', 'FL-116', 'FL-117'),
    'rebuild': ('FL-113',),
    'hire': ('FL-001',),
    'pickup': ('FoodOrders',),
}


def read(path):
    return json.loads(path.read_bytes())


def check_pins(root, projects):
    subprocess.run(['php', '-d', 'xdebug.mode=off', 'scripts/suites/pin-packs.php', '--projects=' + str(projects)],
                   cwd=root, env={**os.environ, 'APP_ENV': 'testing'}, check=True, timeout=180)


def catalogue(args, destination):
    approved = read(API / PINS)
    changes = {}
    for fixture in ('candidates', 'pickup'):
        pins = read(API / 'tests/fixtures/suites' / (fixture + '.json'))
        if changes.keys() & pins.keys():
            raise ValueError('Review duplicate overlays')
        changes.update(pins)
    candidate = approved | changes
    data = (json.dumps(dict(sorted(candidate.items())), indent=4) + '\n').encode()
    if len(candidate) != 281 or sha256(data).hexdigest() != COMBINED:
        raise ValueError('Review candidate revisions and release pins before building')
    overlay = {key: getattr(args, stage).resolve(strict=True) for stage, keys in STAGES.items() for key in keys}
    projects = {file.parent.parent.name for file in args.projects.glob('*/pack/pack.json')}
    if projects != {f'FL-{n:03}' for n in range(1, 251)} | {'DogWalking', 'FoodOrders'}:
        raise ValueError('Expected the full 252-project release')
    selected = {}
    for key in sorted(projects):
        source = overlay.get(key, args.projects) / key / 'pack'
        public = args.projects / key / 'pack'
        slug = read(public / 'pack.json')['slug']
        if not re.fullmatch('[a-z0-9-]+', slug) or read(source / 'pack.json')['slug'] != slug:
            raise ValueError('Mismatched project identity ' + key)
        if key in overlay:
            selected[slug] = {'public': approved[slug]['version'], 'candidate': changes[slug]['version']}
        folder = destination / key / 'pack'
        folder.mkdir(parents=True)
        for file in ('pack.json', 'install.json', slug + '.softn', 'preview-desktop.jpg', 'preview-mobile.jpg'):
            path = source / file
            if file.endswith('.jpg') and not path.is_file():
                path = public / file
                if not path.is_file():
                    continue
            if (path.is_symlink() or not path.is_file() or path.parent.is_symlink()
                    or path.parent.parent.is_symlink() or path.resolve().parent != path.parent.resolve()):
                raise ValueError('Unexpected staged file ' + key)
            shutil.copyfile(path, folder / file)
    if selected.keys() != changes.keys():
        raise ValueError('Review overlay coverage')
    return data, selected


def replace_once(path, original, replacement):
    body = path.read_text('utf8')
    if body.count(original) != 1:
        raise ValueError('Review bootstrap ' + path.name)
    path.write_bytes(body.replace(original, replacement).encode())


def checkout(output, data):
    dest = output / 'formlogic/backend'
    for folder in ('bin', 'config', 'database', 'public', 'resources', 'src', 'tests', 'vendor'):
        shutil.copytree(API / folder, dest / folder, ignore=shutil.ignore_patterns('.env*', '*.log', '.phpunit.cache'))
    for file in ('composer.json', 'composer.lock', 'phpunit.xml', 'VERSION'):
        if (API / file).is_file():
            shutil.copyfile(API / file, dest / file)
    for file in ['scripts/suites/pin-packs.php', 'scripts/test-workspace.py', 'scripts/demo-workflows/host.py',
                 'formlogic/ci/router.php', 'docs/connections/design/connections.json']:
        (output / file).parent.mkdir(exist_ok=True, parents=True)
        shutil.copyfile(ROOT / file, output / file)
    shutil.copytree(ROOT / 'docs/connections/schemas', output / 'docs/connections/schemas')
    for path in ['logs', 'storage/forms', 'storage/hosted-apps', 'storage/packs', 'storage/native-apps',
                 'storage/uploads', 'storage/pack-screenshots']:
        (dest / path).mkdir(parents=True, exist_ok=True)
    # Require the same pin validation in a fresh disposable checkout. Only the approved release changes.
    public_digest = sha256((dest / PINS).read_bytes().replace(b'\r\n', b'\n')).hexdigest()
    (dest / PINS).write_bytes(data)
    replace_once(dest / PACKAGE, public_digest, COMBINED)
    shutil.copyfile(Path(__file__).with_name('candidate-guard.php'), dest / 'config/suite-candidate-guard.php')
    namespace = r'namespace FormLogic\Services\Suites;'
    replace_once(dest / PACKAGE, namespace, namespace + "\nrequire_once dirname(__DIR__,3).'/config/suite-candidate-guard.php';")
    for file in ('public/index.php', 'bin/suite-worker.php', 'bin/suite-report.php'):
        anchor = 'declare(strict_types=1);'
        replace_once(dest / file, anchor, anchor + "\nrequire_once dirname(__DIR__).'/config/suite-candidate-guard.php';")
        result = subprocess.run(['php', file], cwd=dest, env={**os.environ, 'APP_ENV':'production'},
                                capture_output=True, timeout=20)
        if result.returncode != 1 or b'Local suite trial requires' not in result.stdout:
            raise RuntimeError('Production environment was not rejected by ' + file)
    return public_digest


def verify(output, public):
    catalogue = str(output / 'catalogue')
    env = {**os.environ, 'FORMLOGIC_PUBLIC_PROJECTS': str(public), 'FORMLOGIC_SUITE_COMBINED': '1',
           'FORMLOGIC_SPECIALIST_PROJECTS': '1', 'FORMLOGIC_PICKUP_PROJECTS': catalogue,
           'FORMLOGIC_SUITE_REBUILD': catalogue, 'FORMLOGIC_SUITE_HIRE': catalogue,
           'FORMLOGIC_SUITE_PILOT': catalogue, 'SUITES_REVIEW_INBOX':'0', 'SUITES_EXTRA_LOOKUPS':'0'}
    tests = ['SuiteCombinedTest', 'SuiteRoutesTest', 'SuiteQuarryTest', 'SuitePickupReviewTest']
    subprocess.run([sys.executable, '-B', 'scripts/test-workspace.py', '--projects', catalogue,
                    *['tests/Integration/' + test + '.php' for test in tests], '--', '--fail-on-skipped',
                    '--fail-on-warning', '--display-warnings'], check=True, cwd=output, env=env)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ('projects', *STAGES, 'out'):
        parser.add_argument('--' + name, required=True, type=Path)
    parser.add_argument('--verify', action='store_true', help='Run installed workflows on a fresh local MySQL instance')
    args = parser.parse_args()
    args.projects = args.projects.resolve(strict=True)
    output = args.out.resolve()
    if not output.is_relative_to((ROOT / '.git/workspace').resolve()) or output.exists():
        parser.error('Choose a fresh output directory under .git/workspace')
    check_pins(ROOT, args.projects)
    output.mkdir(parents=True)
    data, changes = catalogue(args, output / 'catalogue')
    public = checkout(output, data)
    check_pins(output, output / 'catalogue')
    marker = dict(scope='Private loopback trial with disposable databases only', public=public, pins=COMBINED, changes=changes)
    (output / 'candidate-build.json').write_bytes((json.dumps(marker, indent=2) + '\n').encode())
    print('Private candidate ready', output, 'changes', len(changes), flush=True)
    if args.verify:
        verify(output, args.projects)


if __name__ == '__main__':
    main()
