import { describe, expect, it } from 'vitest';
import { changeDecision, ownerDecision, emptyDecision, type Draft } from './ownerDecisions';

const confirmed: Draft = {
  ...emptyDecision, confirmed: true, confirmedPrivate: true, confirmedWindow: true,
  evidenceRef: 'SITE/2027-C4.01', calendarDate: '2030-10-05', calendarStart: '08:00',
  calendarEndDate: '2030-10-05', calendarEnd: '10:00', availableUntil: '16:30',
  travelMinutes: '30', requiredLitres: '100', capacityCount: '2', durationMinutes: '45',
  approvedPartsQuantity: '9', approvedCutTenths: '40', schemaRevision: '1',
};

const check = (id: string, values: Partial<Draft> = {}) => ownerDecision(id, { ...confirmed, ...values });

describe('route-specific owner decisions', () => {
  it('omits every unused field and keeps separate business decisions local to their own mapping', () => {
    expect(check('C001').data).toEqual({});
    expect(check('C134').data).toEqual({ evidenceRef: confirmed.evidenceRef, effectiveOnRelease: true });
    expect(check('C435').data).toEqual({ evidenceRef: confirmed.evidenceRef, approveSchema: true, schemaRevision: 1 });
    expect(check('C110').data).toEqual({ confirmedTrace: true });
    expect(check('C139').data).toEqual({ confirmedProduction: true, approvedPartsQuantity: 9 });
    expect(check('C398').data).toEqual({ confirmedSupply: true, approvedCutTenths: 40 });
    expect(check('C295').data).toEqual({ confirmedSupply: true });
  });

  it('requires matching dorm confirmation, sufficient capacity and a private group before C103 review', () => {
    const group = { minimumGroup:'5', instructionCount:'5', confirmedGroupMapping:true };
    expect(check('C103', group).blocked).toBe(false);
    for (const field of [{minimumGroup:'4'}, {instructionCount:'4'}, {instructionCount:'10000'},
      {minimumGroup:'6'}, {confirmedPrivate:false}, {confirmedGroupMapping:false}]) {
      expect(check('C103', { ...group, ...field }).blocked).toBe(true);
    }
    const changed = changeDecision({ ...confirmed, ...group }, { instructionCount:'9' });
    expect(changed.confirmedGroupMapping).toBe(false);
    expect(check('C341', group).data).not.toHaveProperty('confirmedGroupMapping');
  });

  it('requires an open period only on the matching release routes', () => {
    for (const id of ['C075','C146','C327','C164']) {
      expect(ownerDecision(id, confirmed, { release:true }).blocked).toBe(true);
      expect(ownerDecision(id, { ...confirmed, checkPeriodConfirmed:true }, { release:true }).blocked).toBe(false);
    }
    expect(ownerDecision('C418', confirmed, { release:true }).data).not.toHaveProperty('checkPeriodConfirmed');
  });

  it('scopes private receipt and print confirmations to the matching release', () => {
    for (const id of ['C176','C253','C260']) {
      expect(ownerDecision(id, { ...confirmed, confirmedPrivate:false }, { release:true }).blocked).toBe(true);
      expect(ownerDecision(id, confirmed, { release:true }).blocked).toBe(false);
      expect(check(id).data).not.toHaveProperty('confirmedPrivate');
    }
    expect(ownerDecision('C281', confirmed, { release:true }).data).not.toHaveProperty('confirmedPrivate');
  });

  it('only releases period and code fields on the exact asset routes', () => {
    const value = { ...confirmed, assetCode:'A-1', modelCode:'M3', checkPeriodConfirmed:true,
      confirmedHandoff:true, confirmedHandling:true };
    expect(check('C031', value).blocked).toBe(false);
    expect(check('C031', { ...value, modelCode:'A/1' }).blocked).toBe(true);
    expect(check('C306', { ...value, assetCode:'a'.repeat(41) }).blocked).toBe(true);
    expect(check('C306', value).data).not.toHaveProperty('modelCode');
    expect(check('C109', value).data).not.toHaveProperty('assetCode');
    expect(check('C152', { ...value, confirmedHandling:false }).blocked).toBe(true);
    expect(check('C109', { ...value, confirmedHandoff:false }).blocked).toBe(true);
    expect(check('C234', value).data).toEqual({ evidenceRef:value.evidenceRef, confirmedAsset:true, confirmedPrivate:true });
    expect(check('C130', { ...value, checkPeriodConfirmed:false }).blocked).toBe(true);
    expect(changeDecision(value).confirmedHandoff).toBe(false);
  });

  it('requires independent evidence, exact end dates and separate finance checks when requested', () => {
    const value = { ...confirmed, financePeriod:'2027-02-28', confirmedAccount:true, confirmedPeriodBoundary:true };
    const finance = { finance:true };
    expect(ownerDecision('C022', value, finance).data).toEqual({
      evidenceRef:value.evidenceRef, financePeriod:value.financePeriod, confirmedFinance:true,
    });
    expect(ownerDecision('C022', { ...value, financePeriod:'2027-02-29' }, finance).blocked).toBe(true);
    expect(ownerDecision('C022', { ...value, evidenceRef:'' }, finance).blocked).toBe(true);
    expect(ownerDecision('C111', { ...value, confirmedAccount:false }, finance).blocked).toBe(true);
    expect(ownerDecision('C431', { ...value, confirmedPeriodBoundary:false }, finance).blocked).toBe(true);
    const privateFinance = { ...finance, privateFinance:true };
    expect(ownerDecision('C433', { ...value, confirmedPrivate:false }, privateFinance).blocked).toBe(true);
    expect(ownerDecision('C433', value, privateFinance).blocked).toBe(false);
    expect(ownerDecision('C433', changeDecision(value), privateFinance).blocked).toBe(true);
    expect(ownerDecision('C433', value).data).toEqual({});
  });

  it('checks local transport times with separate handoff consent where requested', () => {
    expect(check('C193', { approvedTime:'17:30' }).blocked).toBe(true);
    expect(check('C193', { approvedTime:'17:30', confirmedHandoff:true }).blocked).toBe(false);
    expect(check('C056', { approvedTime:'24:00' }).blocked).toBe(true);
    expect(check('C056', { approvedTime:'00:00' }).blocked).toBe(false);
    expect(check('C056').data).not.toHaveProperty('confirmedHandoff');
    expect(check('C185').data).not.toHaveProperty('approvedTime');
    expect(changeDecision({ ...confirmed, confirmedHandoff:true },{ approvedTime:'09:00' }).confirmedHandoff).toBe(false);
  });

  it('requires local minute timestamps for released roster appointments only', () => {
    const shift = { roster:true, rosterShift:true };
    const interval = { ...confirmed, scheduledFor:'2026-10-01T09:00', scheduledEnd:'2026-10-01T10:00' };
    expect(ownerDecision('C030', interval, shift).blocked).toBe(false);
    for (const scheduledEnd of ['', interval.scheduledFor, '2026-10-01T08:00', '2026-10-01T25:00', '2026-10-02T09:15', '2026-11-31T08:00', '2026-10-01T09:30Z']) {
      expect(ownerDecision('C030', { ...interval, scheduledEnd }, shift).blocked).toBe(true);
    }
    expect(ownerDecision('C024', interval, { roster:true }).data).not.toHaveProperty('scheduledFor');
    expect(ownerDecision('C030', interval, shift).data).not.toHaveProperty('financePeriod');
  });

  it('restricts service instructions to the selected date, quantity and permitted category', () => {
    const instructionAt = '2030-03-09T12:15';
    expect(check('C019', { instructionAt, instructionCode:'mechanical' }).blocked).toBe(false);
    expect(check('C019', { instructionAt, instructionCode:'safety' }).blocked).toBe(true);
    expect(check('C051', { instructionPriority:'normal', instructionCode:'safety' }).blocked).toBe(false);
    expect(check('C051', { instructionPriority:'normal', instructionCode:'mechanical' }).blocked).toBe(true);
    expect(check('C051', { instructionPriority:'other', instructionCode:'safety' }).blocked).toBe(true);
    expect(check('C400', { instructionAt, instructionEnd:'2030-03-10T12:30' }).blocked).toBe(true);
    expect(check('C400', { instructionAt, instructionEnd:'2030-03-09T12:30' }).blocked).toBe(false);
    for (const instructionCount of ['0','5.0','1e1','10000']) expect(check('C143',{instructionCount}).blocked).toBe(true);
    expect(check('C143', { instructionCount:'9999' }).data.instructionCount).toBe(9999);
    expect(check('C222', { instructionCount:'2' }).data).not.toHaveProperty('instructionCount');
  });

  it('requires release evidence and scopes timing, privacy and ledger checks separately', () => {
    const release = {release:true};
    const scheduledFor = '2027-02-20T14:00';
    expect(ownerDecision('C025', confirmed, release).blocked).toBe(true);
    expect(ownerDecision('C025', { ...confirmed, scheduledFor }, release).blocked).toBe(false);
    expect(ownerDecision('C072', { ...confirmed, confirmedPrivate:false }, release).blocked).toBe(true);
    expect(ownerDecision('C164', confirmed, release).blocked).toBe(true);
    expect(ownerDecision('C164', { ...confirmed, checkPeriodConfirmed:true }, release).blocked).toBe(false);
    expect(ownerDecision('C368', { ...confirmed, scheduledFor, scheduledEnd:'2027-02-20T14:01' }, release).blocked).toBe(false);
    expect(ownerDecision('C368', { ...confirmed, scheduledFor, scheduledEnd:'2027-02-21T14:01' }, release).blocked).toBe(true);
    expect(ownerDecision('C052', { ...confirmed, scheduledFor }, release).data).toEqual({
      confirmedRelease:true, evidenceRef:confirmed.evidenceRef,
    });
    expect(ownerDecision('C281', confirmed).active).toBe(false);
    expect(check('C007', { approvedStart:'18:45', approvedEnd:'18:44' }).blocked).toBe(true);
    expect(check('C007', { approvedStart:'18:45', approvedEnd:'18:46' }).blocked).toBe(false);
    expect(check('C012', { serviceCode:'CON/01' }).blocked).toBe(true);
    expect(check('C012', { serviceCode:'CON-01' }).blocked).toBe(false);
  });

  it('requires exact approved amp and meal counts and respects the release threshold', () => {
    const instructionAt = '2030-10-02T15:30';
    for (const instructionCount of ['','0','1.2','10000']) {
      expect(check('C118', { instructionAt, instructionCount }).blocked).toBe(true);
      expect(check('C341', { minimumGroup:'5', instructionCount }).blocked).toBe(true);
    }
    expect(check('C118', { instructionAt, instructionCount:'1' }).blocked).toBe(false);
    expect(check('C118', { instructionAt, instructionCount:'9999' }).data.instructionCount).toBe(9999);
    expect(check('C341', { minimumGroup:'6', instructionCount:'5' }).blocked).toBe(true);
    expect(check('C341', { minimumGroup:'5', instructionCount:'5' }).blocked).toBe(false);
    expect(check('C341', { minimumGroup:'9999', instructionCount:'9999' }).blocked).toBe(false);
    expect(check('C341', { minimumGroup:'5', instructionCount:'11', confirmedPrivate:false }).blocked).toBe(true);
    expect(check('C416', { minimumGroup:'1000000' }).blocked).toBe(false);
  });

  it('blocks missing evidence, malformed references and non-integer revision identifiers', () => {
    for (const evidenceRef of ['', 'x'.repeat(65), '/starts-with-slash', 'name with spaces', 'account@example.test', '🔥']) {
      expect(check('C435', { evidenceRef }).blocked).toBe(true);
      expect(check('C208', { evidenceRef }).blocked).toBe(true);
      expect(check('C010', { evidenceRef }).blocked).toBe(true);
      expect(check('C192', { evidenceRef }).blocked).toBe(true);
    }
    expect(check('C435', { evidenceRef: 'a'.repeat(64) }).blocked).toBe(false);
    for (const schemaRevision of ['0','-1','1.2','1e3','9007199254740992']) {
      expect(check('C435', { schemaRevision }).blocked).toBe(true);
    }
  });

  it('accepts the distinct calendar contracts and rejects impossible or reversed windows', () => {
    expect(check('C167', { calendarEndDate:'2030-10-06', calendarEnd:'08:00' }).blocked).toBe(false);
    expect(check('C167', { calendarEndDate:'2030-10-06', calendarEnd:'08:01' }).blocked).toBe(true);
    expect(check('C305', { calendarEndDate:'2030-10-06', calendarEnd:'08:00' }).blocked).toBe(true);
    expect(check('C413', { calendarDate:'2031-02-29' }).blocked).toBe(true);
    expect(check('C413', { calendarStart:'24:01' }).blocked).toBe(true);
    expect(check('C189', { calendarEnd:'08:00' }).blocked).toBe(true);
    expect(check('C079').data).toEqual({ evidenceRef: confirmed.evidenceRef, calendarDate: '2030-10-05',
      calendarStart: '08:00', confirmedSlot: true });
    expect(check('C080').data).not.toHaveProperty('calendarEnd');
    expect(check('C189').data).not.toHaveProperty('calendarEndDate');
    expect(check('C413').data).not.toHaveProperty('calendarEnd');
  });

  it('keeps private and time-limited consents independent of slot capacity', () => {
    for (const id of ['C186','C208','C183','C192','C225','C407']) {
      expect(check(id).blocked).toBe(false);
      expect(check(id, { confirmed: false }).blocked).toBe(true);
      expect(check(id, { confirmedWindow: false }).blocked).toBe(true);
    }
    expect(check('C225', { confirmedPrivate:false }).blocked).toBe(true);
    expect(check('C407', { capacityCount:'1001' }).blocked).toBe(true);
    expect(check('C225', { capacityCount:'1000' }).data.capacityCount).toBe(1000);
    expect(check('C183', { capacityCount:'2' }).data.capacityCount).toBe(1);
    expect(check('C183', { durationMinutes:'9' }).blocked).toBe(true);
    expect(check('C183', { durationMinutes:'480' }).blocked).toBe(false);
    expect(check('C183', { durationMinutes:'481' }).blocked).toBe(true);
    expect(check('C186', { travelMinutes:'1441' }).blocked).toBe(true);
    expect(check('C186', { requiredLitres:'0' }).blocked).toBe(true);
    expect(check('C186', { availableUntil:'24:00' }).blocked).toBe(true);
    expect(check('C208').data).not.toHaveProperty('availableUntil');
  });

  it('separates local identity, privacy and handling consent from general handoff approval', () => {
    for (const id of ['C064', 'C081', 'C395', 'C104']) {
      const pair = { collectorVerified:true, confirmedHandling:true };
      expect(check(id, pair).blocked).toBe(false);
      expect(check(id, { ...pair, confirmedPrivate:false }).blocked).toBe(true);
      expect(check(id, { ...pair, confirmed:false }).blocked).toBe(true);
    }
    expect(check('C081').blocked).toBe(true);
    expect(check('C104').blocked).toBe(true);
    expect(check('C064').data).toEqual({ confirmedHandoff:true, confirmedPrivate:true, evidenceRef:confirmed.evidenceRef });
    expect(check('C395').data).not.toHaveProperty('calendarStart');
    expect(check('C104', { confirmedHandling:true }).data).not.toHaveProperty('calendarDate');
    expect(check('C425', { calendarEnd:'07:59' }).blocked).toBe(true);
  });

  it('restricts membership to a day and uses only the private confirmation and local evidence', () => {
    for (const id of ['C232','C310','C410','C411','C414']) {
      expect(check(id).expiryLimit).toBe(86400);
      expect(check(id).data).toEqual({ evidenceRef:confirmed.evidenceRef, confirmedPrivate:true });
      expect(check(id, { confirmed:false }).blocked).toBe(true);
      expect(check(id, { evidenceRef:'' }).blocked).toBe(true);
    }
    expect(check('C208').expiryLimit).toBe(300);
    expect(check('C189').expiryLimit).toBeNull();
  });

  it('requires individual courier handling checks on every additional dispatch review', () => {
    for (const id of ['C107','C112','C124','C347','C377','C427','C449']) {
      expect(check(id).blocked).toBe(true);
      const approval = check(id, { confirmedHandling:true });
      expect(approval.blocked).toBe(false);
      expect(approval.data).toEqual({ evidenceRef:confirmed.evidenceRef, confirmedPrivate:true,
        confirmedHandoff:true, calendarStart:'08:00', confirmedHandling:true });
    }
  });

  it('shares the reviewed language only for a translation and keeps local routing fields local', () => {
    for (const id of ['C090','C200','C266','C272','C273','C277','C287','C293','C448']) {
      expect(check(id).expiryLimit).toBe(86400);
      expect(check(id, { reviewedLanguage:'fr' }).data).toEqual({ evidenceRef:confirmed.evidenceRef, confirmedPrivate:true });
      expect(check(id, { confirmed:false }).blocked).toBe(true);
    }
    for (const reviewedLanguage of ['fr','fil','pt-BR','fil-PH']) {
      const decision = check('C275', { reviewedLanguage });
      expect(decision.blocked).toBe(false);
      expect(decision.data.reviewedLanguage).toBe(reviewedLanguage);
    }
    for (const reviewedLanguage of ['','FR','english','fr-fr','fr_CA','fr-01','en ']) {
      expect(check('C275', { reviewedLanguage }).blocked).toBe(true);
    }
  });

  it('requires a positive approved quantity for each numeric supply decision', () => {
    for (const text of ['0', '1.5', '1e3', '-1', '100000000']) {
      expect(check('C139', { approvedPartsQuantity: text }).blocked).toBe(true);
      expect(check('C398', { approvedCutTenths: text }).blocked).toBe(true);
    }
    expect(check('C139', { approvedPartsQuantity:'99999999' }).blocked).toBe(false);
    expect(check('C398', { approvedCutTenths:'1' }).blocked).toBe(false);
  });
});
