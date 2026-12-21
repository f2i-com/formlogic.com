"""Build an independent guarded C220 candidate from the approved combined host."""
import argparse
import io
import json
from pathlib import Path
import shutil
import subprocess
import sys
import zipfile

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE.parents[1]))
from release.build import REVIEWED_PINS, files
from authorities.stage import BACKEND, ROOT, backend, change, check, encoded, normal, read, sha

WORK = ROOT / '.git/workspace'
SLUG = 'fl-169-short-course-waitlists'
ARCHIVE = '123f6a04d21ac281602a67811ebbf4c553ceea372cc75560da57630cdff5282f'
VERSION = '1.0.3'
PINS = '3149ab46aec71c4ffb2f6104011c28aa394482702436cc7206d9e8d66b45285a'
UPGRADED = '2625e32c753ad1e14013b47cd4ea20e1667e3e91e312b1cfb6813827aa9765dc'


def copy_host(source, out):
    api = source / 'formlogic/backend'
    check(WORK in source.parents and WORK in out.parents and not out.exists() and source not in out.parents,
          'Use separate private directories in .git/workspace')
    check((api / 'config/suite-candidate-guard.php').is_file() and not (api / '.env').exists(),
          'Require the guarded checkout without dotenv')
    check(sha(normal(api / 'resources/suites/pack-pins.json')) == REVIEWED_PINS
          == read(source / 'candidate-build.json')['pins'], 'Expected the reviewed site-14 candidate')
    out.mkdir(parents=True)
    for name in ['catalogue', 'docs', 'scripts', 'formlogic']:
        shutil.copytree(source / name, out / name, ignore=shutil.ignore_patterns(
            '.env*', '*.log', '.phpunit.cache', 'storage', 'logs', 'node_modules', '__pycache__'))
    for name in ['logs', 'storage/forms', 'storage/native-apps', 'storage/uploads', 'storage/hosted-apps',
                 'storage/packs', 'storage/pack-screenshots']:
        (out / 'formlogic/backend' / name).mkdir(parents=True, exist_ok=True)


def package(out):
    pack = out / 'catalogue/FL-169/pack'
    info, install = read(pack / 'pack.json'), read(pack / 'install.json')
    data = files(pack)
    manifest = json.loads(data['manifest.json'])
    schema = out / 'docs/connections/schemas/FL-169.json'
    model = read(schema)
    check(info['softnArchiveSha256'] == model['staged_archive_sha256'] == ARCHIVE
          and model['backend_sha256'] == backend(data) and model['slug'] == info['slug'] == SLUG,
          'Unexpected short course archive')
    check(info['version'] == manifest['version'] == install['packMeta']['version'] == model['version'] == '1.0.2',
          'Review the package version')
    # The guest completes the course and sessions. Issuance sets review_status to
    # certified on the enrolled registration. Keep the course, attendance, active
    # participant, withdrawal, threshold and certificate requirements intact.
    rule = 'backend/src/handoff/rules/Learning.php'
    private = out / 'formlogic/backend/src/Services/Handoffs/private/rules/Learning.php'
    check(normal(private) == data[rule], 'Host and guest rules differ')
    change(private, [("r.status='completed' AND r.review_status='certified'",
                      "r.status IN ('enrolled','completed') AND r.review_status='certified'")])
    data[rule] = normal(private)
    info['version'] = install['packMeta']['version'] = manifest['version'] = VERSION
    data['manifest.json'] = encoded(manifest)
    payload = io.BytesIO()
    with zipfile.ZipFile(payload, 'w') as z:
        for name, content in sorted(data.items()):
            entry = zipfile.ZipInfo(name)
            entry.create_system = 3
            z.writestr(entry, content, compress_type=zipfile.ZIP_DEFLATED, compresslevel=9)
    info['softnArchiveSha256'] = sha(payload.getvalue())
    check(info['softnArchiveSha256'] == UPGRADED, 'Reconcile the rebuilt FL-169 archive before qualification')
    (pack / info['softnArchive']).write_bytes(payload.getvalue())
    (pack / 'pack.json').write_bytes(encoded(info))
    (pack / 'install.json').write_bytes(encoded(install))
    old = model['backend_sha256']
    new = backend(data)
    schema.write_bytes(encoded(dict(model, version=VERSION, backend_sha256=new, staged_archive_sha256=info['softnArchiveSha256'])))
    return old, new


def update(source, out):
    api = out / 'formlogic/backend'
    services = api / 'src/Services'
    suites = services / 'Suites'
    old, new = package(out)
    config = read(source / 'candidate-build.json')
    path = api / 'resources/suites/pack-pins.json'
    pins = read(path)
    inspect = HERE.parents[1] / 'authorities/inspect.php'
    changed = json.loads(subprocess.check_output(['php', inspect, BACKEND, out / 'catalogue',
        SLUG, 'fl-001-equipment-hire'], cwd=out))
    check(changed['fl-001-equipment-hire'] == pins['fl-001-equipment-hire']
          and changed[SLUG]['version'] == VERSION and changed[SLUG]['schema'] == 3, 'Unexpected archive identity')
    config['changes'][SLUG] = pins[SLUG] = changed[SLUG]
    path.write_bytes(encoded(pins))
    config['pins'] = sha(normal(path))
    check(config['pins'] == PINS, 'Unexpected catalogue digest')
    config['scope'] = 'C220 qualification only, pending full requalification'
    (out / 'candidate-build.json').write_bytes(encoded(config))
    change(suites / 'SuitePackage.php', [(REVIEWED_PINS, config['pins'])])
    change(suites / 'SuiteRoutes.php', [("['C401','1.0.2','1.0.2']", "['C401','1.0.2','1.0.3']")])
    change(services / 'Workspace/RequestCatalogue.php', [
        ("'FL-169'=>['1.0.2',3,'"+old+"']", "'FL-169'=>['1.0.3',3,'"+new+"']")])
    change(services / 'Handoffs/SuiteHandoff.php', [
        ("$id==='C168'?'1.0.3':self::VERSION", "in_array($id,['C168','C220'],true)?'1.0.3':self::VERSION")])
    blueprints = api / 'resources/suites/blueprints.v1.json'
    old_hash = sha(normal(blueprints))
    compiled = json.loads(subprocess.check_output(['php', '-d', 'display_errors=stderr', HERE.parent / 'blueprints.php', out]))
    check(compiled['manifest']['pins'] == config['pins'] and len(compiled['manifest']['routes']) == 450,
          'Incomplete capability recompile')
    blueprints.write_bytes(encoded(compiled['manifest']))
    change(suites / 'SuiteBlueprint.php', [(old_hash, sha(normal(blueprints)))])
    (out / 'capabilities.json').write_bytes(encoded(compiled))
    # Guarded hosts often omit frontend sources. Emit the matching hint for an isolated UI build.
    hint = Path('formlogic/ui/src/components/apps/workspaceRelease.generated.ts')
    (out / hint).parent.mkdir(parents=True, exist_ok=True)
    shutil.copy2(ROOT / hint, out / hint)
    change(out / hint, [(f'["{SLUG}","1.0.2",3,"id",false]', f'["{SLUG}","{VERSION}",3,"id",false]')])
    print(json.dumps(dict(pins=config['pins'], blueprints=sha(normal(blueprints)), backend=new,
                          archive=read(out / 'catalogue/FL-169/pack/pack.json')['softnArchiveSha256'])))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--host', type=Path, required=True)
    parser.add_argument('--out', type=Path, required=True)
    args = parser.parse_args()
    source, out = args.host.resolve(strict=True), args.out.resolve()
    copy_host(source, out)
    update(source, out)


if __name__ == '__main__':
    main()
