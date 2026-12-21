"""Build a private, reproducible Food Orders candidate without editing an installed or published pack."""
import argparse
import hashlib
import io
import json
from pathlib import Path
import zipfile

HERE = Path(__file__).resolve().parent
EVIDENCE = HERE.parents[1] / 'formlogic/backend/resources/workspace/suite-extensions.v1.json'
VERSION = '1.2.2'


def encode(value):
    return (json.dumps(value, ensure_ascii=False, indent=2) + '\n').encode()


def digest(content):
    return hashlib.sha256(content).hexdigest()


def replace(value, old, new):
    if value.count(old) != 1:
        raise ValueError(f'Unexpected source at {old}')
    return value.replace(old, new)


def files(path):
    with zipfile.ZipFile(path) as archive:
        return {name: archive.read(name) for name in archive.namelist() if not name.endswith('/')}


def fingerprint(contents):
    data = {key: value.decode('utf-8') for key, value in contents.items() if key.startswith('backend/')}
    return digest(json.dumps(data, sort_keys=True, separators=(',', ':')).replace('/', '\\/').encode())


def build(projects, out):
    base = projects / 'FoodOrders/pack'
    if projects.resolve() in [out.resolve(), *out.resolve().parents]:
        raise ValueError('Select a separate test workspace')
    metadata = json.loads((base / 'pack.json').read_bytes())
    install = json.loads((base / 'install.json').read_bytes())
    source = base / 'food-orders.softn'
    proof = json.loads(EVIDENCE.read_bytes())['X002']['evidence']['source']
    if not (digest(source.read_bytes()) == metadata['softnArchiveSha256'] == proof['archive']
            and metadata['version'] == install['packMeta']['version'] == proof['version']):
        raise ValueError('Review the Food Orders candidate against the public archive again')
    contents = files(source)
    manifest = json.loads(contents['manifest.json'])
    manifest['version'] = metadata['version'] = install['packMeta']['version'] = VERSION
    migration = 'backend/migrations/002_pickup.sql'
    manifest['databases'][0].update(schemaVersion=2, migrations=[{
        'version': 2, 'file': migration, 'description': 'Opt-in kitchen branch and real ready transitions'
    }])
    contents['manifest.json'] = encode(manifest)
    for name, key in [('setup.php', 'backend/pickup.php'), ('002_pickup.sql', migration)]:
        contents[key] = (HERE / 'pickup' / name).read_text(encoding='utf-8').encode()
    index = contents['backend/index.php'].decode()
    index = replace(index, "require_once __DIR__ . '/orders.php';",
                    "require_once __DIR__ . '/orders.php';\nrequire_once __DIR__ . '/pickup.php';")
    index = replace(index, "'/migrations', 1,", "'/migrations', 2,")
    index = replace(index, "'schema_version'=>1", "'schema_version'=>2")
    index = replace(index, "    $app->get('/api/menu'", "    registerPickup($app, $db);\n    $app->get('/api/menu'")
    boundary = "if ($changed['changes'] !== 1) HttpException::conflict('Another team member changed this order. Refresh the queue.');"
    index = replace(index, boundary, boundary + """
            if (!(int)$row['is_demo'] && $body['status'] === 'ready') {
                recordPickup($db, $id, $version + 1);
            }""")
    contents['backend/index.php'] = index.encode()

    packed = io.BytesIO()
    with zipfile.ZipFile(packed, 'w') as archive:
        for name, data in sorted(contents.items()):
            entry = zipfile.ZipInfo(name)
            entry.create_system = 3
            archive.writestr(entry, data, compress_type=zipfile.ZIP_DEFLATED, compresslevel=9)
    metadata['softnArchiveSha256'] = digest(packed.getvalue())
    target = out / 'staged/FoodOrders/pack'
    if target.exists() and any(target.iterdir()) and not (
            (target / source.name).is_file() and (target / source.name).read_bytes() == packed.getvalue()):
        raise ValueError('Choose an empty output directory')
    target.mkdir(parents=True, exist_ok=True)
    for name, data in [('pack.json', encode(metadata)), ('install.json', encode(install)), (source.name, packed.getvalue())]:
        (target / name).write_bytes(data)
        print(name, digest(data))
    print('backend', fingerprint(contents))
    print('destination backend', fingerprint(files(next((projects / 'FL-244/pack').glob('*.softn')))))


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--projects', required=True, type=Path)
    parser.add_argument('--out', required=True, type=Path)
    args = parser.parse_args()
    build(args.projects, args.out)
