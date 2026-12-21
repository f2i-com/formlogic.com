"""Offline invariants. No installed applications, database or network required."""
from copy import deepcopy
from pathlib import Path
from tempfile import TemporaryDirectory
import unittest

import assessment
import explorer
import ledger
import recheck


class TestLedger(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.design=ledger.read(ledger.DESIGN/'connections.json')
        cls.routes={r['id']:r for r in cls.design['connections']}
        cls.entries={r['id']:r for r in ledger.read(ledger.BASE/'ledger.json')['connections']}
        cls.evidence=ledger.read(ledger.REVIEW/'mining.json')
        cls.guards=ledger.read(ledger.BASE/'policy-evidence.json')['routes']
        cls.schemas=ledger.read(ledger.BASE/'schemas/index.json')['apps']

    def test_unreviewed_routes_cannot_be_activated(self):
        self.assertEqual(450,len(self.entries))
        self.assertEqual(set(self.entries),set(self.guards))
        pairs=ledger.read(ledger.BASE/'assessment.json')
        regression=ledger.read(ledger.BASE/'regression.json')['apps']
        self.assertEqual(set(pairs),set(self.entries))
        for key,row in self.entries.items():
            self.assertFalse(row['enabled'])
            self.assertEqual(self.routes[key]['fields'],row['fields'])
            self.assertEqual(set(row['fields']),set(pairs[key]['fields']))
            self.assertEqual('brief-only',row['history'][0])
            self.assertEqual(row['stage'],row['history'][-1])
            self.assertEqual(row['eligible'],row['stage']=='eligible')
            if row['eligible']:
                self.assertTrue(row['installed_pair'])
                self.assertTrue(row['tests'])
                self.assertFalse(row['reason'])
            for side in ('source','destination'):
                evidence=row[side+'_evidence']
                self.assertEqual(regression[row[side]]['rule'],evidence['original_rule'])
                self.assertEqual(regression[row[side]]['result'],'passed')
                if row['stage']=='brief-only':
                    self.assertFalse(row['command'])
                    self.assertFalse(row['paths'])

    def test_reported_pairs_are_replayable_and_stages_do_not_imply_access(self):
        rows=list(self.entries.values())
        recorded=[row for row in rows if row['stage']!='brief-only']
        suites=recheck.suites(recorded)
        self.assertEqual({'projects','pilot','hire','road','rebuild'},set(suites))
        self.assertIn('tests/Integration/RebuildOperationTest.php',suites['rebuild'])
        self.assertIn('tests/Integration/RoadRequestTest.php',suites['road'])
        self.assertEqual(['tests/Integration/MiningWorkspaceTest.php'],suites['pilot'])
        self.assertIn('tests/Integration/HireConnectionsTest.php',suites['hire'])
        for row in recorded:
            self.assertTrue(row['checkpoint'])
            self.assertTrue(row['installed_pair'],row['id'])
            self.assertEqual({'source','destination'},set(row['installed_pair']))
            if row['stage']=='schema-verified':
                self.assertFalse(row['eligible'])
                self.assertTrue(row['reason'])
            if row['eligible']:
                self.assertEqual('passed',row['policy_fixture']['projection'])
        for group in ledger.read(ledger.BASE/'coverage.json')['coverage'].values():
            for counts in group.values():
                self.assertEqual(set(ledger.OUTCOMES),set(counts))

    def test_offline_explorer_escapes_embedded_markup(self):
        row=dict(self.entries['C153'],purpose='</script><script src="external.js"></script>')
        html=explorer.render(self.design,[row])
        self.assertNotIn(b'</script><script src=',html)
        self.assertIn(br'\u003c/script>',html)

    def test_modified_source_or_adapter_expires_review(self):
        key='C153'
        checked=self.entries[key]
        sides=[deepcopy(checked[side+'_evidence']) for side in ('source','destination')]
        def run(review):
            return ledger.checkpoint(self.routes[key],sides,self.guards[key],review)
        review=deepcopy(self.evidence[key])
        self.assertTrue(run(review)['eligible'])
        bad=deepcopy(review)
        bad['files'][next(iter(bad['files']))]='0'*64
        self.assertIn('Evidence changed',run(bad)['reason'])
        self.assertFalse(run(bad)['eligible'])
        bad=deepcopy(review)
        bad['paths']['unknown']='assets.internal_notes'
        with self.assertRaises(ValueError):
            run(bad)
        bad=deepcopy(review)
        bad['approval']=None
        with self.assertRaises(ValueError):
            run(bad)
        sides[1]['source_revision']='unrecognised'
        self.assertFalse(run(review)['eligible'])
        sides[1]['status']='unavailable'
        self.assertEqual('unavailable',run(review)['outcome'])

    def test_resume_progresses_beyond_first_review_without_enabling(self):
        approved=deepcopy(self.entries['C153'])
        tested=dict(deepcopy(self.entries['C156']),stage='pack-tested',eligible=False,outcome='blocked')
        pending=dict(tested,id='unexplored',stage='brief-only')
        denied=dict(pending,id='denied',policy_fixture={'projection':'denied'})
        self.assertEqual(['unexplored','C156'],ledger.review_queue([approved,tested,pending,denied]))
        self.assertEqual(['C156'],ledger.review_queue([approved,tested,denied]))
        self.assertEqual([],ledger.review_queue([approved,denied]))
        self.assertFalse(tested['eligible'])

    def test_approved_commands_and_review_only_are_separate(self):
        for key in ['C004','C156','C159','C161','C162','C270','C271','C300','C102','C223','C333','C239','C246','C250']:
            self.assertEqual('native',self.entries[key]['runtime'])
            self.assertTrue(self.entries[key]['eligible'])
        self.assertEqual('return',self.entries['C157']['runtime'])
        self.assertEqual('1.0.2',self.entries['C157']['installed_pair']['source'])
        for key in ['C062','C136','C137']:
            self.assertEqual('lookup',self.entries[key]['runtime'])
            self.assertNotIn('apply',self.entries[key]['grants'])
        for key in ['C005','C053','C085','C099','C148','C314','C337']:
            self.assertEqual('review',self.entries[key]['runtime'])
            self.assertFalse(self.entries[key]['eligible'])
            self.assertNotIn('apply', self.entries[key]['grants'])
        self.assertTrue(all(not r.get('runtime') for r in self.entries.values() if r['wave']==4))

    def test_every_request_picker_has_review_evidence_and_exact_pack_fingerprints(self):
        pickers=ledger.read(ledger.ROOT/'formlogic/backend/resources/workspace/request-pickers.v1.json')
        for key,plan in pickers['routes'].items():
            row=self.entries[key]
            self.assertEqual(['standard'],row['policies'],key)
            self.assertEqual('Propose',row['mode'],key)
            self.assertIn(row['runtime'],['review','native'],key)
            self.assertIn('RequestWizardChecks::wizardChecks#'+key,row['tests'],key)
            for side in ('source','destination'):
                app=row[side]
                self.assertEqual(app,plan[side],key)
                pack=pickers['apps'][app]
                schema=self.schemas[app]
                self.assertEqual(schema['slug'],pack['slug'],app)
                self.assertEqual(schema['backend_sha256'],pack['hash'],app)
                self.assertEqual(schema['schema_version'],pack['schema'],app)
                self.assertEqual(schema['version'],pack['version'],app)
                self.assertIn(pack['site'],schema['tables'][pack['settings']],app)

    def test_only_mapped_rooms_offer_second_approval(self):
        rooms=ledger.read(ledger.BASE/'hall-sessions.json')
        for key,entry in self.entries.items():
            actual=set(entry['grants']) & {'hall_book','av_book'}
            expected=set(rooms[key]['grants']) & {'hall_book','av_book'} if key in rooms else set()
            self.assertEqual(expected,actual,key)
            if actual:
                self.assertEqual(rooms[key]['installed_pair'],entry['installed_pair'],key)
                self.assertIn('accept',entry['grants'])
                self.assertIn('reject',entry['grants'])
                self.assertFalse(entry['enabled'])

    def test_failed_policy_cannot_be_promoted(self):
        row=self.entries['C153']
        sides=[row['source_evidence'],row['destination_evidence']]
        with self.assertRaises(ValueError):
            ledger.checkpoint(self.routes['C153'],sides,dict(self.guards['C153'],projection='denied'),self.evidence['C153'])

    def test_verification_never_writes_a_checkpoint(self):
        with TemporaryDirectory() as directory:
            path=Path(directory)/'preview.json'
            path.write_bytes(b'original')
            with self.assertRaises(ValueError):
                ledger.emit(path,b'replaced',True)
            self.assertEqual(b'original',path.read_bytes())

    def test_drift_between_detailed_and_indexed_schema_is_blocked(self):
        row=self.entries['C153']
        changed=dict(self.schemas)
        changed[row['source']]=dict(changed[row['source']],backend_sha256='different')
        with self.assertRaises(ValueError):
            assessment.inspect(row,self.design['field_types'],changed)


if __name__=='__main__':
    unittest.main()
