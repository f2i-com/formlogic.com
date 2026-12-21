"""Generate request reviews with concrete source paths and explicit refusals."""
import json
from reports import plans, BASE, BACKEND, read

GAPS = """C007 shoot_ref id | Shoot date without start or end. Require a timed kit list and explicit party-independent mapping.
C009 costume_ref id | A catalogue costume does not document sized demand. Require released order lines with dated fulfilment windows.
C033 release_ref release_ref | A sealed release can contain multiple keys. Require an immutable released key line and exact count per line.
C072 vehicle_ref id | Free-text model and variant cannot supply an approved auction model code. Require an explicit model vocabulary.
C079 vessel_ref vessel_id | Reservation nights cannot establish a lift time. Require an approved lift slot.
C080 vessel_ref vessel_id | A work date and slot label cannot prove return availability. Require explicit berth clearance with timestamp.
C086 decision_ref id | A strata vote alone cannot establish a tender scope and closing deadline. Require the separately issued scope.
C087 fixture_ref id | A fixture describes inventory without an inspection. Use an issued observation with condition and inspection time.
C093 property_ref property_id | Stay dates and nights cannot prove a precise checkout or linen count. Require a signed linen request.
C095 piece_ref piece_id | Placement does not establish a delivery window. Require a current released delivery order.
C096 booking_ref id | Occupancy counts do not establish activity consent, selected operator or visit date. Require an explicit opt-in.
C103 retreat_ref retreat_id | A named guest allocation cannot establish an approved bed block by room type. Require de-identified group totals.
C106 ticket_ref id | A baggage ticket lacks a dedicated lost-property location authority and declaration. Require explicit unclaimed release.
C118 pitch_ref id | Power availability is a flag. Require an exact unit load and timed site allocation.
C143 batch_ref id | Variety identity does not establish a species crosswalk or an approved planting quantity. Require a released planting allocation.
C145 move_date movement_date | Grazing herd movement is aggregated. Require an individual horse transfer and verified origin and destination.
C165 dispatch_ref id | A dispatch date cannot prove an individual sample seal. Require container-level seal event and sample manifest.
C176 receipt_ref id | Receipt code lists and dates cannot prove a plot-level receipt instant. Require a scoped sample receipt without lab results.
C178 proposal_ref proposal_id | An approval date and option revision cannot establish an exact approved array and site instant. Require signed array release.
C179 meter_ref meter_id | A period reading date lacks a reading instant. Require an actual timestamp and an explicit choice of register or consumption.
C182 stay_ref id | Boarding dates and check-in events cannot authorise a grooming slot. Require a separate service selection and time.
C185 transfer_ref id | A placement does not certify pickup time or transport authority. Use a scoped consignment with a pickup window.
C191 animal_ref animal_id | A show entry is not a consignment. Require an authorised transport window and keep exhibitor identity local.
C193 loan_ref id | Loan due date lacks an exact instant. Accessory counts cannot cross this handoff policy. Resolve items locally.
C196 visit_ref id | Visit service information must stay private. Require a separate opaque trip, coded area and approved pickup window.
C199 visit_ref visit_id | A signoff date does not establish a signed instant or a unique loan binding. Require an authorised dated receipt.
C207 look_ref look_id | A procurement request lacks a selected sample and loan deadline. Require the exact sample and loan window.
C211 commission_ref commission_id | A fitting cannot establish a garment-level alteration or deadline. Require an approved alteration line.
C218 decision_ref id | Decision references alone cannot satisfy workforce scope. Obtain explicitly published eligibility with a limited period.
C220 certificate_ref id | A certificate date lacks a precise issue instant. Require an explicit eligibility release. Never grant competence from a certificate alone.
C222 fixture_ref id | The fixture sets playing slots. Require an approved equipment manifest with quantities and units.
C320 move_ref move_id | Damage counts and narrative cannot determine one authorised exception code. Require an issued structured exception.
C322 order_ref order_id | A time window label cannot supply two precise instants. Require an opaque consignment with a dated window.
C330 lot_ref id | A vehicle description lacks an authoritative vehicle crosswalk and detailing due time. Require a timed work request.
C331 unit_ref unit_id | Move-in date cannot authorise key collection or specify the deadline. Require an approved key issue request.
C332 property_ref property_id | An inspection date and tenant signoff cannot identify the defect or precise observation time. Require a common-property observation.
C338 stay_ref id | Bed occupancy cannot determine bag count or pickup time. Require a separate storage request.
C341 session_ref session_id | Enrolments do not establish catering quantities. Require a released aggregate of confirmed meal selections with suppression.
C368 field_ref zone_id | A zone reading with elapsed minutes lacks an authorised field and exact interval. Require a dated irrigation plan.
C397 sample_ref loan_id | A multi-piece return lacks a selected piece, service and due date. Require a per-piece cleaning instruction.
C400 start_at slot_order | Programme order and duration lack an exact interval and equipment list. Require approved instrument demand by slot.
C447 role_ref team_id | Team minimums cannot prove role, site or uncovered count. Require a published gap after reconciling roster capacity."""


def generate():
    index=read(BASE/'schemas/index.json')['apps']
    config=plans('RequestEvidence')
    gaps={}
    for line in GAPS.splitlines():
        columns,reason=line.split(' | ')
        rid,field,column=columns.split()
        gaps[rid]=(field,column,reason)
    rows={}
    for q in read(BASE/'design/connections.json')['connections']:
        rid=q['id']
        query=' '.join(config['PLANS'].get(rid,'').split())
        if not query and rid not in gaps:
            continue
        if query:
            fields=query[7:].split(' FROM ')[0].split(', ')
            names={value.split()[-1].split('.')[-1]:value for value in fields}
            predicate=query.split(' WHERE ',1)[1]
            local=config['LOCAL'].get(rid,[])
            if local:
                predicate+=' and local check '+local[1]
            paths={}
            for key in q['fields']:
                if local and key==local[0]:
                    paths[key]='Local authority at approved revision'
                elif key in names:
                    paths[key]=names[key]
                elif key=='start_at':
                    paths[key]=names['day']+' and '+names['starts']
                elif key=='end_at':
                    paths[key]=names['day']+' and '+(names.get('ends') or names['minutes']+' after start')
                else:
                    raise ValueError(rid+' unresolved '+key)
            reason='Manual review only. Destination revalidation and a supported domain action are still required for execution.'
            if rid=='C082': reason+=' Declared wave capacity is a limit, never a count of current vacancies.'
            if rid=='C297': reason+=' Revalidate the exact existing booking at the service calendar. No new reservation.'
            if rid=='C169': reason+=' Published accommodation request only. Do not use for attendance, pay or access.'
        else:
            field,column,reason=gaps[rid]
            if column not in index[q['source']]['tables'][q['source_hint']] or field not in q['fields']:
                raise ValueError(rid+' invalid locator')
            paths={field:q['source_hint']+'.'+column+' (locator only, no release)'}
            predicate='Denied on installed pair before release.'
        transforms={k:('No release' if not query else 'Resolve at the receiver and omit from payload' if v.startswith('Local') else
            'Validated instant with source zone' if k.endswith('_at') else 'Pair- and purpose-bound alias' if k.endswith(('_ref','_token'))
            else 'Validated against bounded field contract') for k,v in paths.items()}
        rows[rid]=dict(stage='pack-tested' if query else 'schema-verified',read=query or 'Review '+q['source_hint'],
            predicate=predicate,paths=paths,transforms=transforms,command='Host review only' if query else 'Unavailable',
            limitations=reason,grants=['propose','review',*q['policies']],tests=['RequestEvidenceTest::testRequest#'+rid],
            evidence=[BACKEND+'ReviewedReader.php',BACKEND+'RequestEvidence.php','scripts/connections/request-report.py',
                *['formlogic/backend/tests/Integration/'+f+'.php' for f in ['RequestEvidenceTest','SpecialistFixture','SyntheticGuestRows']]])
    (BASE/'request.json').write_bytes((json.dumps(rows,indent=2)+'\n').encode())


if __name__=='__main__':
    generate()
