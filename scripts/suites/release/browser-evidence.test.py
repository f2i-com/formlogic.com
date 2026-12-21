"""Negative guards for the combined browser report. No application evidence is generated."""
import importlib.util
from pathlib import Path
import tempfile
import unittest

spec = importlib.util.spec_from_file_location('evidence', Path(__file__).with_name('browser-evidence.py'))
evidence = importlib.util.module_from_spec(spec)
spec.loader.exec_module(evidence)


class BrowserProofTest(unittest.TestCase):
    def test_wizard_return_does_not_establish_review(self):
        for code in evidence.EVIDENCE:
            with self.subTest(code=code):
                receipt = {'route': code, 'owner': 'granted', 'recipient': 'standard-wizard',
                           'history': 'reopened', 'revoked': False, 'viewports': [390, 1440]}
                with self.assertRaises(RuntimeError):
                    evidence.validate(receipt)
                mapping = {'fields': evidence.PROJECTIONS[code], 'beforeSend': 'withheld', 'sender': 'denied',
                           'decision': 'reviewed', 'persisted': True, 'operation': 'independent review only'}
                self.assertEqual(['owner', 'mapping', 'recipient'], evidence.validate(dict(receipt, mapping=mapping)))
                for key, value in [('fields', []), ('fields', ['secret']), ('sender', 'approved'), ('persisted', False),
                                   ('operation', 'paid'), ('decision', 'unsent'), ('beforeSend', 'disclosed')]:
                    with self.subTest(key=key), self.assertRaises(RuntimeError):
                        evidence.validate(dict(receipt, mapping={**mapping, key: value}))

    def test_lookup_is_not_a_decision(self):
        with self.assertRaises(RuntimeError):
            evidence.validate({'route': 'C442', 'owner': 'sent', 'recipient': 'reviewed',
                               'history': 'reopened', 'revoked': False, 'viewports': [390, 1440]})

    def test_stock_and_reversal_must_be_distinct(self):
        with self.assertRaises(RuntimeError):
            evidence.validate({'route': 'C162', 'operation': 'stock transfer', 'netKg': 10000, 'viewports': [390, 1440]})

    def test_missing_or_changed_guest_runtime_is_rejected(self):
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            with self.assertRaises(RuntimeError):
                evidence.engine_batch([folder], {'php': 'before'})
            (folder / 'engine.json').write_text('{"php":"before"}', encoding='utf8')
            evidence.engine_batch([folder], {'php': 'before'})
            with self.assertRaises(RuntimeError):
                evidence.engine_batch([folder], {'php': 'after'})

    def test_wrong_viewport_is_rejected(self):
        with self.assertRaises(RuntimeError):
            evidence.validate({'route': 'C158', 'operation': 'scoped lookup', 'fields': ['asset_ref'], 'viewports': [1440]})
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            (folder / 'C158-recipient-mobile.png').write_bytes(b'x' * 2000)
            with self.assertRaises(RuntimeError):
                evidence.capture(folder, 'C158', ['recipient'])


if __name__ == '__main__':
    unittest.main()
