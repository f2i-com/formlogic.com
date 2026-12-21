"""Reviewed host capabilities supplement, never replace, the original mapping reports."""
from ledger import ROOT, read

PHP = 'formlogic/backend/src/Services/Workspace/'
RES = 'formlogic/backend/resources/workspace/'
TEST = 'formlogic/backend/tests/Integration/'
UI = 'formlogic/ui/src/components/apps/'
PICKERS = RES+'request-pickers.v1.json'
HOST = [
    PHP+f+'.php' for f in ['WorkspaceService','MiningContract','MiningAdapter','ConnectionScope',
        'BusinessDirectory','WorkspaceLifecycle','Delivery','RequestCatalogue']
]+[
    PICKERS,'scripts/connections/workspace-manifests.php',UI+'workspaceManifests.generated.ts',
    UI+'SoftnOverview.tsx','formlogic/ui/src/components/studio/NativeAppView.tsx',
    UI+'WorkspaceConnections.tsx',UI+'workspaceModel.ts',
]
INBOX = [
    PHP+'RequestInbox.php',PHP+'RequestBindings.php',TEST+'RequestWizardChecks.php',
    PHP+'ReviewedReader.php',UI+'WorkspaceConnections.test.tsx',UI+'BusinessConnections.tsx',
]
REBUILD = [
    'scripts/connections/stage-rebuild.py','scripts/connections/rebuild/003_workspace_assessments.sql',
    'scripts/connections/rebuild/WorkspaceAssessment.php','scripts/connections/rebuild/FaultCodes.tsx',RES+'assessment.v1.json',
    PHP+'AssessmentTransfer.php',PHP+'RebuildOperation.php',PHP+'ShiftAssessment.php',
    TEST+'RebuildOperationTest.php',UI+'RebuildApproval.tsx',UI+'RebuildApproval.test.tsx',
]
ROAD = [
    PHP+'RoadDelivery.php',PHP+'RoadRequest.php',PHP+'ShiftAssessment.php',PHP+'OperationalLookup.php',
    TEST+'RoadRequestTest.php',UI+'RoadRequestReview.tsx',UI+'RoadRequestReview.test.tsx','docs/connections/road.md',
]
TICKETS = [
    PHP+'TicketRequest.php',PHP+'TicketDelivery.php',TEST+'TicketDeliveryTest.php',
    UI+'TicketDecision.tsx',UI+'TicketDecision.test.tsx','docs/connections/tickets.md',
]
# This allowlist is intentionally independent from the host resource.
REQUESTS = set("""
    C023 C032 C039 C040 C042 C047 C053 C058 C059 C061 C063 C076 C085 C099 C102 C105 C108 C117 C120 C148 C175 C177
    C203 C223 C228 C239 C243 C244 C246 C247 C248 C250 C251 C254 C256 C257 C258 C261 C265 C268 C280 C304 C308 C313 C314 C317 C333 C334 C337 C339 C340 C344 C346 C367 C421 C428
""".split())


def record(rid, row, current, files):
    """Local eligibility is limited to the explicitly tested effect. Approval is still per installation."""
    def mark(capability, evidence, test, command, limits, *, approve=False):
        if current['wave'] >= 4 or row['stage'] not in ('eligible','pack-tested'):
            raise ValueError('Invalid installed operation '+rid)
        row['runtime']=capability
        row['command']=command
        row['tests']=list(dict.fromkeys([test]+row['tests']))
        row['evidence']=list(dict.fromkeys(row['evidence']+evidence))
        files.extend(HOST+evidence)
        if approve:
            row.update(stage='eligible',approval='Reviewed for local testing of this exact installed effect with explicit owner consent.',
                       scope_note=limits,limitations='')
        else:
            row['limitations']=limits

    if rid in REQUESTS:
        p=read(ROOT/PICKERS)['routes'][rid]
        if current['policies']!=['standard'] or current['mode']!='Propose' or any(
                p[key]!=current[key] for key in ('source','destination')):
            raise ValueError('Request contract drift '+rid)
        row['grants']=['read','propose','review','accept','reject']
        if isinstance(row['transforms'], str):
            row['transforms'] += ' Source references are scoped to the pair, purpose, site and approved revision.'
        for key in row['paths']:
            if isinstance(row['transforms'],dict) and key.endswith('_ref') and key!=p['local']:
                row['transforms'][key]='Pair, purpose, site, expiry and grant revision scoped opaque reference.'
        detail=row['limitations'] if p['reader'] in ('MaterialsEvidence','ChecklistReader','MediaReader','OperationsReview') else ''
        limits='Owner review only. No native destination action. '+detail
        evidence=INBOX+[PHP+p['reader']+'.php']
        if rid in ('C175','C346'):
            evidence.append(PHP+'MaterialMapping.php')
            limits=limits.replace(' Host activation and an authorised native action remain outstanding.','')
        if p['reader']=='MediaReader':
            evidence+=[PHP+'MediaPicker.php',PHP+'MediaQueries.php',TEST+'MediaRoutesTest.php','docs/connections/media.md']
        if p['reader']=='OperationsReview':
            evidence.append('docs/connections/operations-wizard.md')
            if rid in ('C117','C120'):
                evidence.extend([PHP+'OperationsReader.php',TEST+'OperationsReaderTest.php'])
            else:
                evidence.append(TEST+'FinanceEvidenceTest.php')
            limits=limits.replace(' Requires host proposal queue.','').replace(
                ' Requires approved portion mapping and a host proposal queue.',
                ' One owner-confirmed roll per portion on an existing standing order at the confirmed sitting time.')
        if p['reader']=='SupportReader':
            evidence.append(PHP+'SupportSources.php')
        if rid=='C099':
            limits+='Explicit passenger count confirmed against a currently available matching sailing. No seats held.'
        if rid=='C314':
            limits+='Whole units only, with room and local product confirmed. No procurement.'
        if rid in ('C058','C061'):
            limits+=row['limitations']
        if rid=='C053':
            evidence+=['formlogic/ui/scripts/workspace-ui/connected.mjs']
            row['tests'].append('Signed-in Chromium on both full-screen app pages, including 390px recipient review')
        mark('review',evidence,'RequestWizardChecks::wizardChecks#'+rid,
             'Owner selects one eligible record, previews permitted fields and sends for acceptance or rejection. Source can read the decision.',
             limits.strip())
        if rid in ('C239','C246','C250'):
            spec=read(ROOT/'docs/connections/hall-sessions.json')[rid]
            row['grants']=spec['grants']
            mark('native',spec['evidence']+['docs/connections/hall-sessions.json','docs/connections/guest-text.md'],
                 'AvSessionTest::testOwnerChecklist#'+rid,spec['command'],spec['limitations'],approve=True)
        if rid in ('C102','C223','C333'):
            row['grants'].append('hall_book')
            mark('native',[PHP+'HallSession.php',PHP+'HallSessionReview.php',TEST+'HallSessionTest.php',
                 UI+'HallSessionReview.tsx',UI+'HallSessionReview.test.tsx','docs/connections/hall-sessions.md',
                 'docs/connections/hall-sessions.json','docs/connections/guest-text.md'],
                 'HallSessionTest','Optional POST /api/sessions after acceptance and explicit local group and title approval.',
                 'FL-188 1.1.0. Single active space, no closure or overlap. ASCII title only. No group creation, payment or key handover.',approve=True)
    elif rid in ('C312','C385'):
        row['grants']=['read','propose','review','accept','reject']
        mark('review',INBOX+[PHP+'ServiceReminder.php',PHP+'RenewalReader.php',TEST+'ServiceReminderTest.php',
            UI+'ServiceDue.tsx',UI+'ServiceDue.test.tsx','docs/connections/service-reminders.md'],
            'ServiceReminderTest','Live next-service reminder after explicit unit or tank and agreement confirmation.',
            'Visible only while the source and agreement remain current. FL-246 has no internal-only reminder action. No customer notice or renewal.')
    elif rid in ('C156','C157'):
        if rid=='C156':
            row['paths'].update(component_ref='local components.id with exact removed fitment',
                                fault_code='optional local workspace_fault_codes.code')
            row['transforms'].update(component_ref='Receiver selection and current fitment revision',
                                     fault_code='Active configured code or explicit omission')
            row['installed_pair']['destination']='1.0.2'
            row['grants'].append('assess')
            mark('native',REBUILD,'RebuildOperationTest',
                 'One internal component assessment on the selected removed core across handovers.',
                 'Private FL-113 1.0.2 only. Owner chooses a removed core from the exact machine. No replacement, costing, plant release or safety closure.',approve=True)
        else:
            row['paths']['completion_at']='workspace_rebuild_completions.recorded_at'
            row['transforms']['completion_at']='Optional recorded UTC completion on the native assessed rebuild only.'
            row['installed_pair']['source']='1.0.2'
            mark('return',REBUILD,'RebuildOperationTest',
                 'Review recorded completion against the still-open original action and matched native assessment receipt.',
                 'Separate reverse grant. No safety closure or automatic edits to the shift. A date alone cannot supply a completion time.',approve=True)
    elif rid=='C159':
        row['grants'].append('issue_road')
        mark('native',ROAD,'RoadRequestTest',
             'Owner requests a road inspection with the selected section, category, severity and chainage via POST /api/requests.',
             'Omit priority_code. Local severity is explicit. No road grading, safety clearance or closure.',approve=True)
    elif rid=='C160':
        files.extend(ROAD)
        row['tests'].append('RoadRequestTest')
    elif rid in ('C161','C162'):
        mark('native',[PHP+'StockTransfer.php',TEST+'MiningWorkspaceTest.php'],
             'MiningWorkspaceTest::testReopenedPeriodAndLostReceiptsAcrossPauseAndVoid',
             row['command'],'Exact FL-112 and FL-115 1.0.1 pairing only. '+row['limitations'],approve=True)
    elif rid in ('C136','C137'):
        row['grants']=['read','lookup']
        mark('lookup',[PHP+'FactoryLookup.php',PHP+'FactoryReader.php',TEST+'FactoryRoutesTest.php'],
             'FactoryRoutesTest::liveLookup#'+rid,
             'Destination-only lookup of the checked production approval.' if rid=='C137' else
             'Destination-only lookup of one shipped line and its single input lot, in source units.',
             'Independent owner confirmation required. No claim or approval is created. '+row['limitations'],approve=True)
    elif rid=='C062':
        row['grants']=['read','lookup','handoff']
        mark('lookup',[PHP+'RouteCards.php',PHP+'DispatchReader.php',TEST+'GateArrivalTest.php','docs/connections/gate.md'],
             'GateArrivalTest::testC062OutboundArrivalIsScopedToOneDeparture',
             'Check the recorded arrival of one approved outbound gate booking against an active same-day departure.',
             'Manual owner match at one depot. No dock update, routing or dispatch authority.',approve=True)
    elif rid=='C041':
        mark('lookup',[],'AuthorityLookupTest',row['command'],row['limitations'])
    elif rid=='C004':
        mark('native',[],'HireConnectionsTest',row['command'],row['limitations'],approve=True)
    elif rid in ('C005','C089'):
        mark('review',[], 'HireConnectionsTest' if rid=='C005' else 'RouteCardsTest',row['command'],row['limitations'])
    elif rid in ('C270','C271','C300'):
        narrow={
            'C270':'No request text, URLs or attachments.',
            'C271':'No incident number as a classification or serial number.',
            'C300':'Explicit equipment classification only. Omit device_ref. No device inference.',
        }[rid]
        row['grants']=['read','propose','review','accept','reject','apply']
        mark('native',TICKETS,'TicketDeliveryTest::testInstalledTriage#'+rid,
             'Create one internal FL-211 support ticket after release, approval and native client revalidation.',
             narrow+' Same owner, local client and contact. No time entries, billing or source edits.',approve=True)
    if row['stage']=='eligible' and current['mode']=='Lookup':
        row['runtime']='lookup'
        files.extend(HOST)
