"""Exercise the compiled installer with a fresh localhost account, PHP and MySQL.

Run from formlogic/ui. Requires a built UI, staged catalogue, MySQL, PHP
and the Playwright Chromium browser. No external host or database argument.
"""
import argparse
from concurrent.futures import ThreadPoolExecutor
import hashlib
import json
from contextlib import ExitStack
import importlib.util
import os
from pathlib import Path
import secrets
import shutil
import subprocess
import sys
import tempfile
import time
import urllib.request
import urllib.error

UI = Path(__file__).resolve().parent.parent
spec = importlib.util.spec_from_file_location('guest_host', UI.parents[1] / 'scripts/demo-workflows/host.py')
host = importlib.util.module_from_spec(spec)
spec.loader.exec_module(host)


def main():
    if hasattr(sys.stdout, 'reconfigure'):
        sys.stdout.reconfigure(errors='replace')
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--mysql', type=Path, required=True)
    parser.add_argument('--staged', type=Path, required=True)
    mode = parser.add_mutually_exclusive_group()
    mode.add_argument('--business-homes', action='store_true',
                      help='Install the core suites and open their apps on desktop and phone with sharing disabled.')
    parser.add_argument('--lifecycle', action='store_true',
                        help='Also cancel and retry a change, upgrade, change apps, restore, pause, detach and resume.')
    parser.add_argument('--two-workers', action='store_true',
                        help='Split the explicit list across two disposable schemas, owners and PHP hosts.')
    parser.add_argument('--industries', help='Comma-separated business-home IDs for an isolated shard, e.g. S16,S12.')
    parser.add_argument('--combined', action='store_true',
                        help='Use the guarded combined backend beside --staged, only for business-home tests.')
    mode.add_argument('--asset-only', action='store_true',
                      help='Review available studio gear without registering a new asset.')
    mode.add_argument('--finance-only', action='store_true',
                      help='Review a quote with a separate active member. No external mail provider.')
    mode.add_argument('--member-only', action='store_true',
                      help='Check current fishing club membership without changing either record.')
    mode.add_argument('--visit-only', action='store_true',
                      help='Review a confirmed visitor parking reservation without registering a visit.')
    mode.add_argument('--supply-only', action='store_true',
                      help='Review a fabric shortage without changing the cutting sheet or sending an order.')
    mode.add_argument('--window-only', action='store_true',
                      help='Check a private spa vacancy lookup with owner consent and at most five minutes of access.')
    mode.add_argument('--schema-only', action='store_true',
                      help='Install Web release and verify the reviewed scenario and column revision.')
    mode.add_argument('--lookup-only', action='store_true',
                      help='Install Hire depot and check a read-only, privacy-filtered asset lookup.')
    mode.add_argument('--duty-only', action='store_true',
                      help='Review a fishing event and existing shift without assigning a volunteer.')
    mode.add_argument('--repair-only', action='store_true',
                      help='Review a damaged return against a matched machine without creating a work order.')
    mode.add_argument('--issued-only', action='store_true',
                      help='Review a matching issued hire line and existing stop without dispatching equipment.')
    mode.add_argument('--inbox-only', action='store_true',
                      help='Install Party packages, qualify courier review and verify acknowledgment without dispatch.')
    mode.add_argument('--public-only', action='store_true',
                        help='Compare all public cores to the catalogue on desktop and phone. Skip account creation and imports.')
    parser.add_argument('--private-php', type=Path,
                        help='Optional directory containing the exact private engine pair pinned by guest.json.')
    parser.add_argument('--dist', type=Path, default=UI / 'dist')
    parser.add_argument('--screenshots', type=Path, help='Output folder for application screenshots')
    args = parser.parse_args()
    args.dist, args.staged = args.dist.resolve(), args.staged.resolve()
    if not (args.dist / 'index.html').is_file() or not list(args.staged.glob('*/pack/pack.json')):
        parser.error('Provide a compiled UI and a staged catalogue')
    if (args.industries or args.combined or args.lifecycle) and not args.business_homes:
        parser.error('These options require --business-homes')
    if args.two_workers:
        ids = args.industries.split(',') if args.industries else []
        if (not args.business_homes or args.private_php or len(ids) < 2 or len(set(ids)) != len(ids)
                or not all(item.startswith('S') and item[1:].isdigit() for item in ids)):
            parser.error('Use two workers with --business-homes, distinct --industries and the reviewed default engine')
    if args.combined:
        target = args.staged.parent
        candidate = target / 'formlogic/backend'
        receipt = json.loads((target / 'candidate-build.json').read_text(encoding='utf8'))
        reviewed = json.loads((UI.parents[1] / 'docs/suites/site-14.json').read_text(encoding='utf8'))
        pins = (candidate / 'resources/suites/pack-pins.json').read_bytes()
        if (args.staged.name != 'catalogue' or (candidate / '.env').exists()
                or not (candidate / 'config/suite-candidate-guard.php').is_file()
                or receipt['scope'] != 'Loopback release qualification only'
                or receipt['pins'] != reviewed['packagePins'] or hashlib.sha256(pins).hexdigest() != receipt['pins']):
            parser.error('Use a guarded loopback candidate with the reviewed combined pins')
        host.BACKEND = candidate
    # Run both the HTTP server and worker with the same throwaway configuration.
    # Never pick up a developer's .env, real email provider or external database.
    safe = {k: v for k, v in os.environ.items() if k.upper() in {
        'PATH', 'PATHEXT', 'SYSTEMROOT', 'COMSPEC', 'USERPROFILE', 'TEMP', 'TMP', 'HOME',
        'LOCALAPPDATA', 'APPDATA', 'PLAYWRIGHT_BROWSERS_PATH', 'WINDIR', 'SYSTEMDRIVE',
    }}
    os.environ.clear()
    os.environ.update(safe)
    with tempfile.TemporaryDirectory(prefix='fl-suite-ui-') as folder, ExitStack() as stack:
        tmp = Path(folder)
        create = stack.enter_context(host.database(tmp, args.mysql.resolve()))
        if not args.two_workers:
            return run_tests(args, safe, tmp, create())
        # Only link the disposable copy. Never link test storage or files to
        # the developer's checkout. Start both processes after cloning.
        first, second = create(), create()
        backend = tmp / first['DB_DATABASE'] / 'backend'
        host.prepare(backend, None)
        shutil.copytree(backend, tmp / second['DB_DATABASE'] / 'backend', copy_function=os.link)
        jobs = []
        with ThreadPoolExecutor(max_workers=2) as executor:
            for index, config in enumerate((first, second)):
                options = argparse.Namespace(**vars(args))
                options.industries = ','.join(ids[index::2])
                if args.screenshots:
                    options.screenshots = args.screenshots / f'worker-{index + 1}'
                jobs.append(executor.submit(run_tests, options, safe, tmp, config))
            statuses = [job.result() for job in jobs]
        return 1 if any(statuses) else 0


def run_tests(args, safe, tmp, config):
    with ExitStack() as stack:
        config.update(SUITES_DISCOVERY='1', SUITES_INSTALL='1', SUITES_DELIVERY='1',
                      WORKSPACE_READ='1', WORKSPACE_WRITE='1', WORKSPACE_EVENTS='1',
                      WORKSPACE_CONNECTION_EPOCH=secrets.token_hex(16))
        if args.asset_only:
            config.update(SUITES_REVIEW_INBOX='1', SUITES_EXTRA_LOOKUPS='1',
                          SUITES_PRIVATE_LOOKUPS='1', SUITES_ASSET_REVIEW='1')
        if args.finance_only:
            config.update(SUITES_REVIEW_INBOX='1', SUITES_FINANCE_REVIEW='1')
        if args.member_only or args.visit_only or args.inbox_only or args.issued_only or args.repair_only or args.duty_only or args.supply_only:
            config.update(SUITES_REVIEW_INBOX='1')
        if args.window_only or args.visit_only or args.member_only:
            config.update(SUITES_EXTRA_LOOKUPS='1', SUITES_PRIVATE_LOOKUPS='1')
        if args.schema_only:
            config.update(SUITES_EXTRA_LOOKUPS='1')
        if args.public_only:
            config.update(SUITES_INSTALL='0', SUITES_DELIVERY='0', WORKSPACE_WRITE='0', WORKSPACE_EVENTS='0')
        if args.business_homes:
            config.update(SUITES_DELIVERY='0', WORKSPACE_WRITE='0', WORKSPACE_EVENTS='0',
                          FORMLOGIC_TEST_INDUSTRIES=args.industries or '', FORMLOGIC_TEST_LIFECYCLE=int(args.lifecycle))
        folder = tmp / config['DB_DATABASE']
        backend = folder / 'backend'
        if not args.two_workers:
            host.prepare(backend, None)
        if args.private_php:
            # Only the newly copied backend receives test runtime files. No
            # in-place replacements in this repo, pack sources or a live host.
            expected = json.loads((UI.parents[1] / 'docs/suites/guest.json').read_text('utf8'))['sha256']
            target = backend / 'resources/softn-native/wasm/container'
            if not target.resolve().is_relative_to(tmp.resolve()) or not tmp.name.startswith('fl-suite-ui-'):
                raise RuntimeError('Unexpected runtime location')
            for name, dest, key in [('zipp_wasm_bg.wasm', 'zipp-php.wasm', 'privatePhpWasm'),
                                    ('zipp_wasm.js', 'zipp-php.glue.js', 'privatePhpGlue')]:
                artifact = args.private_php / name
                if hashlib.sha256(artifact.read_bytes()).hexdigest() != expected[key]:
                    raise RuntimeError('Unexpected private runtime build')
                shutil.copyfile(artifact, target / dest)
            config.update(PRIVATE_TEST_ENGINE='1')
        router = folder / 'ci/router.php'
        router.parent.mkdir()
        router.write_text((UI.parent / 'ci/router.php').read_text('utf8').replace(
            "__DIR__ . '/../ui/dist'", "getenv('FORMLOGIC_WEB_ROOT')"), encoding='utf8')
        port = str(host.free_port())
        origin = 'http://127.0.0.1:' + port
        config.update(APP_ENV='development', APP_URL=origin, CORS_ALLOWED_ORIGINS=origin,
                      JWT_SECRET=secrets.token_hex(32), AUDIT_HMAC_KEY=secrets.token_hex(32),
                      DATA_ENCRYPTION_KEY=secrets.token_hex(32), SOFTN_CATALOG_ONLY='true',
                      PUBLISHED_SOFTN_PACKS_DIR=args.staged.as_posix(), FORMLOGIC_WEB_ROOT=args.dist.as_posix())
        env = {**safe, **{k: str(v) for k, v in config.items()}}
        server = stack.enter_context(host.background([
            'php', '-d', 'xdebug.mode=off', '-d', 'memory_limit=512M', '-d', 'max_execution_time=180',
            '-d', 'opcache.enable_cli=1', '-S', origin[7:], '-t', args.dist, router,
        ], folder / 'php.log', env=env, cwd=folder))
        for _ in range(60):
            if server.poll() is not None:
                raise RuntimeError('Temporary host stopped')
            try:
                with urllib.request.urlopen(origin + '/api/health', timeout=170) as response:
                    if response.status == 200:
                        break
            except urllib.error.URLError:
                time.sleep(.35)
        else:
            raise RuntimeError('Temporary host did not initialise')
        cmd = ['node', Path(__file__).with_name('suite-browser.cjs'), port, backend,
               'homes' if args.business_homes else
               'asset' if args.asset_only else
               'finance' if args.finance_only else 'public' if args.public_only else 'duty' if args.duty_only else 'repair' if args.repair_only else
               'member' if args.member_only else 'visit' if args.visit_only else 'window' if args.window_only else 'supply' if args.supply_only else 'issued' if args.issued_only else 'schema' if args.schema_only else
               'inbox' if args.inbox_only else 'lookup' if args.lookup_only else 'owner']
        if args.screenshots:
            cmd.append(args.screenshots.resolve())
        result = subprocess.run(cmd, env=env,
                                creationflags=host.HIDDEN, cwd=UI, timeout=7200 if args.business_homes else 600 if args.public_only else 330,
                                capture_output=True, text=True, encoding='utf-8', errors='replace')
        print(result.stdout[-600:])
        if result.returncode:
            print(result.stderr[-1300:])
        return result.returncode


if __name__ == '__main__':
    raise SystemExit(main())
