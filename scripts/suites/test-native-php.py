"""Repeat selected workspace tests on a scratch backend with the reviewed private PHP runtime."""
import argparse
import hashlib
import json
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[2]
API = ROOT / 'formlogic/backend'


def main():
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument('--projects', required=True, type=Path)
    source = cli.add_mutually_exclusive_group(required=True)
    source.add_argument('--php-engine', type=Path, help='Previously audited private runtime from guest.json')
    source.add_argument('--zipp-source', type=Path, help='Build the reviewed patch from a local ZIPP repository')
    cli.add_argument('--out', type=Path, help='New .git/workspace build directory for --zipp-source')
    cli.add_argument('tests', nargs='+', type=Path)
    args = sys.argv[1:]
    split = args.index('--') if '--' in args else len(args)
    extra = args[split:]
    options = cli.parse_args(args[:split])
    allowed = {'--fail-on-warning', '--fail-on-skipped', '--display-warnings', '--display-errors'}
    if any(arg not in allowed and not arg.startswith('--filter=') for arg in extra[1:]):
        cli.error('Only test filters and diagnostic options are supported')
    if not options.projects.is_dir():
        cli.error('Supply the reviewed public catalogue directory')
    tests = []
    for name in options.tests:
        path = (API / name).resolve(strict=True)
        if path.parent != API / 'tests/Integration' or path.name not in ('SuiteLookupTest.php', 'SuiteSiteDiaryTest.php'):
            cli.error('Supply backend-relative paths to the lookup or diary trial tests')
        tests.append(path.relative_to(API))
    if bool(options.zipp_source) != bool(options.out):
        cli.error('--out is required only with --zipp-source')
    if options.zipp_source:
        from private_php import build
        engine, checks = build(options.zipp_source, options.out)
    else:
        engine = options.php_engine
        checks = json.loads((ROOT / 'docs/suites/guest.json').read_bytes())['sha256']
    payloads = {}
    for name, file, digest in [('zipp_wasm.js', 'zipp-php.glue.js', 'privatePhpGlue'),
                               ('zipp_wasm_bg.wasm', 'zipp-php.wasm', 'privatePhpWasm')]:
        data = (engine / name).read_bytes()
        if hashlib.sha256(data).hexdigest() != checks[digest]:
            raise ValueError('Unexpected private engine. Review the runtime before testing.')
        payloads[file] = data
    with tempfile.TemporaryDirectory(prefix='fl-private-php-') as temp:
        work = Path(temp)
        backend = work / 'formlogic/backend'
        for folder in ('config', 'database', 'resources', 'src', 'tests', 'vendor'):
            shutil.copytree(API / folder, backend / folder, ignore=shutil.ignore_patterns('.env*', '*.log', '.phpunit.cache'))
        for file in ('phpunit.xml','composer.json','composer.lock'):
            shutil.copyfile(API / file, backend / file)
        for file in ('scripts/test-workspace.py', 'scripts/suites/diary/SiteDiaryTrial.php',
                     'docs/connections/design/connections.json'):
            (work / file).parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(ROOT / file, work / file)
        shutil.copytree(ROOT / 'docs/connections/schemas', work / 'docs/connections/schemas')
        for file, data in payloads.items():
            (backend / 'resources/softn-native/wasm/container' / file).write_bytes(data)
        command = [sys.executable, '-B', 'scripts/test-workspace.py', '--projects',
                   str(options.projects.resolve(strict=True)), *tests, *extra]
        return subprocess.run(command, cwd=work).returncode


if __name__ == '__main__':
    raise SystemExit(main())
