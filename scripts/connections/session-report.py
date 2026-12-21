"""Generate the reviewed session report from the matching adapter and installed-pair cases."""
import json
from reports import plans, BASE, BACKEND, read

GAPS = {
    'C026': ('work_date','visit_date','A locked board snapshot supplies neither approved minutes nor an approved job. Require signed work time.'),
    'C083': ('checkpoint_ref','id','An estimated arrival lacks a duty end and a role assignment. Require a dated, approved duty window.'),
    'C189': ('cohort_ref','cohort_id','No session times. Require an explicit start and end before a hall request.'),
    'C195': ('trip_ref','id','A shift label cannot establish exact pickup times or accessible vehicle requirements. Ask for a coded request with a dated interval.'),
    'C213': ('lesson_ref','id','An existing training vehicle and its transmission do not establish a fleet class. Require a reviewed class crosswalk.'),
    'C224': ('event_ref','competition_id','Individual golf entries do not establish checkpoint duties. Require a checkpoint and staffing interval on the competition.'),
    'C227': ('wave_ref','id','Gun start alone cannot establish the staffing period. Capture a duty start and end separately.'),
    'C230': ('event_ref','id','Event dates do not specify a duty or shift times. Require a dated assignment request.'),
    'C236': ('action_ref','id','Committee due date cannot specify a volunteer shift or duration. Request an explicit schedule.'),
    'C237': ('duty_ref','id','A scheduled date and duration lack a start time. Confirm a time before proposing a shift.'),
    'C383': ('route_ref','van_id','An individual stop identifies a van and arrival, not the route or vehicle occupancy window. Require a confirmed run.'),
    'C388': ('duration_min','minutes','The workforce field list has no approved day or window. Require a dated time release and explicit job mapping.'),
    'C389': ('duration_min','actual_minutes','A workforce release needs an authorised day or window. Keep actual, billable and paid time separate.'),
    'C402': ('duration_min','duration_minutes','The workforce contract omits the approved work date. Require the latest signed revision and a mapped job.'),
    'C405': ('round_ref','id','A round duration cannot establish its start within the session. Capture the actual duty interval.'),
    'C406': ('start_at','comp_date','A golf competition date cannot reserve a clubhouse. Require an approved clubhouse slot.'),
    'C409': ('section_ref','section_id','Set and strip dates are not reset duty times. Require a separately scheduled reset interval.'),
    'C416': ('guest_count','new_rsvp','An individual response cannot certify the final total. Require a released versioned event aggregate with small-group suppression.'),
}

def generate():
    definitions=plans('SessionEvidence')['PLANS']
    rows={}
    for entry in read(BASE/'design/connections.json')['connections']:
        rid=entry['id']
        if rid not in definitions and rid not in GAPS:
            continue
        planned=rid in definitions
        if planned:
            query=' '.join(definitions[rid].split())
            predicate=query.split(' WHERE ',1)[1]
            fields=query[7:].split(' FROM ')[0].split(',')
            paths={}
            for field in entry['fields']:
                if field in ['start_at','end_at']:
                    paths[field]=next(v for v in fields if v.endswith(' day'))+' and '+next(v for v in fields if v.endswith(field.replace('_at','_time')))
                elif field in ['role_ref','space_ref']:
                    paths[field]='Local '+('skills.id, active role' if field=='role_ref' else 'spaces.id, active with no session or closure overlap')
                else:
                    paths[field]=next(v for v in fields if v.endswith(' '+field))
            if entry['destination']=='FL-188':
                predicate+=' plus active mapped space with no conflicting closure or session.'
            limit='Review only. Revalidate through the destination calendar or assignment authority. No reservation, access, staffing or vehicle grant.'
        else:
            field,path,limit=GAPS[rid]
            paths={field:entry['source_hint']+'.'+path+' (locator only, no release)'}
            query='Inspect '+paths[field]
            predicate='Refused before source release on an installed pair.'
        transforms={k:('No release' if not planned else 'Destination only' if v.startswith('Local ') else
            'UTC instant with validated source zone' if k.endswith('_at') else 'Approved demand aggregate, no availability inference'
            if k=='seat_count' else 'Pair-specific alias') for k,v in paths.items()}
        rows[rid]=dict(stage='pack-tested' if planned else 'schema-verified',read=query,predicate=predicate,
            paths=paths,transforms=transforms,command='Review only' if planned else 'Unavailable',limitations=limit,
            grants=['propose','review',*entry['policies']],tests=['SessionEvidenceTest::testSession#'+rid],
            evidence=[BACKEND+'ReviewedReader.php',BACKEND+'SessionEvidence.php','scripts/connections/session-report.py',
                *['formlogic/backend/tests/Integration/'+f+'.php' for f in ['SessionEvidenceTest','SpecialistFixture','SyntheticGuestRows']]])
    (BASE/'session.json').write_bytes((json.dumps(rows,indent=2)+'\n').encode())


if __name__=='__main__':
    generate()
