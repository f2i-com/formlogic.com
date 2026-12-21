import { code, ownerDecision, positive, validRouteNumber, type Draft } from './ownerDecisions';

const privateScope: Record<string, string> = {
  C091: 'inspection time for this property and listing',
  C370: 'crew shift windows only',
  C386: 'device match only, without the serial number or model',
  C401: 'skill and role references only',
  C186: 'availability of this route window',
  C208: 'availability of this cancelled package slot',
};

const supportQualifier: Record<string, string> = {
  C090: 'I checked the follow-up permission and matched the recipient contact locally with the selected team.',
  C200: 'I verified the room and the equipment in the selected entry.',
  C266: 'I checked the licence assignment. The device reference stays local.',
  C272: 'The receiving helpdesk sets the category locally.',
  C273: 'I matched the required period and checklist.',
  C275: 'I confirmed the language for the selected deliverable.',
  C277: 'I checked the evidence checklist against this claim.',
  C287: 'I checked the starter request. The device type stays local.',
  C293: 'I checked the exact revision for sign-off.',
  C448: 'I matched the recipient contact locally with the selected team for this renewal.',
};

const productionQualifier: Record<string, string> = {
  C135: 'The quantity counts individual pieces.',
  C139: 'I approved this demand. The same SKU identifies the maintenance part, and no issue has already been recorded.',
  C140: 'All bins belong to this site and I checked incoming orders.',
  C141: 'Only allocated cartons count.',
  C299: 'I confirmed the replacement shipment and checked that no restocking order is outstanding.',
  C343: 'One pack matches one pack in the trace lot.',
  C291: 'The vehicle and machine are the same asset and both record kilometres.',
};

const supplyQualifier: Record<string, string> = {
  C295: 'I confirmed this asset is still missing.',
  C328: 'I approve this replacement request.',
  C171: 'I confirmed each and ea mean the same unit.',
  C375: 'I confirmed each and ea mean the same unit.',
};

function handlingCheck(id: string) {
  if (id === 'C112' || id === 'C347') return 'I verified same-day chilled handling for this run.';
  if (id === 'C124' || id === 'C427') return 'I confirmed fragile handling for this delivery.';
  return '';
}

function decisionTitle(decision: ReturnType<typeof ownerDecision>) {
  if (decision.membership) return 'Membership check';
  if (decision.support) return 'Private support review';
  if (decision.visit) return 'Visitor access review';
  if (decision.collection) return 'Collection review';
  if (decision.courier) return 'Courier review';
  if (decision.slot) return 'Schedule review';
  if (decision.production) return 'Production review';
  if (decision.vacancy) return 'Vacancy review';
  if (decision.supply) return 'Supply review';
  if (decision.trace) return 'Traceability review';
  if (decision.restricted) return 'Private lookup';
  if (decision.calendar) return 'Local calendar decision';
  return 'Local approval';
}

function consentText(id: string, decision: ReturnType<typeof ownerDecision>) {
  if (decision.support) return <>I approve a private review for the selected records. {supportQualifier[id]} This step sends no external message.</>;
  if (decision.membership) return <>I matched this member and approve sharing their active status and a private member reference{id === 'C232' && ' and season reference'} only. No contact details are shared. This request makes no membership or eligibility changes.</>;
  if (decision.handoff) {
    const contact = decision.visit ? 'the local contact and active host'
      : decision.collection ? 'the local recipient and time-stamped collection slot'
      : 'the courier recipient and local contact';
    return 'I verified ' + contact + ' and checked for duplicate requests. This asks for review only. It cannot sign anyone in, release an item or send a courier.';
  }
  if (decision.slot) {
    const qualification = id === 'C010' || id === 'C011'
      ? ' I confirmed the vehicle, towing capability and depot are suitable.'
      : decision.instant ? ' I checked the boat and its lift or return clearance.' : '';
    return 'I approve the selected schedule for review.' + qualification + ' No booking or dispatch is created.';
  }
  if (decision.vacancy) return <>I confirm this vacancy is available for review. {id === 'C192' && 'I verified the clinic release. '}No offers, contacts or bookings are authorised.</>;
  if (decision.production) return <>I matched the records and checked that the period is open. I verified the amount or due date and ruled out duplicate work. {productionQualifier[id]}</>;
  if (decision.supply) return <>I matched this item, checked the quantity and units, confirmed the period is open and ruled out pending supply, including outside orders. {supplyQualifier[id]} This requests review only. No order or pick is created.</>;
  if (decision.trace) return <>I matched the source record and receiving record, checked the quantity and unit, confirmed the period is open and ruled out duplicate release. {id === 'C149' && 'Each pack is one intact carton and the grade code matches. '}No stock movement, order, dispatch, batch or sale is authorised.</>;
  if (decision.restricted) return <>I approve this private lookup for the selected pair. Share {privateScope[id]}.</>;
  if (decision.calendar) return 'I approve the exact calendar times above for this pair of records.';
  if (id === 'C134') return 'My company makes each bill of materials effective on its release date.';
  return 'I approve this version of the validation rule for this exact acceptance scenario and import mapping.';
}

export function OwnerDecisionFields({ id, value, onChange, disabled, control, muted }: {
  id: string; value: Draft; onChange: (next: Draft) => void; disabled: boolean; control: string; muted: string;
}) {
  const decision = ownerDecision(id, value);
  const { active, valid, lookup, slot, instant, short, window, calendar, vacancy, variable } = decision;
  if (!active) return null;
  const patch = (changes: Partial<Draft>) => onChange({ ...value, confirmed: false, confirmedWindow: false,
    confirmedPrivate: false, collectorVerified: false, confirmedHandling: false, ...changes });
  const guidance = id === 'C167' ? 'Enter the approved roadwork interval in site time, up to one local day.'
    : id === 'C305' ? 'Use a same-day delivery window within the scheduled hall session, in site time.'
    : 'Use the grant round closing date and approved local closing time.';
  const invalidWindow = window && value.calendarDate && value.calendarStart && value.calendarEndDate && value.calendarEnd &&
    code.test(value.evidenceRef) && !valid;
  return <fieldset disabled={disabled} className="grid min-w-0 gap-3 rounded-xl border border-slate-200 px-3 pb-4 pt-2 sm:col-span-2 sm:grid-cols-2 dark:border-slate-700">
    <legend className="px-1 font-semibold">{decisionTitle(decision)}</legend>
    {(lookup || vacancy || slot || decision.handoff || decision.membership || decision.support) && <label className="min-w-0 sm:col-span-2">Decision reference
      <input className={control} required autoComplete="off" autoCapitalize="off" spellCheck={false}
        aria-label="Decision reference" maxLength={64} value={value.evidenceRef} onChange={e => patch({ evidenceRef: e.target.value })}/>
      <span className={muted}>Use a local code, up to 64 characters. Omit names and private notes.</span>
      {value.evidenceRef && !code.test(value.evidenceRef) && <span role="alert" className="block">
        Start with a letter or digit. Use only A–Z, a–z, digits, a dot, underscore, slash or hyphen.
      </span>}
    </label>}
    {id === 'C275' && <label className="min-w-0 sm:col-span-2">Reviewed language code
      <input required aria-label="Reviewed language code" autoComplete="off" autoCapitalize="off" spellCheck={false}
        className={control} maxLength={6} value={value.reviewedLanguage} onChange={e => patch({ reviewedLanguage:e.target.value })}/>
      <span className={muted}>Use two or three lowercase letters and an optional uppercase region, such as fr or fr-CA.</span>
      {value.reviewedLanguage && code.test(value.evidenceRef) && !valid &&
        <span role="alert" className="block">Check the language code and capitalisation.</span>}
    </label>}
    {(slot || decision.visitTime) && <>
      <label className="min-w-0">Schedule date
        <input required className={control} type="date" value={value.calendarDate} onChange={e => patch({ calendarDate: e.target.value })}/>
      </label>
      <label className="min-w-0">{instant ? 'Scheduled time at site' : 'Start time at site'}
        <input required className={control} type="time" value={value.calendarStart} onChange={e => patch({ calendarStart: e.target.value })}/>
      </label>
      {!instant && <label className="min-w-0">End time at site
        <input required className={control} type="time" value={value.calendarEnd} onChange={e => patch({ calendarEnd: e.target.value })}/>
        {value.calendarStart && value.calendarEnd && value.calendarEnd <= value.calendarStart &&
          <span role="alert">Choose a later time on the same day.</span>}
      </label>}
    </>}
    {decision.courier && <label className="min-w-0 sm:col-span-2">Courier handoff time at site
      <input required className={control} type="time" value={value.calendarStart} onChange={e => patch({ calendarStart: e.target.value })}/>
    </label>}
    {decision.handoff && <>
      <label className="flex items-start gap-2 sm:col-span-2">
        <input type="checkbox" className="mt-1" required disabled={!valid} checked={value.confirmedPrivate}
          onChange={e => onChange({ ...value, confirmedPrivate: e.target.checked })}/>
        I approve sharing the selected references for this private handoff. Names and contact details stay local.
      </label>
      {id === 'C081' && <label className="flex items-start gap-2 sm:col-span-2">
        <input type="checkbox" className="mt-1" required disabled={!valid} checked={value.collectorVerified}
          onChange={e => onChange({ ...value, collectorVerified: e.target.checked })}/>
        I verified the collector’s identity and authority for this lot.
      </label>}
      {decision.courier && <label className="flex items-start gap-2 sm:col-span-2">
        <input type="checkbox" className="mt-1" required disabled={!valid} checked={value.confirmedHandling}
          onChange={e => onChange({ ...value, confirmedHandling: e.target.checked })}/>
        <span>I checked the parcel’s local handling requirements and the courier’s ability to meet them. {handlingCheck(id)}</span>
      </label>}
    </>}
    {vacancy && <>
      <p className={muted + ' sm:col-span-2'}>Enter the available slot in site time. Access must end before the service starts.</p>
      <label className="min-w-0">Service date
        <input required className={control} type="date" value={value.calendarDate} onChange={e => patch({ calendarDate: e.target.value })}/>
      </label>
      <label className="min-w-0">Service time
        <input required className={control} type="time" value={value.calendarStart} onChange={e => patch({ calendarStart: e.target.value })}/>
      </label>
      <label className="min-w-0">Duration in minutes
        <input required inputMode="numeric" className={control} value={value.durationMinutes} onChange={e => patch({ durationMinutes: e.target.value })}/>
        <span className={muted}>Use 10 to 480 whole minutes.</span>
      </label>
      {variable ? <label className="min-w-0">Available places
        <input required inputMode="numeric" className={control} value={value.capacityCount} onChange={e => patch({ capacityCount: e.target.value })}/>
        <span className={muted}>Enter a whole number from 1 to 1,000.</span>
      </label> : <p className={muted}>One available place</p>}
      <label className="flex items-start gap-2 sm:col-span-2">
        <input type="checkbox" className="mt-1" required disabled={!valid} checked={value.confirmedPrivate}
          onChange={e => onChange({ ...value, confirmedPrivate: e.target.checked })}/>
        I approve sharing the selected vacancy details only. Personal information stays private.
      </label>
    </>}
    {calendar && <>
      <p className={muted + ' sm:col-span-2'}>{guidance}</p>
      <label className="min-w-0">{window ? 'Start date' : 'Grant closing date'}
        <input required className={control} type="date" value={value.calendarDate} onChange={e => patch({ calendarDate: e.target.value })}/>
      </label>
      <label className="min-w-0">{window ? 'Start time' : 'Closing time'}
        <input required className={control} type="time" value={value.calendarStart} onChange={e => patch({ calendarStart: e.target.value })}/>
      </label>
      {window && <>
        <label className="min-w-0">End date
          <input required className={control} type="date" value={value.calendarEndDate} onChange={e => patch({ calendarEndDate: e.target.value })}/>
        </label>
        <label className="min-w-0">End time
          <input required className={control} type="time" value={value.calendarEnd} onChange={e => patch({ calendarEnd: e.target.value })}/>
        </label>
        {invalidWindow && <p role="alert" className="sm:col-span-2">Choose a later end time {id === 'C305' ? 'on the same date' : 'within one local day'}.</p>}
      </>}
    </>}
    {id === 'C186' && <>
      <p className={muted + ' sm:col-span-2'}>The window starts after the last scheduled stop and travel. The receiving service sets its duration.</p>
      {(['travelMinutes', 'requiredLitres'] as const).map(field => <label key={field} className="min-w-0">
        {field === 'travelMinutes' ? 'Travel minutes' : 'Required litres'}
        <input required inputMode="numeric" className={control} value={value[field]} onChange={e => patch({ [field]: e.target.value })}/>
        {value[field] && !validRouteNumber(value[field]) && <span role="alert" className="block">Enter a whole number from 1 to 1,440.</span>}
      </label>)}
      <label className="min-w-0">Available until (site time)
        <input required className={control} type="time" value={value.availableUntil} onChange={e => patch({ availableUntil: e.target.value })}/>
      </label>
    </>}
    {id === 'C435' && <label className="min-w-0 sm:col-span-2">Schema revision
      <input required aria-label="Schema revision" inputMode="numeric" className={control} value={value.schemaRevision}
        onChange={e => patch({ schemaRevision: e.target.value })}/>
      <span className={muted}>Enter the positive whole number in the receiving code. For v1 enter 1.</span>
      {value.schemaRevision && (!positive.test(value.schemaRevision) || !Number.isSafeInteger(Number(value.schemaRevision))) &&
        <span role="alert" className="block">Use a positive whole number.</span>}
    </label>}
    {id === 'C139' && <label className="min-w-0 sm:col-span-2">Approved number of parts
      <input required aria-label="Approved number of parts" inputMode="numeric" className={control}
        value={value.approvedPartsQuantity} onChange={e => patch({ approvedPartsQuantity: e.target.value })}/>
      {value.approvedPartsQuantity && !valid && <span role="alert" className="block">Use a whole number from 1 to 99,999,999.</span>}
    </label>}
    {id === 'C398' && <label className="min-w-0 sm:col-span-2">Approved cut length in tenths of a metre
      <input required aria-label="Approved cut length in tenths of a metre" inputMode="numeric" className={control}
        value={value.approvedCutTenths} onChange={e => patch({ approvedCutTenths: e.target.value })}/>
      <span className={muted}>Enter 40 for 4 metres. Only the shortage is submitted for review.</span>
      {value.approvedCutTenths && !valid && <span role="alert" className="block">Use a whole number from 1 to 99,999,999.</span>}
    </label>}
    <label className="flex items-start gap-2 sm:col-span-2">
      <input type="checkbox" className="mt-1" required disabled={!valid} checked={value.confirmed}
        onChange={e => onChange({ ...value, confirmed: e.target.checked })}/>
      <span>{consentText(id, decision)}</span>
    </label>
    {short && <label className="flex items-start gap-2 sm:col-span-2">
      <input type="checkbox" className="mt-1" required disabled={!valid} checked={value.confirmedWindow}
        onChange={e => onChange({ ...value, confirmedWindow: e.target.checked })}/>
      I checked this window is still free and approve the availability check for up to five minutes. This creates no booking.
    </label>}
  </fieldset>;
}
