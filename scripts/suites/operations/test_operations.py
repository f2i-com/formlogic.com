"""Fast, offline guards for the qualification report and pilot configuration."""
import copy
import unittest

from collect import verify as guests, OUT as GUESTS
from profile import profile
from proof import evidence
from qualify import read, DOC


class GuardTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.data=read(DOC/'operational-matrix.json')

    def test_gates_per_selection(self):
        projections={}
        for selection, preset in self.data['selections'].items():
            off=profile(self.data,'production',selection,[])
            self.assertTrue(all(line.endswith(('=paused','=0')) for line in off.splitlines() if not line.startswith('#')))
            for route in preset['routes']:
                gates=set(self.data['connections'][route]['flags'])
                enabled=gates | set(self.data['selectionGates'])
                text=profile(self.data,'staging',selection,[route])
                values={line.split('=')[0] for line in text.splitlines() if line.endswith('=1')}
                self.assertEqual(enabled-{'WORKSPACE_CONNECTION_EPOCH','SUITES_HANDOFF_KEY'},values)
                self.assertNotIn('SUITES_X002_TRIAL=1',text)
                self.assertIn('SUITES_ROLLOUT=paused',text)
                for secret in ('WORKSPACE_CONNECTION_EPOCH','SUITES_HANDOFF_KEY'):
                    self.assertNotIn(secret+'=',text)
                    self.assertEqual(secret in enabled,secret+' required' in text)
                if self.data['connections'][route]['operation']=='read only':
                    self.assertTrue(values.isdisjoint({'WORKSPACE_WRITE','WORKSPACE_EVENTS'}))
                projections[selection,route]=values
        self.assertEqual(479,len(projections))
        self.assertNotIn('WORKSPACE_WRITE',projections['S16','C209'])
        self.assertNotIn('WORKSPACE_WRITE',projections['S24','C442'])
        self.assertIn('WORKSPACE_WRITE',projections['S12','C157'])

    def test_refuse_scope_creep(self):
        for env,key,ids in [('test','S16',['C001']),('test','S16',['X002']),('production','S12',['C157']),
                            ('staging','S16',['C209','C209']),('development','all',[])]:
            with self.assertRaises(ValueError):
                profile(self.data,env,key,ids)

    def test_missing_or_substituted_results(self):
        for mutation in ('remove','version','done','writes','engine'):
            report=read(GUESTS)
            first=report['runs']['S16'][0]
            if mutation=='remove':
                report['runs'].pop('S12')
            elif mutation=='engine':
                report['inputs']['runtime']['wasm/container/zipp-php.wasm']='tampered'
            else:
                first[mutation]=False
            with self.assertRaises(ValueError):
                guests(report,self.data['release'])

    def test_receipts_do_not_imply_transactions(self):
        self.assertEqual('review completion evidence, no closure',self.data['connections']['C157']['operation'])
        self.assertEqual('review request only',self.data['connections']['C168']['operation'])
        self.assertEqual('read only',self.data['connections']['C442']['operation'])
        for row in self.data['connections'].values():
            self.assertFalse(row['enabledByInstall'])
            self.assertFalse(row['verification']['businessSignoff'])
            self.assertTrue(row['mapping']['fields'])
        self.assertFalse(any(u['businessSignoff'] for u in self.data['usages']))

    def test_refuse_downgrade(self):
        wrong=copy.deepcopy(self.data)
        wrong['pins']=read(DOC/'site-14.json')['packagePins']
        self.assertNotEqual(wrong['pins'],self.data['pins'])
        with self.assertRaises(ValueError):
            evidence(wrong,read(DOC/'operational-installations.json')['inputs'],
                     read(DOC/'inbox.json')['routes'],read(DOC/'release-37.json')['routes'])


if __name__=='__main__':
    unittest.main()
