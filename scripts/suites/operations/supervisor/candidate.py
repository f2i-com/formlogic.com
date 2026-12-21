"""Build a single-package FL-111 trial from a guarded remapped combined test host."""
import argparse
import io
import json
from pathlib import Path
import shutil
import sys
import zipfile

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE.parents[1]))
from release.build import REVIEWED_PINS, files
from authorities.stage import backend, change, check, encoded, normal, read, sha

ORIGINAL = '9ecae95ba4224d6ff3c61dec315093f5d1b3e9424fe3b577273371032034e04c'
ENGINE = '736dc83d641226fbeb329ba29e634a02e777d108fd491fd16a744f8fda4cc787'


def package(out):
    pack = out / 'catalogue/FL-111/pack'
    info, install = read(pack / 'pack.json'), read(pack / 'install.json')
    data = files(pack)
    manifest = json.loads(data['manifest.json'])
    schema = out / 'docs/connections/schemas/FL-111.json'
    model = read(schema)
    check(info['softnArchiveSha256'] == model['staged_archive_sha256'] == ORIGINAL
          and model['backend_sha256'] == backend(data) and model['slug'] == info['slug'], 'Review FL-111 archive')
    check(info['version'] == manifest['version'] == install['packMeta']['version'] == model['version'] == '1.0.1',
          'Review the installed version')
    data['backend/src/CriticalReview.php'] = normal(HERE / 'CriticalReview.php')
    data['backend/migrations/003_supervision.sql'] = normal(HERE / '003_supervision.sql')

    def inject(name, before, after):
        key = 'backend/src/' + name + '.php'
        content = data[key].decode()
        check(content.count(before) == 1, 'Review changed input ' + before)
        data[key] = content.replace(before, after).encode()

    inject('AppFactory', 'AppKernel::create($migrationsDir, 2,', 'AppKernel::create($migrationsDir, 3,')
    inject('AppFactory', 'self::ensureTriggers($db);', """self::ensureTriggers($db);
        require_once __DIR__ . '/CriticalReview.php';
        CriticalReview::protect($db);""")
    inject('AppFactory', '$seeder = new DemoSeeder', """$app->post('/api/supervision/{id}', [new CriticalReview($repo), 'handle']);
        $seeder = new DemoSeeder""")
    for method, var, label in [('updateAction', '$cur', '$priority'), ('reassignAction', '$cur', '$newPriority'),
                               ('acknowledgeShift', '$actRow', '$newPriority')]:
        repo = data['backend/src/HandoverRepository.php'].decode()
        start = repo.index('function ' + method + '(')
        end = repo.index(" : (string) " + var + "['priority'];", start) + len(" : (string) " + var + "['priority'];")
        data['backend/src/HandoverRepository.php'] = (repo[:end] + '\n            CriticalReview::guard('
            + var + ', ' + label + ');' + repo[end:]).encode()
    start = "$curStatus = (string) $cur['status'];"
    inject('HandoverRepository', start, start + "\n            CriticalReview::guard($cur, $cur['priority'], $target);")
    info['version'] = install['packMeta']['version'] = manifest['version'] = '1.0.2'
    database = manifest['databases'][0]
    check(database['schemaVersion'] == 2, 'Unexpected schema')
    database['schemaVersion'] = 3
    database['migrations'].append(dict(version=3, file='backend/migrations/003_supervision.sql',
                                       description='Versioned independent critical supervisor reviews'))
    data['manifest.json'] = encoded(manifest)
    payload = io.BytesIO()
    with zipfile.ZipFile(payload, 'w') as z:
        for name, content in sorted(data.items()):
            entry = zipfile.ZipInfo(name)
            entry.create_system = 3
            z.writestr(entry, content, compress_type=zipfile.ZIP_DEFLATED, compresslevel=9)
    info['softnArchiveSha256'] = sha(payload.getvalue())
    check(info['softnArchiveSha256'] == 'a4e250f9bd54b73384089dc1ee5f7635344ae1405a05e9654479abeac481d322',
          'Reconcile the FL-111 trial digest before qualification')
    (pack / info['softnArchive']).write_bytes(payload.getvalue())
    (pack / 'pack.json').write_bytes(encoded(info))
    (pack / 'install.json').write_bytes(encoded(install))
    schema.write_bytes(encoded(dict(model, version='1.0.2', status='supervisor-trial', schema_version=3,
                                    backend_sha256=backend(data), staged_archive_sha256=info['softnArchiveSha256'])))
    return dict(archive=info['softnArchiveSha256'], backend=backend(data), version='1.0.2', schema=3)


def main():
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument('--host', required=True, type=Path)
    cli.add_argument('--out', required=True, type=Path)
    opts = cli.parse_args()
    host, out = opts.host.resolve(strict=True), opts.out.resolve()
    root = Path('.git/workspace').resolve(strict=True)
    check(root in host.parents and root in out.parents and host not in out.parents and not out.exists(),
          'Use separate new trial directories within .git/workspace')
    api = host / 'formlogic/backend'
    check((api / 'config/suite-candidate-guard.php').is_file() and not (api / '.env').exists(), 'Guard required')
    check(sha(normal(api / 'resources/suites/pack-pins.json')) == REVIEWED_PINS, 'Require approved site-14 pins')
    check(sha((api / 'resources/softn-native/wasm/container/zipp-php.wasm').read_bytes()) == ENGINE,
          'Require the remapped PHP guest runtime')
    out.mkdir(parents=True)
    for name in ['catalogue/FL-111', 'catalogue/FL-113', 'docs/connections/design', 'docs/connections/schemas',
                 'formlogic/backend']:
        shutil.copytree(host / name, out / name, ignore=shutil.ignore_patterns(
            '.env*', '*.log', '.phpunit.cache', 'storage', 'logs', 'node_modules', '__pycache__'))
    (out / 'scripts').mkdir()
    shutil.copyfile(host / 'scripts/test-workspace.py', out / 'scripts/test-workspace.py')
    shutil.copytree(out / 'catalogue/FL-111/pack', out / 'baseline/fl-111-mine-shift-handover')
    result = package(out)
    src = out / 'formlogic/backend/src'
    (src / 'Services/SupervisorBinding.php').write_bytes(normal(HERE / 'SupervisorBinding.php'))
    before = "$result = $this->native->containerRequest($app['id'], $containerReq,"
    change(src / 'Controllers/NativeAppController.php', [(before, r"""if ($plugin === null && $project['access'] === 'members') {
                    $identity = \FormLogic\Services\SupervisorBinding::bind($this->native, $this->users, $app, $identity,
                        $method, $path, $input['body'] ?? null);
                }
                """ + before)])
    result.update(scope='FL-111 standalone trial only. Existing suite pins intentionally reject this package.',
                  original=ORIGINAL, runtime=ENGINE, hostBridge=sha(normal(HERE / 'SupervisorBinding.php')))
    (out / 'supervisor-trial.json').write_bytes(encoded(result))
    print(json.dumps(result))


if __name__ == '__main__':
    main()
