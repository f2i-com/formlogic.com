"""Run real catalogue workflows on throwaway loopback MySQL and PHP hosts."""
import argparse
from contextlib import ExitStack, contextmanager
import json
import os
from pathlib import Path
import secrets
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.request

ROOT = Path(__file__).resolve().parents[2]
BACKEND = ROOT / 'formlogic/backend'
HIDDEN = getattr(subprocess, 'CREATE_NO_WINDOW', 0)


def free_port():
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        return sock.getsockname()[1]


@contextmanager
def background(command, log, **kwargs):
    with log.open('wb') as output:
        proc = subprocess.Popen(command, stdout=output, stderr=subprocess.STDOUT,
                                creationflags=HIDDEN, **kwargs)
        try:
            yield proc
        finally:
            if proc.poll() is None:
                proc.terminate()
                try:
                    proc.wait(15)
                except subprocess.TimeoutExpired:
                    proc.kill()
                    proc.wait()


@contextmanager
def database(tmp, mysql):
    def binary(name):
        return mysql / 'bin' / (name + '.exe' if os.name == 'nt' else name)

    password, port = secrets.token_hex(24), free_port()
    init, log = tmp / 'init.sql', tmp / 'mysql.log'
    init.write_text(f"ALTER USER 'root'@'localhost' IDENTIFIED BY '{password}';\n", encoding='ascii')
    common = [binary('mysqld'), '--no-defaults', f'--basedir={mysql}', f'--datadir={tmp / "data"}',
              '--console', '--skip-log-bin', '--secure-file-priv=NULL']
    with (tmp / 'init.log').open('wb') as output:
        subprocess.run([*common, '--initialize-insecure'], cwd=tmp, check=True, timeout=90,
                       creationflags=HIDDEN, stdout=output, stderr=subprocess.STDOUT)
    with background([*common, '--bind-address=127.0.0.1', f'--port={port}', '--mysqlx=OFF',
                     f'--init-file={init.as_posix()}', '--innodb-flush-log-at-trx-commit=2'], log, cwd=tmp) as server:
        for _ in range(600):
            if server.poll() is not None:
                raise RuntimeError('Temporary database failed to start')
            if b'ready for connections' in log.read_bytes():
                break
            time.sleep(.1)
        else:
            raise TimeoutError('Temporary database not ready')
        init.unlink()
        args = ['--no-defaults', '--no-login-paths', '--protocol=TCP', '--host=127.0.0.1',
                f'--port={port}', '--user=root']
        options = dict(creationflags=HIDDEN, env={**os.environ, 'MYSQL_PWD': password})

        def create():
            name = 'fl_test_' + secrets.token_hex(8)
            subprocess.run([binary('mysql'), *args, '-e', f'CREATE DATABASE {name} CHARACTER SET utf8mb4'],
                           **options, check=True)
            with (BACKEND / 'database/schema.sql').open('rb') as schema:
                subprocess.run([binary('mysql'), *args, name], **options, stdin=schema, check=True)
            return dict(DB_HOST='127.0.0.1', DB_PORT=port, DB_DATABASE=name, DB_USERNAME='root',
                        DB_PASSWORD=password)

        try:
            yield create
        finally:
            if server.poll() is None:
                subprocess.run([binary('mysqladmin'), *args, 'shutdown'], **options, timeout=30, check=True)
                # mysqladmin can return before the Windows server has released
                # the InnoDB files. Wait for the process before removing them.
                server.wait(timeout=45)


def prepare(api, engine):
    for name in ('bin', 'public', 'resources', 'src', 'config', 'database', 'vendor'):
        shutil.copytree(BACKEND / name, api / name, ignore=shutil.ignore_patterns('.env*', '*.log'))
    for name in ('composer.json', 'composer.lock', 'VERSION'):
        if (BACKEND / name).is_file():
            shutil.copy2(BACKEND / name, api / name)
    for name in ('forms', 'hosted-apps', 'packs', 'uploads', 'pack-screenshots'):
        (api / 'storage' / name).mkdir(parents=True)
    (api / 'logs').mkdir()
    if engine:
        # Never replace a release asset in a real checkout.
        demo = api.parent / 'demo-runtime'
        shutil.copytree(api / 'resources/softn-native', demo)
        container = demo / 'wasm/container'
        shutil.copyfile(engine / 'zipp_wasm_bg.wasm', container / 'zipp-php.wasm')
        shutil.copyfile(engine / 'zipp_wasm.js', container / 'zipp-php.glue.js')


def start(stack, tmp, api, args, config):
    child = tmp / config['DB_DATABASE']
    dest = child / 'backend'
    shutil.copytree(api, dest, copy_function=os.link)
    script = child / 'ci/router.php'
    script.parent.mkdir()
    router = (ROOT / 'formlogic/ci/router.php').read_text()
    script.write_text(router.replace("__DIR__ . '/../ui/dist'", "getenv('FORMLOGIC_WEB_ROOT')"), encoding='utf8')
    port = free_port()
    url = f'http://127.0.0.1:{port}'
    config.update(APP_ENV='development', APP_URL=url, CORS_ALLOWED_ORIGINS=url,
                  JWT_SECRET=secrets.token_hex(32), AUDIT_HMAC_KEY=secrets.token_hex(32),
                  DATA_ENCRYPTION_KEY=secrets.token_hex(32), SOFTN_CATALOG_ONLY='true',
                  PUBLISHED_SOFTN_PACKS_DIR=args.staged.as_posix(), FORMLOGIC_WEB_ROOT=args.dist.as_posix())
    if args.php_engine:
        config['MARKETPLACE_DEMO_RUNTIME_DIR'] = (api.parent / 'demo-runtime').as_posix()
    env = {k: v for k, v in os.environ.items() if not k.startswith(
        ('DB_', 'APP_', 'PUBLIC_', 'LOCAL_SOFTN', 'PUBLISHED_SOFTN', 'E2E_', 'WORKSPACE_', 'MARKETPLACE_'))}
    env.update({k: str(v) for k, v in config.items()})
    proc = stack.enter_context(background([
        'php', '-d', 'xdebug.mode=off', '-d', 'memory_limit=512M', '-d', 'max_execution_time=120',
        '-d', 'opcache.enable_cli=1', '-S', url[7:], '-t', args.dist, script,
    ], child / 'php.log', env=env, cwd=child))
    # First health can initialise the schema. Busy disposable Windows hosts
    # may exceed one socket timeout while the same process is still healthy.
    deadline = time.monotonic() + 90
    while time.monotonic() < deadline:
        if proc.poll() is not None:
            raise RuntimeError('Temporary PHP host exited')
        try:
            with urllib.request.urlopen(url + '/api/health', timeout=15) as response:
                if json.load(response)['status'] == 'ok' and proc.poll() is None:
                    return str(port)
        except (urllib.error.URLError, TimeoutError):
            time.sleep(.25)
    raise TimeoutError('Temporary PHP host not ready')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--mysql', type=Path, default=os.getenv('MYSQL_HOME'), required=not os.getenv('MYSQL_HOME'))
    parser.add_argument('--staged', type=Path, required=True)
    parser.add_argument('--projects', type=Path, required=True, help='Trusted app sources with tests/browser-flow.mjs')
    parser.add_argument('--dist', type=Path, default=ROOT / 'formlogic/ui/dist')
    parser.add_argument('--php-engine', type=Path, help='Optional local wasm-bindgen web output directory')
    parser.add_argument('--workers', type=int, choices=range(1, 17), default=3)
    parser.add_argument('--label', default='run-' + secrets.token_hex(5))
    parser.add_argument('--widths', default='1440,390')
    parser.add_argument('--dashboard', action='store_true', help='Enter through the guest dashboard and its app viewer')
    parser.add_argument('--screenshots', action='store_true', help='Keep default, customised and workflow screenshots')
    parser.add_argument('group', nargs='?', default='all')
    args = parser.parse_args()
    args.dist, args.staged = args.dist.resolve(), args.staged.resolve()
    if not (args.dist / 'index.html').is_file() or not list(args.staged.glob('*/pack/pack.json')):
        parser.error('Provide a built UI and the staged catalogue')
    with tempfile.TemporaryDirectory(prefix='fl-demos-') as folder, ExitStack() as stack:
        tmp = Path(folder)
        api = tmp / 'template'
        prepare(api, args.php_engine)
        create = stack.enter_context(database(tmp, args.mysql.resolve()))
        ports = [start(stack, tmp, api, args, create()) for _ in range(args.workers)]
        options = [flag for flag, enabled in [('--dashboard', args.dashboard), ('--screenshots', args.screenshots)] if enabled]
        result = subprocess.run(['node', Path(__file__).with_name('run.cjs'), args.label, ','.join(ports),
                                 args.group, args.widths, *options], cwd=ROOT, creationflags=HIDDEN,
                                env={**os.environ, 'FORMLOGIC_APP_SOURCES': str(args.projects.resolve())})
        return result.returncode


if __name__ == '__main__':
    raise SystemExit(main())
