"""Write the version, schema and PHP source digest of every reviewed app into the adapters.

One table (ReviewedApps.php) and a few JSON manifests hold these facts. Nothing else in the adapters names an
app's version or digest, so a new release of the apps changes data only. This never decides that an app is
compatible: run the route trials afterwards, they are what the numbers stand for.

python -B scripts/suites/reviewed-apps.py [--catalogue DIR] [--check]
"""
import argparse
from hashlib import sha256
import json
from pathlib import Path
import re
import runpy
import sys
import zipfile

ROOT = Path(__file__).resolve().parents[2]
API = ROOT / 'formlogic/backend'
TABLE = API / 'src/Services/Workspace/ReviewedApps.php'
RESOURCES = API / 'resources/workspace'


def check(condition, message):
    if not condition:
        raise ValueError(message)


def backend(files):
    """The digest the host computes from an installed project: sorted backend files as PHP json_encode writes them."""
    data = {k: v.decode('utf8') for k, v in sorted(files.items()) if k.startswith('backend/')}
    return sha256(json.dumps(data, separators=(',', ':')).replace('/', '\\/').encode()).hexdigest()


def package(folder):
    info = json.loads((folder / 'pack.json').read_bytes())
    slug = info['slug']
    check(re.fullmatch('[a-z0-9-]+', slug) and info['softnArchive'] == slug + '.softn', f'Unexpected archive in {folder}')
    raw = (folder / info['softnArchive']).read_bytes()
    check(sha256(raw).hexdigest() == info['softnArchiveSha256'], f'Archive digest in {folder}')
    with zipfile.ZipFile(folder / info['softnArchive']) as z:
        names = [n for n in z.namelist() if not n.endswith('/')]
        check(len(names) == len(set(names)), f'Repeated file in {folder}')
        files = {n: z.read(n) for n in names}
    manifest = json.loads(files['manifest.json'])
    check(manifest['version'] == info['version'] and manifest['backend']['entry'] == 'backend/index.php', f'Manifest in {folder}')
    return dict(slug=slug, version=info['version'], schema=manifest['databases'][0]['schemaVersion'], hash=backend(files))


def packages(catalogue):
    found = {}
    for meta in sorted(catalogue.glob('*/pack/pack.json')):
        code = meta.parent.parent.name
        if re.fullmatch(r'FL-\d{3}', code) and int(code[3:]) <= 250:
            row = package(meta.parent)
            check(row['slug'].startswith(code.lower() + '-'), f'Wrong app in {code}')
            found[code] = row
    check(list(found) == [f'FL-{n:03}' for n in range(1, 251)], 'Expected the 250 reviewed apps')
    return found


def pickup(catalogue):
    """The private Food Orders trial (X002) is built from the present package, so its identity follows too."""
    stage = runpy.run_path(str(Path(__file__).with_name('stage-pickup.py')))
    info, _, files = stage['candidate'](catalogue)
    return dict(version=info['version'], schema=json.loads(files['manifest.json'])['databases'][0]['schemaVersion'], hash=backend(files))


def table(apps, trial):
    lines = ['<?php', 'declare(strict_types=1);', '', 'namespace FormLogic\\Services\\Workspace;', '',
             '/**', ' * The exact release of each app that the connection adapters were reviewed against.',
             ' * Written by scripts/suites/reviewed-apps.py from the packages. Do not edit by hand.',
             ' * HASH covers the PHP source of the app, so a changed backend is refused until it has been reviewed.', ' */',
             'final class ReviewedApps', '{']
    for name, key, quote in (('VERSION', 'version', "'"), ('SCHEMA', 'schema', ''), ('HASH', 'hash', "'")):
        lines.append(f'    public const {name}=[')
        lines += [f"        '{code}'=>{quote}{row[key]}{quote}," for code, row in apps.items()]
        lines += ['    ];', '']
    lines += ['    /** Food Orders with the private pickup step, built by scripts/suites/stage-pickup.py. Never published. */',
              f"    public const PICKUP=['version'=>'{trial['version']}','schema'=>{trial['schema']},'hash'=>'{trial['hash']}'];", '}', '']
    return '\n'.join(lines)


def documents(apps):
    def load(name):
        return json.loads((RESOURCES / name).read_bytes())
    by = {row['slug']: row for row in apps.values()}
    pickers = load('request-pickers.v1.json')
    for code, row in pickers['apps'].items():
        app = apps[code]
        check(row['slug'] == app['slug'], code)
        row.update(version=app['version'], schema=app['schema'], hash=app['hash'])
    operations, hire = load('operations.v1.json'), load('hire.v1.json')
    for rows in (operations, hire['apps']):
        for code, row in rows.items():
            app = apps[code]
            check(row['slug'] == app['slug'], code)
            row.update(version=app['version'], schema_version=app['schema'], backend_sha256=app['hash'])
    assessment = load('assessment.v1.json')
    app = by[assessment['slug']]
    assessment.update(version=app['version'], schema=app['schema'], backend=app['hash'])
    backends = {slug: by[slug]['hash'] for slug in load('reviewed-backends.json')}
    return {'request-pickers.v1.json': pickers, 'operations.v1.json': operations, 'hire.v1.json': hire,
            'assessment.v1.json': assessment, 'reviewed-backends.json': backends}


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('--catalogue', type=Path, default=ROOT / 'catalogue/apps')
    parser.add_argument('--check', action='store_true', help='Compare only, write nothing')
    args = parser.parse_args()
    apps = packages(args.catalogue)
    pins = json.loads((API / 'resources/suites/pack-pins.json').read_bytes())
    for code, row in apps.items():
        pin = pins[row['slug']]
        check((pin['version'], pin['schema']) == (row['version'], row['schema']),
              f'{code} is pinned at {pin["version"]} but the package is {row["version"]}. Move the pins first: pin-packs.php --write')
    stale = []
    def put(path, text):
        old = path.read_text('utf8') if path.is_file() else ''
        if old != text:
            stale.append(path.relative_to(ROOT).as_posix())
            if not args.check:
                path.write_text(text, 'utf8', newline='\n')
    put(TABLE, table(apps, pickup(args.catalogue)))
    for name, doc in documents(apps).items():
        path = RESOURCES / name
        if json.loads(path.read_bytes()) != doc:
            old = path.read_text('utf8')
            indent = len(re.search(r'\n( +)', old)[1])
            put(path, json.dumps(doc, indent=indent, ensure_ascii=False) + ('\n' if old.endswith('\n') else ''))
    if args.check and stale:
        print('The adapters do not match the packages:', *stale)
        return 1
    print('Checked' if args.check else 'Wrote', len(apps), 'apps', 'changed: ' + ', '.join(stale) if stale else 'no change')


if __name__ == '__main__':
    sys.exit(main())
