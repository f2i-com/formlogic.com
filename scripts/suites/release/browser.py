"""Run the owner setup and independent review in a guarded local candidate.

Use --only C026 to select one workflow. Repeat --only for a batch. Use
--legacy all for the separate 12 equipment and mine operations journeys.
Each run uses temporary MySQL, synthetic identities, actual guest handlers
and the local UI build.
"""
import argparse
import hashlib
import importlib.util
import json
import os
from pathlib import Path

import re
import secrets
import shutil
import socket
import subprocess
import tempfile
import time

if __package__:
    from .browser_runtime import stamp
else:
    from browser_runtime import stamp

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[2]
WORKSPACE = (ROOT / '.git/workspace').resolve()
ROUTES = (
    'C026', 'C356', 'C388', 'C389', 'C402', 'C218', 'C220',
    'C036', 'C127', 'C168', 'C440', 'C145', 'C165', 'C088', 'C285',
    'C434', 'C444', 'C282', 'C442', 'C447', 'C075', 'C176', 'C253', 'C260', 'C281',
)
LEGACY = {'mining': ('C153', 'C154', 'C155', 'C158', 'C371', 'C160', 'C159', 'C156', 'C157'),
          'quarry': ('C161', 'C162'), 'hire': ('C004',)}
FLAGS = ('DISCOVERY', 'INSTALL', 'DELIVERY', 'REVIEW_INBOX', 'EXTRA_LOOKUPS', 'PRIVATE_LOOKUPS',
         'FINANCE_REVIEW', 'HANDOFF_REVIEW', 'RELEASE_REVIEW', 'OWNER_SETUP')
ALLOWED = {'PATH', 'HOME', 'SYSTEMROOT', 'USERPROFILE', 'APPDATA', 'LOCALAPPDATA',
           'TEMP', 'TMP', 'WINDIR', 'COMSPEC', 'PATHEXT', 'MYSQL_HOME', 'PLAYWRIGHT_BROWSERS_PATH'}
HIDDEN = getattr(subprocess, 'CREATE_NO_WINDOW', 0)


def check(condition, reason):
    if not condition:
        raise RuntimeError(reason)


def guarded(host):
    backend = host / 'formlogic/backend'
    check(WORKSPACE in host.parents and (host / 'catalogue').is_dir(), 'Use a private candidate in .git/workspace')
    check((backend / 'config/suite-candidate-guard.php').is_file()
          and b'suite-candidate-guard.php' in (backend / 'public/index.php').read_bytes()
          and not (backend / '.env').exists(), 'Expected the guarded candidate without .env')
    pins = hashlib.sha256((backend / 'resources/suites/pack-pins.json').read_bytes()).hexdigest()
    check(pins == json.loads((host / 'candidate-build.json').read_bytes())['pins'], 'Changed catalogue pins')
    check((backend / 'tests/Integration/SuiteSetupTest.php').is_file(), 'Missing SuiteSetupTest fixture')
    return backend


def workspace_runner(tmp, backend, legacy=False):
    # Reuse the existing isolated MySQL setup and shutdown logic. Replace only
    # its browser fixture selector and its developer-oriented web server hook.
    source = (ROOT / 'scripts/test-workspace.py').read_text(encoding='utf8')
    start = source.index('def browser_check(')
    end = source.index('def require_runtime_assets(', start)
    source = source[:start] + source[end:]
    old = 'suites=["--filter","testCreateBrowserFixture","tests/Integration/MiningWorkspaceTest.php"]'
    check(source.count(old) == 1, 'Recheck the browser fixture selector')
    fixture = 'LegacyBrowserTest' if legacy else 'SuiteSetupTest'
    source = source.replace(old, f'suites=["--fail-on-skipped","tests/Integration/{fixture}.php"]')
    driver = tmp / 'workspace_runner.py'
    driver.write_text(source, encoding='utf8')
    spec = importlib.util.spec_from_file_location('workspace_runner', driver)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    module.backend = backend
    return module


def browser(tmp, env, args):
    check(tmp.name.startswith('fl-workspace-') and str(tmp) == env['WORKSPACE_TEST_ROOT']
          and env['DB_HOST'] == '127.0.0.1' and int(env['DB_PORT']) > 1024 and int(env['DB_PORT']) != 3306
          and re.fullmatch(r'fl_test_[0-9a-f]{16}', env['DB_DATABASE']), 'Disposable database required')
    file = tmp / 'browser.json'
    seed = json.loads(file.read_bytes())
    check(sorted(c['setup']['route'] for c in seed['cases']) == sorted(args.only), 'Incomplete owner browser fixture')
    check(Path(seed['files']).resolve(strict=True).is_relative_to(tmp), 'Guest directory outside synthetic workspace')
    backend = guarded(args.host)
    home = tmp / 'formlogic'
    api = home / 'backend'
    dist = home / 'ui/dist'
    check(not (api / '.env').exists(), 'The browser copy must not contain a dotenv file')
    for native in {Path(case['files']).resolve(strict=True) for case in seed['cases']}:
        check(tmp in native.parents and home not in native.parents, 'Expected a separate disposable guest folder')
        shutil.copytree(native, api / 'storage/native-apps', dirs_exist_ok=True)
    for folder in ('storage/forms', 'storage/packs', 'storage/uploads', 'logs'):
        (api / folder).mkdir(parents=True, exist_ok=True)
    (home / 'ci').mkdir()
    shutil.copy2(backend.parent / 'ci/router.php', home / 'ci/router.php')
    shutil.copytree(args.dist, dist)
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        port = sock.getsockname()[1]
    host = '127.0.0.1:' + str(port)
    base = 'http://' + host
    # The candidate rejects .env and checks DB_HOST, DB_PORT and DB_DATABASE
    # directly via getenv(). Keep the per-run secrets in the child process only.
    settings = {key: value for key, value in env.items() if key.upper() in ALLOWED}
    settings.update({key: env[key] for key in ['DB_HOST', 'DB_PORT', 'DB_USERNAME', 'DB_PASSWORD', 'DB_DATABASE']})
    settings.update({'SUITES_' + flag: '1' for flag in args.flags})
    settings.update(APP_ENV='development', APP_URL=base, CORS_ALLOWED_ORIGINS=base,
                    FORMLOGIC_WEB_ROOT=dist.as_posix(), JWT_SECRET=secrets.token_hex(32),
                    AUDIT_HMAC_KEY=secrets.token_hex(32), DATA_ENCRYPTION_KEY=secrets.token_hex(32),
                    WORKSPACE_READ='1', WORKSPACE_WRITE='1', WORKSPACE_EVENTS='1', PILOT_METRICS='0',
                    PUBLISHED_SOFTN_PACKS_DIR=(args.host / 'catalogue').as_posix(), PUBLISHED_SOFTN_PACKS_REVISION='',
                    WORKSPACE_CONNECTION_EPOCH=seed['epoch'], SUITES_HANDOFF_KEY=seed['key'])
    with (tmp / 'app.log').open('wb') as log:
        server = subprocess.Popen(
            ['php', '-d', 'variables_order=EGPCS', '-d', 'xdebug.mode=off', '-d', 'memory_limit=512M',
             '-d', 'zend.exception_ignore_args=1', '-S', host, '-t', dist, home / 'ci/router.php'],
            cwd=tmp, env=settings, creationflags=HIDDEN, stdout=log, stderr=subprocess.STDOUT)
        try:
            for _ in range(200):
                with socket.socket() as sock:
                    if sock.connect_ex(('127.0.0.1', port)) == 0:
                        break
                check(server.poll() is None, 'Local PHP router failed')
                time.sleep(.1)
            else:
                raise TimeoutError('Local router did not start')
            with (args.out / 'checks.log').open('wb') as checks:
                subprocess.run(
                    ['node', HERE / 'owner-browser.cjs', base, file, args.out, args.action],
                    cwd=ROOT / 'formlogic/ui', check=True, timeout=240 + 180 * len(args.only), creationflags=HIDDEN,
                    stdout=checks, stderr=subprocess.STDOUT)
            results = json.loads((args.out / 'owner-results.json').read_bytes())
            check(sorted(r['route'] for r in results) == sorted(args.only), 'Incomplete browser results')
            return 0
        finally:
            if server.poll() is None:
                server.terminate()
                server.wait(timeout=20)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--host', type=Path, required=True)
    parser.add_argument('--out', type=Path, required=True)
    parser.add_argument('--stage', type=Path, default=WORKSPACE / 'authoritiesFinal13')
    groups = parser.add_mutually_exclusive_group()
    groups.add_argument('--only', choices=ROUTES, action='append')
    groups.add_argument('--legacy', choices=['all', *LEGACY])
    parser.add_argument('--dist', type=Path, default=ROOT / 'formlogic/ui/dist')
    action = parser.add_mutually_exclusive_group()
    action.add_argument('--decline', dest='action', action='store_const', const='decline')
    action.add_argument('--revoke', dest='action', action='store_const', const='revoke')
    parser.set_defaults(action='send')
    args = parser.parse_args()
    if args.legacy:
        check(args.action == 'send', 'Legacy operations have route-specific decisions')
        args.only = [route for group in LEGACY.values() for route in group] if args.legacy == 'all' else LEGACY[args.legacy]
    else:
        args.only = args.only or list(ROUTES)
    check(len(set(args.only)) == len(args.only), 'Duplicate route')
    args.host = args.host.resolve(strict=True)
    args.stage = args.stage.resolve(strict=True)
    check(WORKSPACE in args.stage.parents and (args.stage / 'catalogue').is_dir(), 'Expected a local authority stage')
    args.out = args.out.resolve()
    args.dist = args.dist.resolve(strict=True)
    check(WORKSPACE in args.out.parents and args.host not in args.out.parents and not args.out.exists(),
          'Use a fresh output directory inside .git/workspace, separate from the host')
    check((args.dist / 'index.html').is_file(), 'Build the UI or use --dist')
    api = guarded(args.host)
    runtime = stamp(args.host, args.dist, args.legacy)
    args.out.mkdir(parents=True)
    catalogue = args.host / 'catalogue'
    clean = {key: value for key, value in os.environ.items() if key.upper() in ALLOWED}
    clean.update(FORMLOGIC_SPECIALIST_PROJECTS='1', FORMLOGIC_TEST_CATALOGUE=str(catalogue),
                 FORMLOGIC_HANDOFF_ROOT=str(HERE.parent / 'handoffs'), FORMLOGIC_RELEASE_ROOT=str(HERE),
                 FORMLOGIC_AUTHORITY_STAGE=str(args.stage),
                 FORMLOGIC_HANDOFF_IDS=','.join(args.only))
    args.flags = ('DISCOVERY', 'INSTALL', 'DELIVERY') if args.legacy else FLAGS
    clean.update({'SUITES_' + flag: '1' for flag in args.flags})
    os.environ.clear()
    os.environ.update(clean)
    with tempfile.TemporaryDirectory(prefix='fl-workspace-') as directory:
        tmp = Path(directory).resolve()
        # PHPUnit writes a cache and some services open log files. Run the
        # tests and web server in the same copy, leaving the candidate intact.
        isolated = tmp / 'formlogic/backend'
        for folder in ('resources', 'vendor', 'public', 'src', 'database', 'config', 'bin', 'tests'):
            shutil.copytree(api / folder, isolated / folder, ignore=shutil.ignore_patterns('.env*', '*.log'))
        fixture = 'LegacyBrowserTest.php' if args.legacy else 'SuiteSetupTest.php'
        shutil.copy2(HERE / fixture, isolated / 'tests/Integration' / fixture)
        for name in ('composer.json', 'composer.lock', 'phpunit.xml'):
            shutil.copy2(api / name, isolated / name)
        for directory in ('storage/forms', 'storage/hosted-apps', 'storage/native-apps',
                          'storage/packs', 'storage/pack-screenshots', 'storage/uploads', 'logs'):
            (isolated / directory).mkdir(parents=True, exist_ok=True)
        shutil.copytree(args.host / 'docs/connections', tmp / 'docs/connections')
        runner = workspace_runner(tmp, isolated, args.legacy)
        runner.browser_check = lambda root, env: browser(root, env, args)
        status = runner.run_tests(tmp, catalogue, [], False, True)
        if not status:
            check(runtime == stamp(args.host, args.dist, args.legacy), 'Browser runtime changed during the run')
            (args.out / 'runtime.json').write_text(json.dumps({
                'runtime': runtime, 'action': args.action, 'legacy': args.legacy, 'routes': args.only,
            }, indent=2) + '\n', encoding='utf8')
        return status


if __name__ == '__main__':
    raise SystemExit(main())
