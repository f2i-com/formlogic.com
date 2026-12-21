"""Extract reviewed SQL, transforms and limits from the cost, quote, roster and field service adapters."""
import json
from pathlib import Path
import subprocess
from ledger import BASE, ROOT, read
from checkpoint import BACKEND

GAPS = {
    'C036': ('visits.completed_date','Access delay is not working time. Require an approved duration from the timesheet authority.'),
    'C440': ('receipts.id','Physical receipt lacks an approved line expense. Require a reconciled supplier invoice.'),
    'C034': ('selections.room_id','Net area is a REAL value on a selection. Require exact versioned measurements and an approved finish vocabulary.'),
    'C038': ('estimates.id','Run lengths are mutable. Require a length snapshot belonging to the exact accepted estimate.'),
    'C127': ('options.build_id','Build approval does not attest one option version. Require an immutable approved option list.'),
    'C380': ('proposals.id','No approved currency on the proposal or settings. Do not substitute the deposit for a quote total.'),
    'C030': ('rounds.id','Next visit date and estimated duration give no published start time. Require a dated appointment.'),
    'C215': ('reviews.staff_id','Date-only validity cannot provide valid_until. Obtain an approved eligibility code and expiry from the competency owner.'),
    'C318': ('assignments.id','Due date provides neither due instant nor duration. Require an appointed repair slot.'),
    'C325': ('runs.id','The run date and stop counts do not establish planned start and duration. Use the schedule owner.'),
    'C329': ('lifts.id','A lift time alone cannot establish the end of the operator booking. Require a crane booking interval.'),
    'C366': ('bookings.machine_id','Calendar day boundaries cannot stand in for shift start and end. Use the approved machine schedule.'),
    'C374': ('cleaning.room_id','Cleaning deadline alone cannot establish start and duration. Require an explicit turnaround appointment.'),
    'C379': ('visits.site_id','Visit dates and recorded work hours cannot prove an approved crew schedule. Require a dispatch window.'),
    'C382': ('turnovers.enclosure_id','Completed sanitation evidence has no planned start or duration. Require a scheduled task.'),
    'C387': ('assignments.trip_id','Morning or afternoon labels have no precise bounds. Require explicit departure and return times.'),
    'C438': ('assignments.assigned_at','An assignment timestamp is not a planned start or service duration. Require dated queue coverage.'),
}

FIELD_GAPS = {
    'C006': ('gear_ref', 'handovers.kit_id', 'A kit handover does not establish item custody or a precise return time. Require an approved item schedule.'),
    'C008': ('garment_ref', 'cleaning_runs.garment_id', 'due_ready_date lacks a due instant. Obtain a dated cleaning slot and approved service code.'),
    'C010': ('trailer_ref', 'transfers.trailer_id', 'scheduled_date lacks capacity start and end. Request the actual depot slot.'),
    'C011': ('move_ref', 'moves.id', 'A move date cannot establish the depot, trailer class or hire window. Use an explicit fleet request.'),
    'C012': ('site_ref', 'visits.site_id', 'No contracted waste service code on a visit. Require an authorised service selection.'),
    'C013': ('site_ref', 'dispatches.site_id', 'A docket total cannot identify each component. Restrict the handoff to an opaque consignment and resolve the manifest locally.'),
    'C017': ('cabin_ref', 'relocations.cabin_id', 'Origin and destination labels cannot serve as location grants. Require separate local location bindings.'),
    'C025': ('board_ref', 'revisions.board_id', 'created_at does not establish issuance. Require an issued board revision with an issue timestamp.'),
    'C027': ('site_ref', 'actions.site_id', 'An applied treatment cannot establish a follow-up deadline. Require a separate escalation schedule.'),
    'C043': ('package_ref', 'packages.id', 'A due date and document URL cannot establish a scoped invitation or precise closing instant. Request explicit tender issuance.'),
    'C046': ('start_at', 'pours.pour_date', 'A pour date cannot authorise a truck window. Resolve the load and capacity within the destination using a consignment reference.'),
    'C051': ('property_ref', 'defects.property_id', 'Require a confirmed common-area classification, approved defect taxonomy and priority before referral.'),
    'C052': ('parcel_ref', 'issues.parcel_id', 'An issue ticket with file_id is insufficient to prove an issued survey revision. Require the sealed survey release.'),
    'C056': ('window_at', 'stops.scheduled_date', 'A date and a time window label do not certify a precise instant. Require a confirmed time with source zone.'),
    'C068': ('vehicle_ref', 'sales.vehicle_id', 'A delivery date cannot identify the service package or due instant. Require a dated detailing order.'),
}


def plans(name):
    command = ('require "vendor/autoload.php"; echo json_encode((new ReflectionClass('
               'FormLogic\\Services\\Workspace\\'+name+'::class))->getConstants(),JSON_THROW_ON_ERROR);')
    return json.loads(subprocess.check_output(['php','-r',command],cwd=ROOT/'formlogic/backend'))


def main():
    data=read(BASE/'design/connections.json')
    finance=plans('FinanceEvidence')
    schedules=plans('RosterEvidence')['PLANS']
    service_plans=plans('FieldServiceEvidence')['PLANS']
    out={'finance':{},'roster':{},'field':{}}
    for q in data['connections']:
        k=q['id']
        if k in FIELD_GAPS or k in service_plans:
            query=' '.join(service_plans.get(k,'').split())
            if query:
                paths={f:next(v for v in query[7:].split(' FROM ')[0].split(', ')
                    if v.endswith(' '+f) or v.endswith('.'+f)) for f in q['fields']}
                predicate=query.split(' WHERE ',1)[1]
                reason='Evidence preview only. Confirm the authorised destination operation, mapping and reviewer before release.'
            else:
                key,path,reason=FIELD_GAPS[k]
                paths={key:path+' (locator only, no release)'}
                predicate='Denied on installed pair before release.'
            transforms={f:('No release' if not query else 'Time-limited, purpose-bound reference' if f.endswith('_ref') else
                'Validated UTC instant' if f.endswith('_at') else 'Signed integer with exact approved unit' if f=='difference_qty' else
                'Validated against the field contract') for f in paths}
            out['field'][k]=dict(stage='pack-tested' if query else 'schema-verified',
                read=query or 'Inspect '+path,predicate=predicate,paths=paths,transforms=transforms,
                command='Review only at '+q['destination'] if query else 'Unavailable',limitations=reason,
                grants=['propose','review',*q['policies']],tests=['FieldServiceEvidenceTest::testEvidence#'+k],
                evidence=[BACKEND+'ReviewedReader.php',BACKEND+'FieldServiceEvidence.php','scripts/connections/reports.py',
                    *['formlogic/backend/tests/Integration/'+f+'.php' for f in ['FieldServiceEvidenceTest','SpecialistFixture','SyntheticGuestRows']]])
            continue
        if k not in GAPS and k not in schedules and k not in finance['QUOTES'] and k not in finance['READS']:
            continue
        roster=q['destination']=='FL-231'
        job=q['destination']=='FL-250'
        cost=q['destination']=='FL-242'
        service='RosterEvidence' if roster else 'FinanceEvidence'
        method='testPublishedSchedule' if roster else 'testInstalledPair' if job else 'testQuoteReference'
        investigation=k in GAPS
        if investigation:
            # Preserve only a verified locator, never claim a value for an unavailable field.
            source,reason=GAPS[k]
            paths={q['fields'][1 if job else 0]:source+' (locator only, no release)'}
            if k=='C036': paths={'visit_ref':'visits.id'}
            if k=='C438': paths={'start_at':'Unavailable. assignments.assigned_at excluded'}
            query='No release. Schema review of '+source
            predicate='Denied on an installed pair before any source values leave the app.'
        elif roster:
            query=' '.join(schedules[k].split())
            predicate=query.split(' WHERE ')[1]+' plus deliberate published release, named reviewer and live role mapping.'
            paths={}
            for field in q['fields']:
                if field=='role_ref':
                    paths[field]='Local roles.id at approved revision'
                elif field=='start_at':
                    paths[field]='day and first_time or first_min'
                elif field=='end_at':
                    paths[field]='day and last_time or last_min, or elapsed minutes from start'
                else:
                    paths[field]=next(f.strip() for f in query[7:].split(' FROM ')[0].split(',') if f.endswith(' '+field))
            reason='Restricted roster preview only. Never assign a worker, grant access, infer competence or create payroll entries.'
        else:
            tables,fields,rev,where,currency=finance['QUOTES' if cost else 'READS'][k]
            query='Read '+fields+' from '+tables+' by selected ID. Revision '+rev
            predicate=' '.join(where.split())
            if rev=='1': predicate+=' Immutable source key plus independent digest of the current projected evidence.'
            paths={}
            for field in q['fields']:
                if field=='job_ref' and job: paths[field]='Local jobs.id at approved revision'
                elif field=='currency': paths[field]=currency if '.' in currency else currency+'.currency'
                elif field=='unit': paths[field]='s.unit_label' if k=='C023' else 'km' if k=='C446' else 'mm'
                elif k=='C022': paths[field]='visits.started_at' if field=='service_date' else 'visits.completed_at minus visits.started_at'
                else: paths[field]=next(f.strip() for f in fields.split(',') if f.endswith(' '+field) or f.endswith('.'+field))
            reason=('Draft comparison only. No quote issue, renewal, approval or changes to accepted snapshots.' if cost else
                'Evidence only. A separate authorised destination action and atomic receipt are required before any cost allocation.')
        grants=['propose','review',*q['policies']]
        transformed={f:('No release' if investigation else 'Verify local revision and omit from transmission' if p.startswith('Local ') else
            'Revocable scoped reference' if f.endswith('_ref') else 'Exact integer cents, AUD scale 2' if f.endswith('_minor') else
            'Exact positive integer rendered as a decimal string' if f.endswith('_qty') or f=='quantity' else
            'IANA zone and UTC instant, reject clock gaps and repeated hours' if f.endswith('_at') else
            'Validated against the field contract') for f,p in paths.items()}
        out['roster' if roster else 'finance'][k]=dict(owner='Source publisher and named roster reviewer' if roster else
            'Source operator and independent finance reviewer' if k!='C023' else 'Service and quote owners',
            stage='schema-verified' if investigation else 'pack-tested',read=query,predicate=predicate,
            paths=paths,transforms=transformed,command='Unavailable' if investigation else 'Review only at '+q['destination'],
            limitations=reason,grants=grants,tests=[service+'Test::'+method+'#'+k],
            evidence=[BACKEND+'ReviewedReader.php',BACKEND+service+'.php','scripts/connections/reports.py',
                *['formlogic/backend/tests/Integration/'+f+'.php' for f in [service+'Test','SpecialistFixture','SyntheticGuestRows']]])
    for family,records in out.items():
        print(family,len(records))
        (BASE/(family+'.json')).write_bytes((json.dumps(records,indent=2,ensure_ascii=False)+'\n').encode())


if __name__=='__main__':
    main()
