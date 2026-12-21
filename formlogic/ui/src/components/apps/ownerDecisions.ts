// Local decisions fill in facts the installed records cannot establish on their own.
// A decision only applies to one named mapping. It is not a grant or an app mutation.
const supplyRoutes = new Set([
  'C021', 'C037', 'C049', 'C074', 'C126', 'C129', 'C171', 'C190', 'C295', 'C328', 'C349', 'C375', 'C398',
]);

const handoffs = {
  visitor: new Set(['C064', 'C081', 'C094', 'C249', 'C323', 'C417', 'C425']),
  collection: new Set(['C016', 'C128', 'C198', 'C219', 'C395', 'C408']),
  courier: new Set(['C104', 'C107', 'C112', 'C124', 'C194', 'C238', 'C240', 'C347', 'C377', 'C427', 'C449']),
};
const supportRoutes = new Set(['C090', 'C200', 'C266', 'C272', 'C273', 'C275', 'C277', 'C287', 'C293', 'C448']);
const membershipRoutes = new Set(['C232', 'C310', 'C410', 'C411', 'C414']);
const slotRoutes = new Set(['C010', 'C011', 'C079', 'C080', 'C189', 'C383', 'C406']);
const productionRoutes = new Set(['C133', 'C135', 'C139', 'C140', 'C141', 'C291', 'C299', 'C343', 'C359']);
const traceRoutes = new Set([
  'C110', 'C115', 'C144', 'C147', 'C149', 'C150', 'C173', 'C369', 'C378', 'C114', 'C324', 'C364',
]);
const vacancyRoutes = new Set([
  'C183', 'C192', 'C205', 'C206', 'C225', 'C307', 'C350', 'C384', 'C391', 'C392', 'C399', 'C407', 'C412',
]);
const privateMatches: Record<string, string> = {
  C091: 'I verified this property and listing refer to the same inspection.',
  C370: 'I matched the site and crew shift for these swing windows.',
  C386: 'I checked both records refer to the same device.',
  C401: 'I matched the required skill to the selected role.',
  C186: 'I checked this route and the duration of the selected service.',
  C208: 'I matched the cancelled service to this available slot.',
};

export const decisionMatches: Record<string, string> = {
  ...privateMatches,
  C134: 'I matched this released bill of materials to the product and unit on the planned order.',
  C167: 'I verified the same work order and road section in both records.',
  C305: 'I matched this confirmed reservation to the scheduled hall session.',
  C413: 'I matched the grant round to this scheduled agenda item.',
  C435: 'I matched this acceptance scenario to the selected import mapping.',
};


export const code = /^[A-Za-z0-9][A-Za-z0-9_./-]{0,63}$/;
export const positive = /^[1-9][0-9]*$/;
const clock = /^(?:[01]\d|2[0-3]):[0-5]\d$/;
function validDay(day: string) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(day)) return false;
  const value = new Date(day + 'T00:00:00Z');
  return Number.isFinite(value.getTime()) && value.toISOString().startsWith(day);
}

export const emptyDecision = {
  evidenceRef: '', calendarDate: '', calendarStart: '', calendarEndDate: '', calendarEnd: '',
  schemaRevision: '', approvedCutTenths: '', approvedPartsQuantity: '', confirmed: false,
  travelMinutes: '', requiredLitres: '', availableUntil: '', confirmedWindow: false,
  durationMinutes: '', capacityCount: '', confirmedPrivate: false,
  collectorVerified: false, confirmedHandling: false, reviewedLanguage: '',
};
export type Draft = typeof emptyDecision;

export function validRouteNumber(text: string) {
  return positive.test(text) && Number(text) <= 1440;
}

export function ownerDecision(id: string, value: Draft) {
  const { evidenceRef, calendarDate, calendarStart, calendarEndDate, calendarEnd, confirmed } = value;
  const supply = supplyRoutes.has(id);
  const production = productionRoutes.has(id);
  const trace = traceRoutes.has(id);
  const restricted = Object.hasOwn(privateMatches, id);
  const visit = handoffs.visitor.has(id);
  const collection = handoffs.collection.has(id);
  const courier = handoffs.courier.has(id);
  const handoff = visit || collection || courier;
  const membership = membershipRoutes.has(id);
  const support = supportRoutes.has(id);
  const visitTime = id === 'C081' || id === 'C425';
  const slot = slotRoutes.has(id);
  const instant = id === 'C079' || id === 'C080';
  const vacancy = vacancyRoutes.has(id);
  const variable = id === 'C225' || id === 'C407';
  const short = vacancy || id === 'C186' || id === 'C208';
  const lookup = Object.hasOwn(decisionMatches, id);
  const window = id === 'C167' || id === 'C305';
  const calendar = window || id === 'C413';
  const data: Record<string, string | number | boolean> = {};
  let valid = true;
  if (membership || support) {
    Object.assign(data, { evidenceRef, confirmedPrivate: confirmed });
    valid = code.test(evidenceRef);
    if (id === 'C275') {
      data.reviewedLanguage = value.reviewedLanguage;
      valid &&= /^[a-z]{2,3}(?:-[A-Z]{2})?$/.test(value.reviewedLanguage);
    }
  }
  if (handoff) {
    Object.assign(data, { evidenceRef, confirmedPrivate: value.confirmedPrivate, confirmedHandoff: confirmed });
    if (id === 'C081') data.collectorVerified = value.collectorVerified;
    if (courier) Object.assign(data, { confirmedHandling: value.confirmedHandling, calendarStart });
    valid = code.test(evidenceRef) && (!courier || clock.test(calendarStart));
  }
  if (slot || visitTime) {
    Object.assign(data, { evidenceRef, calendarDate, calendarStart });
    if (slot) data.confirmedSlot = confirmed;
    valid = code.test(evidenceRef) && validDay(calendarDate) && clock.test(calendarStart);
    if (!instant) {
      data.calendarEnd = calendarEnd;
      valid &&= clock.test(calendarEnd) && calendarEnd > calendarStart;
    }
  } else if (vacancy) {
    const durationMinutes = Number(value.durationMinutes);
    const capacityCount = variable ? Number(value.capacityCount) : 1;
    Object.assign(data, { evidenceRef, calendarDate, calendarStart, durationMinutes, capacityCount,
      confirmedWindow: value.confirmedWindow, confirmedPrivate: value.confirmedPrivate, confirmedVacancy: confirmed });
    valid = code.test(evidenceRef) && validDay(calendarDate) && clock.test(calendarStart) &&
      positive.test(value.durationMinutes) && durationMinutes >= 10 && durationMinutes <= 480 &&
      (!variable || (positive.test(value.capacityCount) && capacityCount <= 1000));
  } else if (supply || production || trace) {
    data[production ? 'confirmedProduction' : trace ? 'confirmedTrace' : 'confirmedSupply'] = confirmed;
    if (id === 'C398' || id === 'C139') {
      const key = id === 'C139' ? 'approvedPartsQuantity' : 'approvedCutTenths';
      data[key] = Number(value[key]);
      valid = positive.test(value[key]) && Number(value[key]) <= 99999999;
    }
  } else if (lookup) {
    data.evidenceRef = evidenceRef;
    valid = code.test(evidenceRef);
    if (id === 'C134') data.effectiveOnRelease = confirmed;
    if (restricted) data.confirmedPrivate = confirmed;
    if (short) data.confirmedWindow = value.confirmedWindow;
    if (id === 'C186') {
      data.travelMinutes = Number(value.travelMinutes);
      data.requiredLitres = Number(value.requiredLitres);
      data.availableUntil = value.availableUntil;
      valid &&= validRouteNumber(value.travelMinutes) && validRouteNumber(value.requiredLitres) && clock.test(value.availableUntil);
    }
    if (id === 'C435') {
      data.approveSchema = confirmed;
      data.schemaRevision = Number(value.schemaRevision);
      valid &&= positive.test(value.schemaRevision) && Number.isSafeInteger(data.schemaRevision);
    }
    if (calendar) {
      Object.assign(data, { approveCalendar: confirmed, calendarDate, calendarStart });
      valid &&= validDay(calendarDate) && clock.test(calendarStart);
      if (window) {
        Object.assign(data, { calendarEndDate, calendarEnd });
        // Compare wall times only. The server enforces the IANA zone and source records.
        const start = Date.parse(calendarDate + 'T' + calendarStart + ':00Z');
        const end = Date.parse(calendarEndDate + 'T' + calendarEnd + ':00Z');
        valid &&= validDay(calendarEndDate) && clock.test(calendarEnd) && end > start &&
          end - start <= 86400000 && (id !== 'C305' || calendarEndDate === calendarDate);
      }
    }
  }
  const request = supply || trace || vacancy || production || slot || handoff || membership || support;
  const active = request || lookup;
  const blocked = active && (!valid || !confirmed || (short && !value.confirmedWindow) ||
    ((vacancy || handoff) && !value.confirmedPrivate) || (id === 'C081' && !value.collectorVerified) ||
    (courier && !value.confirmedHandling));
  return { active, supply, trace, production, request, slot, instant, lookup, restricted, short, window, calendar, vacancy, variable,
    visit, collection, courier, handoff, visitTime, membership, support,
    expiryLimit: short ? 300 : membership || support ? 86400 : null,
    needsZone: request || (lookup && id !== 'C435'),
    valid, blocked, data };
}
