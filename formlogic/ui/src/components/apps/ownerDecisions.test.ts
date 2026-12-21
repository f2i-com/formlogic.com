import { describe, expect, it } from 'vitest';
import { ownerDecision, emptyDecision, type Draft } from './ownerDecisions';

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
