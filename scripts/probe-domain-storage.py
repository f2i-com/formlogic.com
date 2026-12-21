"""Exercise approved local fixture copies, looking for persisted row changes and a real native CSV.
Requires the current static source audit. Never boot FormLogic, connect to MySQL or load a .env.
"""
import argparse
import concurrent.futures
import csv
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
import time

ROOT = Path(__file__).resolve().parents[1]
DOCS = ROOT / 'docs/workspace'
OUT = DOCS / 'evidence/domain-storage.json'
STORE = ROOT / 'formlogic/backend/src/Services/NativeRecordStore.php'
WITNESS = ROOT / 'scripts/domain-storage-witness.php'
SHELL = Path(__file__).resolve()
PILOT = ['FL-111','FL-112','FL-113','FL-115','FL-116','FL-117','DogWalking','FoodOrders']
SHA = lambda b: hashlib.sha256(b).hexdigest()
PROBE = SHA(SHELL.read_bytes() + WITNESS.read_bytes() + STORE.read_bytes())
HANDLE = b'public function handle(ServerRequest $request)'
WRAPPER = br'''public function handle(ServerRequest $request)
    {
        return \FormLogic\Qualification\Witness::observe($request, fn() => $this->originalHandle($request));
    }

    private function originalHandle(ServerRequest $request)'''


def checks(ok, reason):
    if not ok:
        raise ValueError(reason)


def capture(root, code, audit):
    base = root / code
    checks(base.resolve().parent == root and not base.is_symlink(), 'project location')
    body = (base / 'tests/acceptance.test.php').read_bytes()
    checks(SHA(body) == audit['sha256'], 'fixture revision')
    phone = None
    if b"require __DIR__ . '/phone.test.php';" in body:
        extra = base / 'tests/phone.test.php'
        checks(extra.is_file() and not extra.is_symlink() and extra.resolve().is_relative_to(base.resolve()), 'missing included phone fixture')
        phone = extra.read_bytes()
    install = (base / 'pack/install.json').read_bytes()
    tables = {}
    for form in json.loads(install)['forms']:
        b = form['settings']['nativeTableBinding']
        pk = b['primaryKey']
        checks(isinstance(pk, list) and pk and all(re.fullmatch('[a-zA-Z_][a-zA-Z0-9_]*', k) for k in [b['table'], *pk]), 'binding')
        tables[b['table']] = pk
    checks(tables, 'no domain bindings')
    backend = base / 'source/backend'
    files = {}
    for path in sorted(backend.rglob('*')):
        checks(not path.is_symlink() and path.resolve().is_relative_to(base.resolve()), 'unexpected filesystem link')
        if path.is_file():
            checks(not path.name.startswith('.env') and path.suffix not in ('.db', '.sqlite'), 'unexpected environment or data')
            files[path.relative_to(backend).as_posix()] = path.read_bytes()
    inputs = json.dumps({k: SHA(v) for k,v in files.items()}, sort_keys=True).encode() + body + install
    if phone is not None:
        inputs += SHA(phone).encode()
    return body, files, tables, phone, SHA(inputs + PROBE.encode())


def run(code, folder, body, files, tables, phone, report):
    # Only files under this single disposable root are visible to guest PHP.
    db = folder / 'db'
    db.mkdir()
    test = folder / 'tests/acceptance.test.php'
    test.parent.mkdir()
    if phone is not None:
        (test.parent / 'phone.test.php').write_bytes(phone)
        report['phoneFixtureSha256'] = SHA(phone)
    if code in ('FoodOrders', 'DogWalking'):
        marker = b"Db::shared('sqlite::memory:');"
        checks(body.count(marker) == 1, 'unknown memory fixture')
        body = body.replace(marker, b"Db::shared('sqlite:' . sys_get_temp_dir() . '/fixture.db');")
        report['mode'] = 'memory fixture copied to temporary file'
    else:
        report['mode'] = 'original file fixture'
    test.write_bytes(body)
    app = 'vendor/slim-compat/App.php'
    checks(files[app].count(HANDLE) == 1, 'unrecognised guest request handler')
    files[app] = files[app].replace(HANDLE, WRAPPER)
    for name, data in files.items():
        dest = folder / 'source/backend' / name
        dest.parent.mkdir(parents=True, exist_ok=True)
        dest.write_bytes(data)
    shutil.copyfile(STORE, folder / STORE.name)
    shutil.copyfile(WITNESS, folder / WITNESS.name)
    (folder / 'tables.json').write_text(json.dumps(tables), encoding='ascii')
    env = {k:v for k,v in os.environ.items() if k.upper() in ('SYSTEMROOT','PATH','WINDIR','COMSPEC','PATHEXT')}
    env.update(XDEBUG_MODE='off', TEMP=str(db), TMP=str(db), TMPDIR=str(db))
    cmd = ['php','-d','error_reporting=E_ALL','-d','log_errors=0','-d','display_errors=1',
           '-d','zend.exception_ignore_args=1','-d','allow_url_fopen=0',
           '-d','disable_functions=exec,shell_exec,system,passthru,proc_open,popen,curl_exec,fsockopen,stream_socket_client',
           '-d',f'open_basedir={folder}','-d',f'sys_temp_dir={db}','-d',f'auto_prepend_file={folder / WITNESS.name}', test]
    proc = subprocess.run(cmd, cwd=folder, env=env, timeout=120, capture_output=True,
                          creationflags=getattr(subprocess, 'CREATE_NO_WINDOW', 0))
    output = proc.stdout + proc.stderr
    report['fixtureExit'] = proc.returncode
    file = folder / 'observation.json'
    evidence = json.loads(file.read_text()) if file.exists() else {}
    if proc.returncode or re.search(br'(?m)^(?:PHP )?(?:Fatal error|Warning|Deprecated|Parse error):', output):
        # Never persist response bodies, database paths or command output.
        trace = re.findall(br'(?:^|[/\\])([a-zA-Z0-9._-]+\.php)(?::| on line )([0-9]+)', output)
        report['reason'] = 'fixture failed or warned'
        if trace:
            report['where'] = ':'.join(s.decode() for s in trace[0])
    elif evidence.get('table') in tables and evidence.get('csvRoundtrip') and evidence.get('readOnlyReopen'):
        report.update(evidence)
        report['outcome'] = 'passed'
    else:
        report['outcome'] = 'unproven'
        report['reason'] = evidence.get('reason','no observation')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--projects', required=True, type=Path)
    parser.add_argument('--jobs', type=int, choices=range(1,5), default=2)
    parser.add_argument('--shard', type=int, help='Zero-based pilot-first batch of ten')
    parser.add_argument('--resume', action='store_true')
    args = parser.parse_args()
    root = args.projects.resolve(strict=True)
    with (DOCS / 'domain-fixtures.csv').open(encoding='utf8') as f:
        rows = {r['project']:r for r in csv.DictReader(f)}
    ordered = PILOT + sorted(set(rows) - set(PILOT))
    checks(set(ordered) == {'DogWalking','FoodOrders',*(f'FL-{i:03}' for i in range(1,251))},'Unexpected inventory')
    checks((root/'FL-001/tests/acceptance.test.php').is_file(), 'No approved fixtures at root')
    if args.shard is not None:
        checks(0 <= args.shard * 10 < len(ordered),'Invalid batch')
    previous = json.loads(OUT.read_text(encoding='utf8')) if OUT.exists() and args.resume else {}
    reports = {}
    OUT.parent.mkdir(parents=True,exist_ok=True)

    def execute(code):
        started = time.monotonic()
        report = {'outcome':'failed', 'fixtureSha256':rows[code]['sha256']}
        try:
            body, files, tables, phone, revision = capture(root, code, rows[code])
            report['revision'] = revision
            prior = previous.get('rows',{}).get(code,{})
            if prior.get('revision') == revision and prior.get('outcome') == 'passed':
                return code, prior
            if args.shard is not None and ordered.index(code)//10 != args.shard:
                return code, {'outcome':'not run'}
            with tempfile.TemporaryDirectory(prefix='fl-row-') as path:
                run(code, Path(path).resolve(), body, files, tables, phone, report)
        except ValueError as e:
            report['reason'] = str(e) if type(e) is ValueError else type(e).__name__
        except Exception as e:
            report['reason'] = type(e).__name__
        report['durationMs'] = round((time.monotonic()-started)*1000)
        return code, report

    php = subprocess.check_output(['php','-r','echo PHP_VERSION;'],text=True)
    with concurrent.futures.ThreadPoolExecutor(max_workers=args.jobs) as pool:
        for i in range(0,len(ordered),10):
            group = ordered[i:i+10]
            reports.update(pool.map(execute,group))
            summary = {s:sum(r['outcome']==s for r in reports.values()) for s in ['passed','failed','unproven','not run']}
            doc = dict(probeSha256=PROBE,php=php,summary=summary,rows=reports)
            temp = OUT.with_suffix('.tmp')
            temp.write_text(json.dumps(doc,indent=2)+'\n',encoding='utf8',newline='\n')
            temp.replace(OUT)
            if args.shard is None or args.shard == i//10:
                print('Batch',i//10,summary,flush=True)
    return int(bool(summary['failed'] or summary['unproven']))


if __name__=='__main__':
    raise SystemExit(main())
