"""Small offline checks for the installed-pair evidence recorder."""
from pathlib import Path
import runpy
import tempfile
import unittest

runner = runpy.run_path(str(Path(__file__).with_name('verify-inbox.py')))


class Evidence(unittest.TestCase):
    def parse(self, group, ids, markers, conclusion):
        with tempfile.TemporaryDirectory() as folder:
            log = Path(folder) / 'test-only.log'
            log.write_text(''.join('Inbox proof ' + key + '\n' for key in markers) + conclusion, encoding='utf8')
            return runner['passing'](log, ids, group)

    def test_duplicate_markers_do_not_cover_another_route(self):
        with self.assertRaises(SystemExit):
            self.parse('requests', ['C001', 'C002'], ['C001', 'C001'], 'OK (2 tests, 5 assertions)')

    def test_both_outcomes_count_once_per_route(self):
        for group in runner['DOUBLE']:
            with self.subTest(group=group):
                row = self.parse(group, ['C001'], ['C001', 'C001'], 'OK (2 tests, 5 assertions)')
                self.assertEqual(['C001'], row['routes'])
                self.assertEqual(2, row['checks'])
                with self.assertRaises(SystemExit):
                    self.parse(group, ['C001'], ['C001'], 'OK (1 test, 5 assertions)')

    def test_failures_and_skips_are_never_proof(self):
        for conclusion in ('FAILURES!', 'OK, but some tests were skipped!', 'OK (1 test, 2 assertions)\nERRORS!'):
            with self.assertRaises(SystemExit):
                self.parse('lookups', ['C001'], ['C001'], conclusion)

    def test_only_one_batch_owns_each_id(self):
        config = runner['inventory']()
        ids = [k for keys, _, _ in runner['cases'](config).values() for k in keys]
        self.assertEqual(sorted(k for k, row in config.items() if row['trial']), sorted(ids))


if __name__ == '__main__':
    unittest.main()
