"""Offline evidence and failure tests. Does not require the editable projects."""
import json
from pathlib import Path
import runpy
import sqlite3
import tempfile
import unittest
import zipfile


probe = runpy.run_path(str(Path(__file__).with_name('probe-schemas.py')))
root = probe['OUTPUT']
load = probe['load']
digest = probe['digest']
blocked = probe['Blocked']


class SchemaProbeTest(unittest.TestCase):
    def test_each_numbered_pack_matches_the_requested_design(self):
        baseline = root.parent / 'design/connections.json'
        design = load(baseline)['apps']
        self.assertEqual(set(design), set(probe['NUMBERED']))
        for pilot in (False, True):
            check = load(root / ('pilot.json' if pilot else 'index.json'))
            expected = set(probe['PILOTS'] if pilot else probe['NUMBERED'])
            self.assertEqual(set(check['apps']), expected)
            self.assertEqual(check['summary']['verified'], len(expected))
            self.assertEqual(check['design_sha256'], digest(baseline.read_bytes()))
            pins = probe['trusted_revisions']('pilot' if pilot else 'source')
            for code, row in check['apps'].items():
                with self.subTest(code=code, pilot=pilot):
                    item = design[code]
                    pinned = pins[item['slug']]
                    self.assertEqual(row['status'], 'verified')
                    self.assertEqual(row['slug'], item['slug'])
                    self.assertEqual(row['archive_sha256'], pinned.get('sha256', pinned.get('archive_sha256')))
                    self.assertEqual(row['version'], pinned['version'])
                    detail = load(probe['ROOT'] / row['evidence'])
                    self.assertEqual(detail['original_rule'], item['original_rule'])
                    self.assertEqual(detail['original_tables'], item['brief_tables'])
                    self.assertEqual(row['missing_brief_tables'],
                                     sorted(set(item['brief_tables']) - set(detail['tables'])))
                    self.assertEqual(row['tables'], {t: list(v['columns']) for t, v in detail['tables'].items()})
                    self.assertTrue(set(detail['metadata_tables']) <= set(row['tables']))
                    self.assertIn('GET /api/health', row['operations'])
                    self.assertEqual(row['operations'], list(detail['route_handlers']))
                    for location, handler in detail['route_handlers'].values():
                        self.assertRegex(location, r'^backend/[^:]+\.php:[1-9][0-9]*$')
                        self.assertTrue(handler)

    def test_pilot_keeps_its_own_version_and_matches_the_host(self):
        hashes = load(probe['ROOT'] / 'formlogic/backend/resources/workspace/reviewed-backends.json')
        source = load(root / 'index.json')['apps']
        for code, pilot in load(root / 'pilot.json')['apps'].items():
            self.assertEqual(pilot['backend_sha256'], hashes[pilot['slug']])
            self.assertNotEqual(source[code]['version'], pilot['version'])
            self.assertEqual(source[code]['tables'], pilot['tables'])
            self.assertEqual(source[code]['operations'], pilot['operations'])

    def test_tampered_zip_or_name_rejected_before_boot(self):
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            target = folder / 'fl-001-example.softn'
            with zipfile.ZipFile(target, 'w') as archive:
                archive.writestr('backend/../escape', b'')
            meta = dict(slug='fl-001-example', id='fl-001-example', catalogueId='FL-001',
                        softnArchive=target.name, softnArchiveSha256=digest(target.read_bytes()), version='1')
            expected = dict(sha256=meta['softnArchiveSha256'], version='1')
            with self.assertRaisesRegex(blocked, 'archive path'):
                probe['verified_archive'](folder, 'FL-001', meta, expected)
            target.write_bytes(b'changed')
            with self.assertRaisesRegex(blocked, 'modified'):
                probe['verified_archive'](folder, 'FL-001', meta, expected)

    def test_reports_actual_schema_and_no_business_data(self):
        with tempfile.TemporaryDirectory() as tmp:
            db = Path(tmp).resolve() / 'example.db'
            connection = sqlite3.connect(db)
            connection.executescript("""
                CREATE TABLE demo(code TEXT PRIMARY KEY, status TEXT CHECK(status IN ('open','closed')));
                INSERT INTO demo VALUES('hidden-reference','closed');
                PRAGMA user_version = 2;
            """)
            connection.close()
            data = probe['schema'](db, 2)
            self.assertNotIn('hidden-reference', json.dumps(data))
            self.assertEqual(data['demo']['check_in']['status'], ['open', 'closed'])
            self.assertEqual(data['demo']['primary_key'], ['code'])
            with self.assertRaisesRegex(blocked, 'version'):
                probe['schema'](db, 3)


if __name__ == '__main__':
    unittest.main()
