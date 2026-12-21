"""Run the connected workspace integration suite against isolated MySQL 8.4.
Requires MYSQL_HOME and an approved directory containing FL-nnn/pack projects.
No developer credentials or database are used.
"""
import argparse
import json
import shutil
import os
from pathlib import Path
import secrets
import socket
import subprocess
import tempfile
import time

tools = Path(__file__).resolve().parent
backend = tools.parent / "formlogic/backend"
mysql = Path(os.getenv("MYSQL_HOME", "C:/wamp64/bin/mysql/mysql8.4.7"))
hidden = getattr(subprocess, "CREATE_NO_WINDOW", 0)


def browser_check(tmp, env):
    """The CI router runs only from a private copy without the developer .env."""
    with socket.socket() as sock:
        sock.bind(("127.0.0.1",0))
        host="127.0.0.1:"+str(sock.getsockname()[1])
    base="http://"+host
    home=tmp/"formlogic"
    api=home/"backend"
    dist=home/"ui/dist"
    seed=json.loads((tmp/"browser.json").read_bytes())
    native=Path(seed["files"]).resolve(strict=True)
    if not native.is_relative_to(tmp):
        raise ValueError("Not a disposable guest directory")
    for folder in ("resources","vendor","public","src","database","config","bin"):
        shutil.copytree(backend/folder,api/folder,ignore=shutil.ignore_patterns(".env*","*.log"))
    shutil.copytree(native,api/"storage/native-apps")
    for directory in ("storage/forms","storage/packs","storage/uploads","logs"):
        (api/directory).mkdir(parents=True,exist_ok=True)
    (home/"ci").mkdir()
    shutil.copy2(backend.parent/"ci/router.php",home/"ci/router.php")
    shutil.copytree(backend.parent/"ui/dist",dist)
    settings={k:env[k] for k in ("DB_HOST","DB_PORT","DB_USERNAME","DB_PASSWORD","DB_DATABASE")}
    settings.update(APP_ENV="development",APP_URL=base,CORS_ALLOWED_ORIGINS=base,
                    FORMLOGIC_WEB_ROOT=dist.as_posix(),JWT_SECRET=secrets.token_hex(32),
                    AUDIT_HMAC_KEY=secrets.token_hex(32),DATA_ENCRYPTION_KEY=secrets.token_hex(32),
                    WORKSPACE_READ="1",WORKSPACE_WRITE="1",WORKSPACE_EVENTS="1",
                    WORKSPACE_CONNECTION_EPOCH=secrets.token_hex(24),PILOT_METRICS="0")
    (api/".env").write_text("".join(f"{k}={v}\n" for k,v in settings.items()),encoding="utf8")
    allowed={"PATH","HOME","SYSTEMROOT","USERPROFILE","APPDATA","LOCALAPPDATA","TEMP","TMP","WINDIR","COMSPEC"}
    php_env={k:v for k,v in os.environ.items() if k.upper() in allowed}
    with (tmp/"app.log").open("wb") as log:
        server=subprocess.Popen(["php","-d","xdebug.mode=off","-d","memory_limit=512M","-S",host,"-t",
                              dist,home/"ci/router.php"],cwd=tmp,env=php_env,creationflags=hidden,
                              stdout=log,stderr=subprocess.STDOUT)
        try:
            for _ in range(200):
                with socket.socket() as sock:
                    if sock.connect_ex(("127.0.0.1",int(host.split(":")[1])))==0:
                        break
                if server.poll() is not None:
                    raise RuntimeError("Local CI router failed")
                time.sleep(0.1)
            else:
                raise TimeoutError("Loopback router timed out")
            return subprocess.run(["node","scripts/workspace-ui/connected.mjs",base,tmp/"browser.json"],
                                  cwd=backend.parent/"ui",timeout=240).returncode
        finally:
            server.terminate()
            server.wait(timeout=20)


def require_runtime_assets(api):
    ui = api.parent / "ui"
    native = api / "resources/softn-native/provenance.json"
    zipp = ui / "vendor/zipp-wasm/SOURCE.json"
    if not native.is_file() or not zipp.is_file():
        raise RuntimeError("Copy matching native and ZIPP runtime assets into the isolated tree first")
    record = json.loads(zipp.read_bytes())
    if "web" in record.get("variants", {}) and not (ui/"vendor/zipp-wasm-web").is_dir():
        raise RuntimeError("The installed ZIPP release also requires ui/vendor/zipp-wasm-web")


def migration_check(tmp, env, suite=False):
    # Only the original, pinned database layer from this repository is executed.
    baseline = '2788865859e00fa47a1209d89b79676bcd1b23f6'
    names = ['MySQLConnection.php', 'SQLiteConnection.php']
    if suite:
        baseline = '1607b9ea9d6b583fe2e90850b0209bc0083303fc'
        names.append('WorkspaceSchema.php')
        env = dict(env, WORKSPACE_SUITE_UPGRADE='1')
    for name in names:
        original = subprocess.check_output(
            ['git', 'show', f'{baseline}:formlogic/backend/src/Database/{name}'], cwd=backend)
        (tmp/name).write_bytes(original)
    for phase in ('populate', 'upgrade', 'rollback', 'reapply'):
        subprocess.run(['php',tools/'rehearse-workspace.php',phase], env=env,
                       cwd=backend, check=True, timeout=180)
    return 0


def run_tests(tmp, projects, suites, composer_test, browser, migration=False):
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    pwd = secrets.token_hex(24)
    db = "fl_test_" + secrets.token_hex(8)
    data = tmp / "data"
    init = tmp / "init.sql"
    init.write_text(
        f"ALTER USER 'root'@'localhost' IDENTIFIED BY '{pwd}';\n"
        f"CREATE DATABASE {db} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\n",
        encoding="ascii",
    )
    common = [mysql / "bin/mysqld", "--no-defaults", f"--basedir={mysql}", f"--datadir={data}",
              "--console", "--skip-log-bin", "--secure-file-priv=NULL"]
    if os.name == "nt":
        common[0] = common[0].with_suffix(".exe")
    log = tmp / "mysqld.log"
    with log.open("wb") as output:
        opts = dict(cwd=tmp, creationflags=hidden, stdout=output, stderr=subprocess.STDOUT)
        subprocess.run([*common, "--initialize-insecure"], **opts, check=True, timeout=90)
        server = subprocess.Popen([
            *common, "--bind-address=127.0.0.1", f"--port={port}", "--mysqlx=OFF",
            f"--init-file={init.as_posix()}", "--innodb-flush-log-at-trx-commit=2",
        ], **opts)
        try:
            for _ in range(600):
                if server.poll() is not None:
                    raise RuntimeError("Isolated MySQL failed to start")
                if b"ready for connections" in log.read_bytes():
                    break
                time.sleep(0.1)
            else:
                raise TimeoutError("Timed out waiting for isolated MySQL")
            init.unlink()
            env = {**os.environ, "DB_HOST":"127.0.0.1", "DB_PORT":str(port),
                   "DB_TEST_DATABASE":db, "DB_USERNAME":"root", "DB_PASSWORD":pwd, "DB_DATABASE":db,
                   "WORKSPACE_TEST_ROOT":str(tmp), "WORKSPACE_TEST_PACKS":str(projects),
                   "WORKSPACE_READ":"0", "WORKSPACE_WRITE":"0", "WORKSPACE_EVENTS":"0",
                   "SUITES_DISCOVERY":"0", "SUITES_INSTALL":"0", "SUITES_DELIVERY":"0", "SUITES_X002_TRIAL":"0",
                   "WORKSPACE_SUITE_UPGRADE":"0", "XDEBUG_MODE":"off", "APP_ENV":"testing", "PUBLISHED_SOFTN_PACKS_DIR":"", "LOCAL_SOFTN_PACKS_DIR":""}
            if migration:
                return migration_check(tmp, env, migration == 'suites')
            if composer_test:
                if (backend / ".env").exists():
                    raise RuntimeError("Use a disposable checkout without .env for the full suite")
                require_runtime_assets(backend)
                env["COMPOSER_PROCESS_TIMEOUT"]="0"  # process itself has a bounded timeout below
                ini = tmp / "ini"
                ini.mkdir()
                (ini / "testing.ini").write_text("variables_order=EGPCS\n", encoding="ascii")
                env["PHP_INI_SCAN_DIR"] = os.pathsep + str(ini)
                cmd = ["cmd.exe", "/d", "/c", "composer", "test"] if os.name == "nt" else ["composer", "test"]
                subprocess.run(["php", "-r", "exit(isset($_ENV['DB_TEST_DATABASE']) ? 0 : 1);"],
                               env=env, cwd=backend, check=True)
                return subprocess.run(cmd, cwd=backend, env=env, timeout=5400).returncode
            if browser:
                env["WORKSPACE_TEST_BROWSER"]="1"
                suites=["--filter","testCreateBrowserFixture","tests/Integration/MiningWorkspaceTest.php"]
            result=subprocess.run(["php","-d","variables_order=EGPCS","-d","zend.exception_ignore_args=1","vendor/bin/phpunit",
                "--display-skipped","--no-progress", *suites], cwd=backend,env=env,timeout=2400).returncode
            return browser_check(tmp,env) if browser and result==0 else result
        finally:
            # Only shut down the server started by this process, even if PHP failed.
            try:
                if server.poll() is None:
                    subprocess.run([mysql / ("bin/mysqladmin.exe" if os.name == "nt" else "bin/mysqladmin"),
                                    "--no-defaults", "--no-login-paths", "--protocol=TCP", "--host=127.0.0.1",
                                    f"--port={port}", "--user=root", "shutdown"],
                                   env={**os.environ, "MYSQL_PWD": pwd}, creationflags=hidden, timeout=30)
                server.wait(timeout=10)
            except subprocess.TimeoutExpired:
                server.kill()
                server.wait()


if __name__ == "__main__":
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--projects", required=True, type=Path)
    mode=parser.add_mutually_exclusive_group()
    mode.add_argument("--composer-test", action="store_true")
    mode.add_argument("--migration", action="store_true", help="Rehearse populated upgrade and code rollback from the pinned original revision")
    mode.add_argument("--suite-migration", action="store_const", dest="migration", const="suites",
                      help="Rehearse upgrade from populated workspace v1 and roll back with suite records intact")
    mode.add_argument("--browser", action="store_true",help="Exercise real signed-in transfer UI in Chromium after npm run build")
    parser.add_argument("suites", nargs="*", default=["tests/Integration/MiningWorkspaceTest.php"])
    args=parser.parse_args()
    if not args.projects.is_dir():
        parser.error("Approved projects root not found")
    with tempfile.TemporaryDirectory(prefix="fl-workspace-") as root:
        raise SystemExit(run_tests(Path(root).resolve(),args.projects.resolve(),args.suites,args.composer_test,args.browser,args.migration))
