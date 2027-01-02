"""Pin a reviewed adapter report after its tests ran. Never registers or activates a route."""
import argparse
from pathlib import Path
import installed
from ledger import BASE, REVIEW, ROOT, read, emit, digest, encode

BACKEND='formlogic/backend/src/Services/Workspace/'
TEST='formlogic/backend/tests/Integration/MiningWorkspaceTest.php'
METHOD='MiningWorkspaceTest::testRegisterReferencesAtReceivingInstallations'
SHIFT='MiningWorkspaceTest::testIndependentShiftAndMachineInstallations'
MINING={
'C153':('FL-243 assets joined to locations and settings, FL-111 entries',
        'Single live non-internal asset at the configured site, exact active equipment tag on one non-void entry.',
        {'asset_ref':'assets.id','plant_code':'assets.asset_code','site_ref':'locations.site_name','location_ref':'locations.id'},
        'Live reference on the shift entry. Location is opt-in.'),
'C154':('FL-243 register and FL-113 machines','Single active mapped asset at this site and exact live machines.machine_code.',
        {'asset_ref':'assets.id','plant_code':'assets.asset_code','site_ref':'locations.site_name'},
        'Live machine reference. Free-form make_model is excluded from model_code.'),
'C155':('FL-243 register and FL-117 assets','Active exact stock identity at both sites. Non-internal, single-unit records only.',
        {'asset_ref':'assets.id','plant_code':'assets.asset_code','site_ref':'locations.site_name'},
        'Live reference on the mapped standby asset.'),
'C001':('FL-243 register and FL-001 assets','One live asset, exact sku, total_qty=1, matching configured depot and site.',
        {'asset_ref':'assets.id','location_ref':'locations.id'},
        'Fleet reference only. Owner-only serial number excluded.'),
'C158':('FL-117 shifts, assets, events and FL-111 shifts and entries',
        'Exact equipment and shift code and date. Closed intervals on non-cancelled calendar. At most 500 intervals.',
        {'asset_ref':'events.asset_id','shift_ref':'shifts.id','start_at':'events.start_at','end_at':'events.end_at'},
        'Read events for the shift. Union overlapping intervals and clip to the source calendar. No private reasons.'),
'C160':('FL-116 recorded inspections and FL-111 selected area and entry','Non-demo active road section and area, explicit manual mapping to unvoided entry.',
        {'section_ref':'inspections.section_id','inspection_ref':'inspections.id','status':'inspections.outcome'},
        'Read up to 50 recorded outcomes. Calendar dates cannot supply inspected_at. No safety clearance.'),
'C371':('FL-113 fitments joined to components and machine, mapped FL-117 assets',
        'Both fitment and component still fitted. Active machine at the same site. Exact asset code.',
        {'asset_ref':'fitments.machine_id','component_ref':'fitments.component_id'},
        'Read the first 50 fitted components. A date cannot supply installed_at. Re-preview after machine edits.'),
'C156':('FL-111 actions and FL-113 machines','Unresolved live action, exact equipment and site, committed revision.',
        {'action_ref':'actions.id','asset_ref':'local machines.id','origin_shift_ref':'actions.origin_shift_id'},
        'One component assessment review card across handovers. No automatic job, component inference or fault code.'),
'C157':('FL-113 completed rebuilds joined to last pre-rebuild fitment and FL-111 open actions',
        'Unique reviewed parent request, separate reverse grant, matching live plant, owner approval.',
        {'request_ref':'workspace_events.id','action_ref':'local actions.id','rebuild_ref':'rebuilds.id'},
        'Review card with causation reference. No safety action mutation. Date-only completion cannot supply completion_at.'),
'C159':('FL-111 actions, areas and FL-116 sections','Open action mapped by explicitly approved area and section IDs.',
        {'action_ref':'actions.id','section_ref':'local sections.id','origin_shift_ref':'actions.origin_shift_id'},
        'Road inspection review only. No grading work or priority inference.'),
}


def versions(route):
    """The releases the route was tested with. There is one reviewed release of each app."""
    return {side:route[side+'_evidence']['version'] for side in ('source','destination')}


def mining(ledger):
    group={}
    for rid,(op,predicate,paths,destination) in MINING.items():
        row=ledger[rid]
        live=row['mode']=='Lookup'
        files=[TEST,BACKEND+'WorkspaceService.php',BACKEND+'MiningAdapter.php',BACKEND+'ConnectionScope.php']
        if live:
            files.extend([BACKEND+'OperationalLookup.php',BACKEND+'AssetReference.php'])
        else:
            files.extend([BACKEND+'Delivery.php',BACKEND+'ShiftAssessment.php'])
        transformations={k:('Local crosswalk revision and receiving installation' if v.startswith('local ') else
            'Opaque reference scoped to this installation pair and link revision' if live and k.endswith('_ref') else
            'UTC offset with original UTC zone' if k.endswith('_at') else 'Exact validated value') for k,v in paths.items()}
        group[rid]=dict(stage='eligible' if live else 'pack-tested',
            approval='Reviewed local lookup subset only. Pair consent still required.' if live else None,
            owner='Business owner and site supervisor',installed_pair=versions(row),read=op,predicate=predicate,
            paths=paths,transforms=transformations,command=destination,
            grants=['read','lookup'] if live else ['read','propose','owner_review'],
            tests=[METHOD if live else SHIFT],evidence=files,
            limitations='' if live else 'Host review only. No native job, inspection or safety command granted.')
    return group


# Checked against AuthorityLookupTest and RouteCardsTest. These approvals are
# only for the exact local single-site read contracts, never deployment consent.
LOOKUPS = {
    'authority': {'C035','C071','C151','C174','C187','C210','C259','C269','C342','C432'},
    'cards': {'C321','C362'},
    'calendar': {'C028','C078','C098','C101','C184','C202','C209','C415'},
}


def pin(name,records,ledger):
    for rid,row in records.items():
        current=ledger[rid]
        if rid in LOOKUPS.get(name, set()):
            if current['mode']!='Lookup' or current['wave']>=4 or row['stage']!='pack-tested':
                raise ValueError('Invalid local lookup review')
            row['stage']='eligible'
            row['approval']='Reviewed narrow lookup only. Both owners must still confirm the exact site and mapping.'
            row['scope_note']=row['limitations'].replace('Owner-only local deployment review pending. ','').replace(
                'Requires local release review. Owner opt-in per exact mapping only.', 'Owner opt-in per exact mapping only.')
            row['limitations']=''
        row.setdefault('owner', 'Authorised business owner and destination reviewer')
        if row['stage']!='schema-verified' or row.get('installed_pair') or name in ('dispatch','field','roster','finance','session','request'):
            row['installed_pair']=versions(current)
        if not row.get('command'): row['command']=row.get('destination')
        row['fingerprint']=current['fingerprint']
        files=list(row['evidence'])+[BACKEND+k+'.php' for k in ['RouteCatalogue','RoutePolicy','FieldContract']]
        if name in ('field','session','roster','request'):
            files.extend([BACKEND+'EvidenceReview.php',BACKEND+'ReviewJournal.php',
                'formlogic/backend/tests/Integration/ReviewDecisions.php','formlogic/backend/tests/Unit/ReviewJournalTest.php'])
            if row['stage']=='pack-tested':
                row['tests'].append('ReviewDecisions::decisions (installed guests, MySQL journal)')
                row['grants']=list(dict.fromkeys(row['grants']+['accept','reject','export']))
                row['command']='Host review decision only. No native action.'
        if name=='hire': files.append(BACKEND+'HireAdapter.php')
        if name=='factory': files.append(BACKEND+'FactoryReader.php')
        if name=='authority': files.append(BACKEND+'AuthorityLookup.php')
        if name in ('mining','authority','cards'):
            files.extend('formlogic/ui/src/components/apps/'+k for k in ('WorkspaceConnections.tsx','workspaceModel.ts'))
            files.append('formlogic/backend/tests/Integration/SpecialistFixture.php' if name!='mining' else 'formlogic/ui/scripts/workspace-ui/connected.mjs')
        if name in ('mining','authority','cards','calendar'):
            files.extend(BACKEND+k+'.php' for k in ('WorkspaceService','MiningContract','MiningAdapter','ConnectionScope','BusinessDirectory','WorkspaceLifecycle'))
        if any('Reader.php' in f for f in files) and name not in ('factory','operations'):
            files.append(BACKEND+'ReviewedReader.php')
        if name!='mining': files.append('docs/connections/'+name+'.json')
        if row.get('stage')=='schema-verified' and not row.get('installed_pair'):
            row['installed_pair']=None
        installed.record(rid,row,current,files)
        row['files']={}
        for path in files:
            f=(ROOT/path).resolve()
            if not f.is_relative_to(ROOT) or not f.is_file():
                raise ValueError(f'Expected evidence file {path} for {rid}')
            row['files'][path]=digest(f)
    emit(REVIEW/(name+'.json'),encode(records),False)
    print(f'{name} checkpoint, {len(records)} records')


if __name__=='__main__':
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('reports', nargs='+', help='Reviewed report names, e.g. mining hire')
    args=parser.parse_args()
    ledger={row['id']:row for row in read(BASE/'ledger.json')['connections']}
    for name in args.reports:
        if not name.isidentifier(): parser.error('Expected report name')
        records=mining(ledger) if name=='mining' else read(BASE/(name+'.json'))
        pin(name,records,ledger)
