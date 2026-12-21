import { assetReference, changeDecision, code, defectPriorities, type ownerDecision, positive, validRouteNumber, type Draft } from './ownerDecisions';

const codeLabels = {
  serviceCode:'Contracted service code', assetCode:'Receiving asset code', modelCode:'Source model code', mealCode:'Main meal code', measureCode:'Approved trial measure code',
};

const privateScope: Record<string, string> = {
  C091: 'inspection time for this property and listing',
  C370: 'crew shift windows only',
  C386: 'device match only, without the serial number or model',
  C401: 'skill and role references only',
  C186: 'availability of this route window',
  C208: 'availability of this cancelled package slot',
};

const transportCheck: Record<string,string> = {
  C007:'I verified the timed shoot and exact released kit list.',
  C009:'I verified the single costume order, exact size, due time and garment loan.',
  C012:'I verified the service code matches the active container code and local contracted waste stop.',
  C033:'I verified a signed single-key release and the matching local key.',
  C046:'I verified the scheduled load, site, window and local freight capacity.',
  C060:'I approved this dock arrival time and verified the carrier and manifest locally.',
  C083:'I verified the published duty interval and assigned role for this checkpoint.',
  C196:'I approved this distinct transport request, local pickup zone and arrival deadline.',
  C331:'I verified authority to issue this key and matched the loan and move-in deadline.',
  C013:'I verified the complete component manifest and local freight consignment.',
  C017:'I matched both local depots and the scheduled cabin move.',
  C056:'I matched the local site and verified the pickup time on the dated stop.',
  C322:'I verified the dated delivery window against the confirmed bay booking.',
  C185:'I verified transport authority, animal identity, destination and journey pickup.',
  C191:'I verified transport authority for this poultry entry, the receiving bird record and arrival before judging.',
  C193:'I verified the loan, device, accessory list and dated deadline locally.',
  C195:'I matched the registered accessible van and verified the trip window, class, seats and accessible equipment.',
  C213:'I verified the lesson window, class, transmission and dual controls.',
  C068:'I matched the VIN and verified the booked detailing package and deadline before delivery.',
  C330:'I matched the auction vehicle VIN and verified the booked detailing deadline.',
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
  if (decision.release) return 'Release evidence';
  if (decision.instruction) return 'Service instructions';
  if (decision.media) return 'Media review';
  if (decision.sourcing) return 'Sourcing review';
  if (decision.service) return 'Service review';
  if (decision.roster) return 'Published schedule review';
  if (decision.finance) return 'Finance review';
  if (decision.asset) return 'Asset review';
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
  if (decision.release) return <>I checked the original release documentation against this exact record and version.{' '}
    {id === 'C072' && 'I matched the VIN and year locally. Only the vehicle reference is shared. '}
    {id === 'C075' && 'I matched the pane quantity, SKU, route and service date to the open order. '}
    {id === 'C176' && 'I verified the plot and local date of receipt against the field observation. '}
    {id === 'C253' && 'I matched the licensed A4 selection and quantity to a draft print job within the licence period. '}
    {id === 'C260' && 'I checked the approved edition and copy count against the draft job and delivery deadline. '}
    {id === 'C281' && 'I verified the signed award and contractual date against the planned milestone. '}
    {id === 'C327' && 'I matched the approved repair part and its specification to the existing internal fabrication order. '}
    {id === 'C146' && 'I compared the logged work with the existing local meter and maintenance plan. No reading is calculated or service schedule updated. '}
    {id === 'C418' && 'I verified the rights to use this approved poster revision for this exact show. No print job or file transfer is authorised. '}
    I request an independent review. No record edits are authorised.</>;
  if (decision.instruction) return <>I verified the exact service, quantity and dates, confirmed permission and ruled out duplicate requests. {decision.instruction.check} This request is for review only.</>;
  if (decision.media) return id === 'C252'
    ? 'I verified the current proof, print quantity and unit against the manufacturing product. Review cannot release production.'
    : 'I matched the current media records and verified release authority. Approval is for review only. Nothing will be published.';
  if (decision.sourcing) return <>I verified the item, quantity and units, checked prior and open orders in other systems and ruled out duplicate supply. {['C226','C403'].includes(id) && 'I confirmed the aggregate covers at least three contributors. '}Approval authorises review only. No order will be created.</>;
  if (decision.rosterShift) return 'I checked this exact appointment against the released evidence. The published shift covers the entire interval without breaks. Nobody is assigned and no dispatch is authorised.';
  if (decision.roster) return 'I matched the published schedule to the ' + (id === 'C283' ? 'active job' : id === 'C292' ? 'local employee' : 'approved role') + '. This requests a review only. Nobody is assigned and no payroll or credentials are changed.';
  if (decision.service) {
    const extra = transportCheck[id] || (['C066','C172','C131','C274'].includes(id) ? 'I verified the exact local contact match.'
      : id === 'C279' ? 'I verified the non-disclosure agreement.'
      : id === 'C290' ? 'I verified the approved template and adopted change.'
      : id === 'C242' ? 'I designate the latest snapshot as final for this main meal only.'
      : id === 'C445' ? 'I verified the approved trial measure code.' : '');
    return <>I checked the current service record and the receiving record. {extra} This review cannot reserve or release anything.</>;
  }
  if (decision.finance) return 'I checked both records, the accounting period and supporting evidence. I request an independent review only. This cannot post a transaction, initiate payment or contact anyone.';
  if (decision.asset) {
    const qualifier = id === 'C006' ? 'I verified the current issue of this exact item, the receiving custodian and the authorised due time on the kit end date.'
      : id === 'C267' || id === 'C288' ? 'I verified that the worker and custodian match.'
      : id === 'C234' ? 'I approve the selected pantry supply for this unfilled request and destination.'
      : id === 'C130' ? 'I matched the framing profile and checked lengths in millimetres.'
      : id === 'C381' || id === 'C404' ? 'I verified the receiving maintenance machine.'
      : '';
    return <>I matched both records and checked for duplicates. {qualifier} This requests review only. It makes no inventory or custody changes.</>;
  }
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

export function OwnerDecisionFields({ id, decision, value, onChange, disabled, control, muted }: {
  id: string; decision: ReturnType<typeof ownerDecision>; value: Draft; onChange: (next: Draft) => void; disabled: boolean; control: string; muted: string;
}) {
  const { active, valid, instruction, slot, instant, short, window, calendar, vacancy, variable } = decision;
  if (!active) return null;
  const patch = (changes: Partial<Draft>) => onChange(changeDecision(value, changes));
  const guidance = id === 'C167' ? 'Enter the approved roadwork interval in site time, up to one local day.'
    : id === 'C305' ? 'Use a same-day delivery window within the scheduled hall session, in site time.'
    : 'Use the grant round closing date and approved local closing time.';
  const invalidWindow = window && value.calendarDate && value.calendarStart && value.calendarEndDate && value.calendarEnd &&
    code.test(value.evidenceRef) && !valid;
  return <fieldset disabled={disabled} className="grid min-w-0 gap-3 rounded-xl border border-slate-200 px-3 pb-4 pt-2 sm:col-span-2 sm:grid-cols-2 dark:border-slate-700">
    <legend className="px-1 font-semibold">{decisionTitle(decision)}</legend>
    {('evidenceRef' in decision.data) && <label className="min-w-0 sm:col-span-2">Decision reference
      <input className={control} required autoComplete="off" autoCapitalize="off" spellCheck={false}
        aria-label="Decision reference" maxLength={64} value={value.evidenceRef} onChange={e => patch({ evidenceRef: e.target.value })}/>
      {decision.roster && <span className={muted}>Use the published schedule reference. </span>}
      <span className={muted}>Use a local code, up to 64 characters. Omit names and private notes.</span>
      {value.evidenceRef && !code.test(value.evidenceRef) && <span role="alert" className="block">
        Start with a letter or digit. Use only A–Z, a–z, digits, a dot, underscore, slash or hyphen.
      </span>}
    </label>}
    {['C241','C262'].includes(id) && <p className={muted + ' sm:col-span-2'}>The schedule must have exactly one match. Resolve any ambiguity in the original records first.</p>}
    {instruction && <>
      {(instruction.at || instruction.date) && <p className={muted + ' sm:col-span-2'}>{id === 'C106'
        ? 'Choose a date from the expired pickup window through today.'
        : 'Use the approved future date and site time from the service record.'}</p>}
      {instruction.date && <label className="min-w-0">{instruction.date}
        <input required className={control} type="date" value={value.instructionDate} onChange={e => patch({instructionDate:e.target.value})}/>
      </label>}
      {instruction.at && <label className="min-w-0">{instruction.at}
        <input required className={control} type="datetime-local" value={value.instructionAt} onChange={e => patch({instructionAt:e.target.value})}/>
      </label>}
      {instruction.end && <label className="min-w-0">{instruction.end}
        <input required className={control} type="datetime-local" value={value.instructionEnd} onChange={e => patch({instructionEnd:e.target.value})}/>
        {value.instructionAt && value.instructionEnd && (value.instructionEnd <= value.instructionAt ||
          value.instructionEnd.slice(0,10) !== value.instructionAt.slice(0,10)) && <span role="alert">Choose a later end on the same day.</span>}
      </label>}
      {instruction.count && <label className="min-w-0">{instruction.count}
        <input required className={control} inputMode="numeric" aria-label={instruction.count}
          value={value.instructionCount} onChange={e => patch({instructionCount:e.target.value})}/>
        <span className={muted}>{id === 'C103'
          ? 'Use the exact bed total for the full stay, at least the minimum group size and at most 9,999. Guest names stay private.'
          : id === 'C341'
          ? 'Enter the verified whole portion count, at least the minimum group size and at most 9,999.'
          : 'Enter a whole number from 1 to 9,999.'}</span>
        {id === 'C118' && <span className={muted + ' block'}>Use the exact approved load and an arrival inside the allocated setup window.</span>}
      </label>}
      {decision.codes && <label className="min-w-0">{id === 'C019' ? 'Instrument fault' : 'Defect category'}
        <select required className={control} value={value.instructionCode} onChange={e => patch({instructionCode:e.target.value})}>
          <option value="">Choose a category</option>
          {decision.codes.map(code => <option key={code} value={code}>{code[0].toUpperCase()+code.slice(1)}</option>)}
        </select>
      </label>}
      {id === 'C051' && <label className="min-w-0">Defect priority
        <select required className={control} value={value.instructionPriority} onChange={e => patch({instructionPriority:e.target.value})}>
          <option value="">Choose a priority</option>
          {defectPriorities.map(level => <option key={level} value={level}>{level[0].toUpperCase()+level.slice(1)}</option>)}
        </select>
      </label>}
    </>}
    {decision.releaseTime && <>
      <p className={muted + ' sm:col-span-2'}>Use site time from the signed or authorised evidence.</p>
      <label className="min-w-0">{decision.releaseTime}
        <input required className={control} type="datetime-local" value={value.scheduledFor} onChange={e => patch({scheduledFor:e.target.value})}/>
      </label>
      {id === 'C368' && <label className="min-w-0">Conflict end
        <input required className={control} type="datetime-local" value={value.scheduledEnd} onChange={e => patch({scheduledEnd:e.target.value})}/>
        {value.scheduledFor && value.scheduledEnd && (value.scheduledEnd <= value.scheduledFor ||
          value.scheduledEnd.slice(0,10) !== value.scheduledFor.slice(0,10)) && <span role="alert">Choose a later end on the same day.</span>}
      </label>}
    </>}
    {decision.rosterShift && <>
      {id === 'C382' && <p className={muted + ' sm:col-span-2'}>Choose the checked-out stay awaiting a new enclosure turnover.</p>}
      {id === 'C438' && <p className={muted + ' sm:col-span-2'}>Use the active queue assignment.</p>}
      {id === 'C318' && <p className={muted + ' sm:col-span-2'}>Use the due time on the active repair.</p>}
      {id === 'C374' && <p className={muted + ' sm:col-span-2'}>The appointment must end by the turnover deadline.</p>}
      <p className={muted + ' sm:col-span-2'}>Use the appointment in the released evidence. Enter both times on the same day in the site time zone and check the active published shift.</p>
      <label className="min-w-0">Appointment start
        <input required className={control} type="datetime-local" value={value.scheduledFor} onChange={e => patch({scheduledFor:e.target.value})}/>
      </label>
      <label className="min-w-0">{id === 'C318' ? 'Repair appointment due' : 'Appointment end'}
        <input required className={control} type="datetime-local" value={value.scheduledEnd} onChange={e => patch({scheduledEnd:e.target.value})}/>
      </label>
      {value.scheduledFor && value.scheduledEnd &&
        (value.scheduledEnd <= value.scheduledFor || value.scheduledEnd.slice(0,10) !== value.scheduledFor.slice(0,10)) &&
        <p className="sm:col-span-2" role="alert">Choose a later end on the same day.</p>}
    </>}
    {decision.finance && <label className="min-w-0 sm:col-span-2">Accounting period end
      <input type="date" required className={control} value={value.financePeriod} onChange={e => patch({ financePeriod:e.target.value })}/>
    </label>}
    {decision.finance && id === 'C003' && <label className="min-w-0 sm:col-span-2">Approved hire charge in AUD cents
      <input required className={control} inputMode="numeric" aria-label="Approved hire charge in AUD cents"
        value={value.approvedChargeMinor} onChange={e => patch({ approvedChargeMinor:e.target.value })}/>
      <span className={muted}>Enter 1 to 99,999,999 cents from the independently approved internal cost.</span>
    </label>}
    {decision.financeCheck && <label className="flex items-start gap-2 sm:col-span-2">
      <input type="checkbox" className="mt-1" required disabled={!valid} checked={value.confirmedScope}
        onChange={e => onChange({ ...value, confirmedScope:e.target.checked })}/>
      {decision.financeCheck[1]}
    </label>}
    {decision.finance && id === 'C111' && <label className="flex items-start gap-2 sm:col-span-2">
      <input type="checkbox" className="mt-1" required disabled={!valid} checked={value.confirmedAccount}
        onChange={e => onChange({ ...value, confirmedAccount:e.target.checked })}/>
      I verified the selected product and customer account belong to this request.
    </label>}
    {decision.periodBoundary && <label className="flex items-start gap-2 sm:col-span-2">
      <input type="checkbox" className="mt-1" required disabled={!valid} checked={value.confirmedPeriodBoundary}
        onChange={e => onChange({ ...value, confirmedPeriodBoundary:e.target.checked })}/>
      I checked the period end exactly matches the agreement end date.
    </label>}
    {'minimumGroup' in decision.data && <label className="min-w-0 sm:col-span-2">Minimum group size
      <input required className={control} inputMode="numeric" aria-label="Minimum group size"
        value={value.minimumGroup} onChange={e => patch({ minimumGroup:e.target.value })}/>
      <span className={muted}>Enter a whole number from 5 to {id === 'C341' || id === 'C103' ? '9,999' : '1,000,000'}.</span>
      {(id === 'C341' || id === 'C103') && value.instructionCount && Number(value.minimumGroup) > Number(value.instructionCount) &&
        <span className="block" role="alert">The {id === 'C103' ? 'bed total' : 'released portions'} must meet the minimum group size.</span>}
    </label>}
    {'confirmedGroupMapping' in decision.data && <label className="flex items-start gap-2 sm:col-span-2">
      <input type="checkbox" className="mt-1" required disabled={!valid} checked={value.confirmedGroupMapping}
        onChange={e => onChange({ ...value, confirmedGroupMapping:e.target.checked })}/>
      I verified that every shared bunk in this group maps to the selected mixed dorm for the full stay.
    </label>}
    {(['serviceCode','assetCode','modelCode','mealCode','measureCode'] as const).map(key => !(key in decision.data) ? null :
      <label key={key} className="min-w-0 sm:col-span-2">{codeLabels[key]}
        <input required className={control} autoComplete="off" maxLength={40} spellCheck={false} autoCapitalize="off"
          aria-label={codeLabels[key]}
          value={value[key]} onChange={e => patch({ [key]:e.target.value })}/>
        <span className={muted}>Enter up to 40 characters. Use letters, digits, dots, underscores and hyphens.</span>
        {value[key] && !assetReference.test(value[key]) && <span role="alert" className="block">Start with a letter or digit and remove unsupported characters.</span>}
      </label>)}
    {decision.assetPeriod && <label className="flex items-start gap-2 sm:col-span-2">
      <input type="checkbox" className="mt-1" required disabled={!valid} checked={value.checkPeriodConfirmed}
        onChange={e => onChange({ ...value, checkPeriodConfirmed:e.target.checked })}/>
      I checked that the period is open, quantities and units match and no duplicate stock or asset operation has been recorded.
    </label>}
    {'approvedStart' in decision.data && <>
      <label className="min-w-0">Approved shoot start
        <input type="time" required className={control} value={value.approvedStart} onChange={e => patch({approvedStart:e.target.value})}/>
      </label>
      <label className="min-w-0">Approved shoot end
        <input type="time" required className={control} value={value.approvedEnd} onChange={e => patch({approvedEnd:e.target.value})}/>
        {value.approvedStart && value.approvedEnd && value.approvedEnd <= value.approvedStart &&
          <span role="alert">Choose a later end on the same day.</span>}
      </label>
    </>}
    {'approvedTime' in decision.data && <label className="min-w-0 sm:col-span-2">
      {id === 'C006' ? 'Authorised due time on the kit end date' : id === 'C009' ? 'Due time on the reservation return date' : id === 'C056' ? 'Approved pickup time' : 'Approved loan due time'}
      <input type="time" required className={control} value={value.approvedTime} onChange={e => patch({approvedTime:e.target.value})}/>
      <span className={muted}>Use site time on the date shown in the authorised record.</span>
    </label>}
    {(decision.assetHandoff || (decision.service && 'confirmedHandoff' in decision.data)) && <label className="flex items-start gap-2 sm:col-span-2">
      <input type="checkbox" className="mt-1" required disabled={!valid} checked={value.confirmedHandoff}
        onChange={e => onChange({ ...value, confirmedHandoff:e.target.checked })}/>
      {id === 'C360' ? 'I verified the local recipient and handling. The completed pick is ready for review only. No dispatch is authorised.'
        : 'I verified the local contact and the handoff details. No item will be released by this review.'}
    </label>}
    {id === 'C152' && <label className="flex items-start gap-2 sm:col-span-2">
      <input type="checkbox" className="mt-1" required disabled={!valid} checked={value.confirmedHandling}
        onChange={e => onChange({ ...value, confirmedHandling:e.target.checked })}/>
      I confirmed handling requirements with the recipient.
    </label>}
    {(!decision.asset && 'checkPeriodConfirmed' in decision.data) && <label className="flex items-start gap-2 sm:col-span-2">
      <input type="checkbox" className="mt-1" required disabled={!valid} checked={value.checkPeriodConfirmed}
        onChange={e => onChange({ ...value, checkPeriodConfirmed:e.target.checked })}/>
      I checked the accounting period is open and there is no duplicate release.
    </label>}
    {(!decision.handoff && !decision.vacancy && !decision.lookup && !decision.membership && !decision.support && 'confirmedPrivate' in decision.data) && <label className="flex items-start gap-2 sm:col-span-2">
      <input type="checkbox" className="mt-1" required disabled={!valid} checked={value.confirmedPrivate}
        onChange={e => onChange({ ...value, confirmedPrivate:e.target.checked })}/>
      <span>I approve sharing the selected private references for this review only.
        {['C031','C306','C437'].includes(id) && ' I approve sharing the listed model and serial information.'}
      </span>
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
