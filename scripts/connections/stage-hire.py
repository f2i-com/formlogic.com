"""Build the private C004 candidate and pair it with verified FL-002/FL-033 packages."""
import argparse
import json
import os
from pathlib import Path
import runpy
import shutil
import subprocess
import zipfile

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[1]
BACKEND = ROOT / 'formlogic/backend'
PROBE = runpy.run_path(str(HERE / 'probe-schemas.py'))
LOAD = PROBE['load']
HASH = PROBE['digest']
VERSION = '1.1.1'


def save(path, data):
    path.write_bytes((json.dumps(data, ensure_ascii=False, indent=2) + '\n').encode())


def check(condition, why):
    if not condition:
        raise ValueError(why)


def build(projects, staged, out):
    check(not out.is_relative_to(projects) and not out.is_relative_to(staged),
          'Choose a new private output directory')
    out.mkdir(parents=True, exist_ok=False)
    schemas = LOAD(ROOT / 'docs/connections/schemas/index.json')['apps']
    design = LOAD(ROOT / 'docs/connections/design/connections.json')
    tools = projects / '_shared'
    pilot = out / 'projects/FL-001'
    app = projects / 'FL-001'
    pack = app / 'pack'
    meta = LOAD(pack / 'pack.json')
    original = schemas['FL-001']
    check(original['status'] == 'verified' and original['version'] == meta['version'] == '1.1.0'
          and original['slug'] == meta['slug'], 'Review the FL-001 release first')
    archive = pack / (original['slug'] + '.softn')
    check(HASH(archive.read_bytes()) == original['archive_sha256'], 'Changed source archive')
    with zipfile.ZipFile(archive) as source:
        for name in source.namelist():
            if not name.endswith('/'):
                data = source.read(name)
                check((app / 'source' / name).read_bytes() == data, 'Source drift')
                dest = pilot / 'source' / name
                dest.parent.mkdir(exist_ok=True, parents=True)
                dest.write_bytes(data)
    source_dir = pilot / 'source'
    manifest = LOAD(source_dir / 'manifest.json')
    manifest['version'] = VERSION
    save(source_dir / 'manifest.json', manifest)
    src = source_dir / 'backend/src'
    factory = src / 'AppFactory.php'
    content = factory.read_bytes()
    where = b'        (new PhoneHires('
    check(content.count(where) == 1, 'Re-review the FL-001 AppFactory')
    factory.write_bytes(content.replace(where, b'        (new KitReservations($pdo, $repo))->register($app);\n' + where))
    shutil.copy2(HERE / 'hire/KitReservations.php', src / 'KitReservations.php')
    for fixture in ('acceptance.test.php', 'phone.test.php'):
        (pilot / 'tests').mkdir(exist_ok=True)
        shutil.copy2(app / 'tests' / fixture, pilot / 'tests' / fixture)
        subprocess.run(['php', pilot / 'tests' / fixture], check=True, timeout=180, cwd=pilot,
                       stdout=subprocess.DEVNULL)
        print(fixture, 'passed', flush=True)
    env = {**os.environ, 'FORMLOGIC_BACKEND_DIR':str(BACKEND), 'FORMLOGIC_UI_DIR':str(ROOT / 'formlogic/ui')}
    subprocess.run(['php', tools / 'tools/build-pack.php', '--app-dir', pilot, '--id', 'FL-001',
                    '--slug', meta['slug'], '--json'], check=True, cwd=pilot, env=env, stdout=subprocess.DEVNULL)
    subprocess.run(['node', tools / 'verification/release-057/compile-softn.cjs', out / 'projects',
                    out / 'compiled'], check=True, env=env)
    target = out / 'staged/FL-001/pack'
    target.mkdir(parents=True)
    for preview in pack.glob('preview-*'):
        shutil.copy2(preview, target / preview.name)
    install = LOAD(pack / 'install.json')
    install['packMeta']['version'] = meta['version'] = VERSION
    save(target / 'install.json', install)
    result = target / archive.name
    shutil.copy2(out / 'compiled' / archive.name, result)
    meta['softnArchiveSha256'] = HASH(result.read_bytes())
    save(target / 'pack.json', meta)
    with zipfile.ZipFile(result) as z:
        files = {k:z.read(k) for k in z.namelist() if k.startswith('backend/') and not k.endswith('/')}
        check(z.testzip() is None and 'backend/src/KitReservations.php' in files and
              all((source_dir / name).read_bytes() == data for name, data in files.items()),
              'Compiler backend drift')
    inventory = {k:{field:schemas[k][field] for field in ['slug','version','schema_version','backend_sha256']}
                 for k in ['FL-001','FL-002','FL-033']}
    inventory['FL-001'].update(version=VERSION, backend_sha256=PROBE['fingerprint'](files))
    for code in ['FL-002','FL-033']:
        other = staged / code / 'pack'
        description = schemas[code]
        check(HASH((other / (description['slug'] + '.softn')).read_bytes()) == description['staged_archive_sha256'],
              'Staged input drift')
        other_target = out / 'staged' / code / 'pack'
        other_target.mkdir(parents=True)
        for f in other.iterdir():
            if f.name in ('install.json', 'pack.json', description['slug'] + '.softn') or f.name.startswith('preview-'):
                shutil.copy2(f, other_target / f.name)
    selected = {entry['id']:entry for entry in design['connections'] if entry['id'] in ['C004','C005']}
    check({r['source'] for r in selected.values()} == {'FL-002'} and
          {r['destination'] for r in selected.values()} == {'FL-001','FL-033'}, 'Design identity drift')
    recipe = dict(apps=inventory)
    save(out / 'candidate.json', recipe)
    print('FL-001 archive SHA-256', meta['softnArchiveSha256'])
    check(recipe == LOAD(BACKEND / 'resources/workspace/hire.v1.json'), 'Unreviewed candidate, compare candidate.json')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ('projects', 'staged', 'out'):
        parser.add_argument('--' + name, type=Path, required=True)
    args = parser.parse_args()
    build(args.projects.resolve(strict=True), args.staged.resolve(strict=True), args.out.resolve())
