"""Inspect explicitly trusted numbered SoftN packages pinned by the qualification reports.

This is a development probe. It boots the original PHP entry point in a new
temporary directory per app. It never boots an installed app or sends a request
to a web server. The roster is evidence for adapter authors, not a grant list.
"""
import argparse
from collections import Counter
from concurrent.futures import ThreadPoolExecutor
from contextlib import closing
import hashlib
import io
import json
import os
from pathlib import Path, PurePosixPath
import re
import shutil
import sqlite3
import subprocess
import sys
import tempfile
import zipfile

ROOT = Path(__file__).resolve().parents[2]
QUALIFICATION = ROOT / 'docs/workspace/qualification'
OUTPUT = ROOT / 'docs/connections/schemas'
GUEST = Path(__file__).with_suffix('.php')
PILOTS = ('FL-111', 'FL-112', 'FL-113', 'FL-115', 'FL-116', 'FL-117')
NUMBERED = tuple(f'FL-{n:03d}' for n in range(1, 251))
DISABLED = ('exec,system,shell_exec,passthru,popen,proc_open,pcntl_exec,dl,mail,'
            'fsockopen,pfsockopen,stream_socket_client,stream_socket_server,socket_create,'
            'curl_init,curl_exec,curl_multi_init,curl_multi_exec')


class Blocked(Exception):
    """Safe bounded reason. Do not echo guest output."""


def require(value, reason):
    if not value:
        raise Blocked(reason)


def load(path):
    return json.loads(path.read_bytes())


def digest(data):
    return hashlib.sha256(data).hexdigest()


def save(path, data):
    path.parent.mkdir(parents=True, exist_ok=True)
    temp = path.with_suffix('.tmp')
    temp.write_bytes((json.dumps(data, ensure_ascii=False, separators=(',', ':')) + '\n').encode())
    temp.replace(path)


def fingerprint(files):
    # Same sorted JSON and slash escaping as the host's reviewed backend hashes.
    text = {key: data.decode('utf-8') for key, data in files.items() if key.startswith('backend/')}
    return digest(json.dumps(text, sort_keys=True, separators=(',', ':')).replace('/', '\\/').encode())


def trusted_revisions(kind):
    rows = load(QUALIFICATION / kind / 'matrix.json')['rows']
    return {row['slug']: row for row in rows if row['outcome'] == 'passed'}


def verified_archive(pack, code, meta, expected):
    slug = meta['slug']
    require(re.fullmatch(code.lower() + r'-[a-z0-9-]+', slug) and
            meta['id'] == slug and meta['catalogueId'] == code, 'pack identity mismatch')
    require(meta['softnArchive'] == slug + '.softn', 'archive name mismatch')
    archive = pack / meta['softnArchive']
    require(archive.stat().st_size <= 5_000_000, 'oversize archive')
    raw = archive.read_bytes()
    sha = digest(raw)
    require(expected and sha == meta['softnArchiveSha256'] ==
            expected.get('sha256', expected.get('archive_sha256')), 'unreviewed or modified archive')
    require(meta['version'] == expected['version'], 'unreviewed version')
    with zipfile.ZipFile(io.BytesIO(raw)) as z:
        names = [i.filename for i in z.infolist() if not i.is_dir()]
        require(len(names) == len(set(n.casefold() for n in names)) and len(names) <= 256 and
                sum(i.file_size for i in z.infolist()) < 8_000_000, 'ambiguous or oversize archive')
        for name in names:
            require(re.fullmatch(r'[A-Za-z0-9_./ -]+', name) and
                    not PurePosixPath(name).is_absolute() and
                    all(c.rstrip(' .') == c and c != '' for c in name.split('/')), 'unsafe archive path')
        files = {name: z.read(name) for name in names}
    manifest = json.loads(files['manifest.json'])
    require(manifest.get('id', slug) == slug and manifest['version'] == meta['version'],
            'manifest identity mismatch')
    require(manifest['backend']['entry'] == 'backend/index.php' and
            manifest['backend']['runtime'] == 'php' and len(manifest['databases']) == 1,
            'unrecognised runtime')
    db = manifest['databases'][0]
    require(db.get('engine', 'sqlite') == 'sqlite' and db.get('file', db.get('path')) == 'db/app.db'
            and db['seedSql'] == 'backend/schema.sql', 'unexpected database')
    require([m['version'] for m in db['migrations']] == list(range(2, db['schemaVersion'] + 1)),
            'migration gap')
    return files, manifest, sha


def boot(files, scratch):
    # Pass only the minimum local process environment. PHP filesystem access is
    # restricted to scratch. Digest validation above is required before execution.
    db = scratch / 'db/app.db'
    db.parent.mkdir()
    for name, content in files.items():
        if name.startswith('backend/'):
            path = scratch / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(content)
    shutil.copy2(GUEST, scratch / 'probe.php')
    env = {k: os.environ[k] for k in ('PATH', 'SystemRoot', 'WINDIR') if k in os.environ}
    env.update(SOFTN_DB_PATH=str(db), TEMP=str(scratch), TMP=str(scratch), TMPDIR=str(scratch),
               XDEBUG_MODE='off')
    result = subprocess.run(['php', '-d', 'open_basedir=' + str(scratch),
                             '-d', 'allow_url_fopen=0', '-d', 'display_errors=0',
                             '-d', 'disable_functions=' + DISABLED, 'probe.php'],
                            cwd=scratch, env=env, capture_output=True, timeout=30)
    if result.returncode:
        reasons = ('health', 'router', 'handler', 'path', 'duplicate', 'scratch')
        raise Blocked(next(('PHP ' + r for r in reasons if result.stderr.endswith(r.encode())),
                           'PHP bootstrap failed'))
    routes = json.loads(result.stdout)
    require(routes and db.is_file(), 'no routes or database')
    return db, routes


def schema(database, version):
    """Open the persisted result on a second connection without loading any records."""
    with closing(sqlite3.connect(database.as_uri() + '?mode=ro', uri=True)) as con:
        con.execute('PRAGMA query_only = ON')
        require(con.execute('PRAGMA user_version').fetchone()[0] == version, 'schema version drift')
        require(con.execute('PRAGMA integrity_check').fetchall() == [('ok',)] and
                not con.execute('PRAGMA foreign_key_check').fetchone(), 'database integrity check failed')
        tables = {}
        ddl = con.execute("SELECT name, sql FROM sqlite_master WHERE type='table' "
                          "AND name NOT LIKE 'sqlite_%' ORDER BY name").fetchall()
        for table, definition in ddl:
            fields = con.execute('SELECT name,type,"notnull",pk FROM pragma_table_info(?) ORDER BY cid',
                                 (table,)).fetchall()
            checks = {}
            for match in re.finditer(r'''\bCHECK\s*\(\s*["'[]?(\w+)["'\]]?\s+IN\s*\(([^()]*)\)\s*\)''',
                                     definition, re.I):
                column, values = match.groups()
                if re.fullmatch(r'''[\w'"., -]+''', values):
                    checks[column] = [s.strip().strip('\'"') for s in values.split(',')]
            refs = con.execute('SELECT "from","table","to" FROM pragma_foreign_key_list(?) '
                               'ORDER BY id,seq', (table,)).fetchall()
            unique = []
            for (name,) in con.execute('SELECT name FROM pragma_index_list(?) WHERE "unique"=1 '
                                       "AND partial=0 AND origin!='pk' ORDER BY name", (table,)):
                fields_in_index = [r[0] for r in con.execute(
                    "SELECT name FROM pragma_index_info(?) ORDER BY seqno", (name,))]
                if all(fields_in_index):
                    unique.append(fields_in_index)
            tables[table] = {
                'columns': {c: t for c, t, _, _ in fields},
                'not_null': [c for c, _, n, _ in fields if n],
                'primary_key': [c for c, _, _, k in sorted(fields, key=lambda f: f[3]) if k],
                'unique_keys': unique, 'foreign_keys': refs, 'check_in': checks,
                'ddl_sha256': digest(definition.encode()),
            }
        return tables


def binding_check(install, meta, tables):
    require(install['packMeta']['id'] == meta['slug'] and
            install['packMeta']['version'] == meta['version'], 'install metadata mismatch')
    bound = []
    for form in install['forms']:
        binding = form['settings']['nativeTableBinding']
        name = binding['table']
        require(name in tables and binding['appId'] == '@packApp:' + meta['softnPackAppId'],
                'invalid reporting table')
        require(binding['primaryKey'] == tables[name]['primary_key'], 'reporting key mismatch')
        columns = set(binding['columns'].values())
        columns.update(binding[k] for k in ('createdAtColumn', 'statusColumn') if binding.get(k))
        require(columns <= set(tables[name]['columns']), 'unknown reporting column')
        bound.append(name)
    require(sorted(bound) == sorted(meta['tables']), 'reporting table count mismatch')


def inspect(code, projects, pins, profiles, briefs, pilot=False, stage=None, output=OUTPUT):
    row = dict(status='blocked', reason=None, version=None, slug=None, archive_sha256=None,
               backend_sha256=None, source_sha256=None, schema_version=None,
               tables={}, operations=[], evidence=None)
    try:
        project = projects / code
        pack = project / 'pack'
        if not (pack / 'pack.json').is_file():
            row.update(status='unavailable', reason='no pack.json')
            return row
        meta = load(pack / 'pack.json')
        slug = meta['slug']
        row.update(slug=slug, version=meta['version'])
        if pilot:
            # The prior pilot report pins the compiled digest. Compare every
            # executable byte to that archive before running the source copy.
            expected = dict(sha256=meta['softnArchiveSha256'], version=meta['version'])
        else:
            expected = pins['source'].get(slug)
        files, manifest, sha = verified_archive(pack, code, meta, expected)
        row['archive_sha256'] = sha
        install = load(pack / 'install.json')
        install_sha = digest((pack / 'install.json').read_bytes())
        if not pilot:
            require(install_sha == pins['source'][slug]['installSha256'], 'install digest drift')
        row['backend_sha256'] = fingerprint(files)
        require(slug in profiles and code in briefs, 'missing profile or original brief')
        design = pins['design'][code]
        require(design['id'] == code and design['slug'] == slug and
                design['brief_tables'] == briefs[code]['sqlite_tables'] and
                design['original_rule'] == briefs[code]['acceptance_test'], 'design identity or rule drift')
        require(all((project / 'source' / path).read_bytes() == blob for path, blob in files.items()),
                'editable source does not match archive')
        row['source_sha256'] = digest(json.dumps({name: digest(data) for name, data in files.items()},
                                                sort_keys=True, separators=(',', ':')).encode())
        if stage:
            copy = stage / code / 'pack'
            compiled, compiled_manifest, archive_hash = verified_archive(
                copy, code, load(copy / 'pack.json'), pins['staged'].get(slug))
            require(fingerprint(compiled) == row['backend_sha256'] and
                    compiled_manifest['databases'] == manifest['databases'], 'staged backend drift')
            require(load(copy / 'install.json') == install, 'staged reporting definition drift')
            row['staged_archive_sha256'] = archive_hash
        if pilot:
            # A private rebuild must retain the same manifest database contract.
            pilot_pack = projects.parent / 'staged' / code / 'pack'
            pilot_meta = load(pilot_pack / 'pack.json')
            compiled, cm, archive_hash = verified_archive(pilot_pack, code, pilot_meta, pins['pilot'].get(slug))
            require(fingerprint(compiled) == row['backend_sha256'] == pins['reviewed'][slug] and
                    cm['databases'] == manifest['databases'], 'pilot backend drift')
            require(load(pilot_pack / 'install.json') == install, 'pilot reporting definition drift')
            row['archive_sha256'] = archive_hash
            files = compiled
        db = manifest['databases'][0]
        row['schema_version'] = db['schemaVersion']
        with tempfile.TemporaryDirectory(prefix='fl-probe-') as temp:
            database, handlers = boot(files, Path(temp).resolve())
            tables = schema(database, db['schemaVersion'])
        binding_check(install, meta, tables)
        row['tables'] = {t: list(columns['columns']) for t, columns in tables.items()}
        row['operations'] = list(handlers)
        row['legacy_manifest_id'] = 'id' not in manifest
        brief = briefs[code]
        row['missing_brief_tables'] = sorted(set(design['brief_tables']) - set(tables))
        row['status'] = 'verified'
        rel = ('pilot/' if pilot else '') + code + '.json'
        row['evidence'] = 'docs/connections/schemas/' + rel
        detail = {k: v for k, v in row.items() if k not in ('tables', 'operations', 'evidence')}
        sql = [db['seedSql']] + [m['file'] for m in db['migrations']]
        detail.update(code=code, original_slug=brief['slug'], original_rule=design['original_rule'],
                      original_tables=design['brief_tables'], metadata_tables=meta['tables'],
                      install_sha256=install_sha, manifest_id=manifest.get('id'),
                      sql={name: digest(files[name]) for name in sql},
                      route_handlers=handlers, tables=tables,
                      install_roles={app['packAppId']: [r['name'] for r in app.get('roles', [])]
                                     for app in install['apps']})
        save(output / rel, detail)
    except Blocked as err:
        row['reason'] = str(err)
    except (OSError, KeyError, ValueError, TypeError, zipfile.BadZipFile, sqlite3.Error,
            subprocess.TimeoutExpired) as err:
        row['reason'] = 'inspection failed (' + type(err).__name__ + ')'
    return row


def report(rows, roster, brief_digest, profile_digest, design_digest):
    grouped = Counter(row['status'] for row in rows.values())
    summary = {status: grouped[status] for status in ['verified', 'blocked', 'unavailable']}
    summary['pending'] = len(roster) - len(rows)
    summary['tables'] = sum(len(r['tables']) for r in rows.values())
    summary['operations'] = sum(len(r['operations']) for r in rows.values())
    summary['missing_brief_tables'] = sum(len(r.get('missing_brief_tables', [])) for r in rows.values())
    return dict(format_version=1, expected=len(roster), summary=summary,
                probe_sha256=digest(Path(__file__).read_bytes()), php_probe_sha256=digest(GUEST.read_bytes()),
                briefs_sha256=brief_digest, profiles_sha256=profile_digest, design_sha256=design_digest,
                apps=dict(sorted(rows.items())))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--projects', type=Path, required=True, help='approved editable FL-nnn projects')
    parser.add_argument('--briefs', type=Path, required=True, help='original briefs/catalogue.json')
    parser.add_argument('--design', type=Path, default=ROOT / 'docs/connections/design/connections.json')
    parser.add_argument('--staged', type=Path, help='optional matching read-only published tree copy')
    parser.add_argument('--pilot', type=Path, help='also check the six private 1.0.1 rebuilds')
    parser.add_argument('--out', type=Path, default=OUTPUT)
    parser.add_argument('--workers', type=int, default=3, choices=range(1, 9))
    args = parser.parse_args()
    for location in [args.projects, args.staged, args.pilot]:
        if location and args.out.resolve().is_relative_to(location.resolve()):
            parser.error('Output must be outside project and staging trees')
    if not shutil.which('php'):
        parser.error('Install the project PHP runtime first')
    briefs = {a['id']: a for a in load(args.briefs)['apps']}
    profile_path = ROOT / 'formlogic/ui/src/data/turnkeyReceptionists.json'
    profiles = load(profile_path)
    pins = {'source': trusted_revisions('source'), 'design': load(args.design)['apps']}
    if set(pins['design']) != set(NUMBERED):
        parser.error('The numbered design inventory changed')
    if args.staged:
        pins['staged'] = trusted_revisions('staged')
    if args.pilot:
        pins['pilot'] = trusted_revisions('pilot')
        pins['reviewed'] = load(ROOT / 'formlogic/backend/resources/workspace/reviewed-backends.json')
    inputs = digest(args.briefs.read_bytes()), digest(profile_path.read_bytes()), digest(args.design.read_bytes())
    passed = True
    with ThreadPoolExecutor(max_workers=args.workers) as pool:
        for pilot in ([True, False] if args.pilot else [False]):
            roster = PILOTS if pilot else PILOTS + tuple(c for c in NUMBERED if c not in PILOTS)
            projects = args.pilot / 'projects' if pilot else args.projects
            stage = None if pilot else args.staged
            out = args.out / ('pilot.json' if pilot else 'index.json')
            rows = {}

            def run(code):
                return inspect(code, projects, pins, profiles, briefs, pilot, stage, args.out)

            for code, row in zip(roster, pool.map(run, roster)):
                rows[code] = row
                if row['status'] != 'verified':
                    print(code, row['status'], row['reason'], flush=True)
                    passed = False
                if len(rows) % 10 == 0 or len(rows) == len(roster):
                    snapshot = report(rows, roster, *inputs)
                    save(out, snapshot)
                    print(out.name, len(rows), snapshot['summary'], flush=True)
    return 0 if passed else 1


if __name__ == '__main__':
    sys.exit(main())
