// Local decisions fill in facts the installed records cannot establish on their own.
// A decision only applies to one named mapping. It is not a grant or an app mutation.
import type { Recipe } from './workspaceModel';

type Instruction = {
  at?:string; end?:string; date?:string; count?:string; private?:boolean; check?:string;
};
const instructions: Record<string, Instruction> = {
  C008:{ at:'Garment cleaning deadline' },
  C019:{ at:'Estimated repair time', private:true, check:'I verified the fault code, unit, open period and absence of duplicates.' },
  C027:{ date:'Escalation due date', check:'I verified the pest escalation code.' },
  C051:{ check:'I verified the common property defect and priority.' },
  C087:{ check:'I verified the final fixture condition.' },
  C095:{ check:'I confirm the reserved staging piece, room and scheduled delivery appointment match the same property and date.' },
  C118:{ at:'Arrival time on the allocated setup date', count:'Approved power load in amps',
    check:'I confirmed the exact approved amps for this pitch. Arrival is inside the allocated setup window and no later than the shift start.' },
  C103:{ private:true, count:'Authorised bed total',
    check:'I approve release of this group total and dates only. I verified the private group block and bed capacity.' },
  C341:{ private:true, count:'Released portions for confirmed meal selections',
    check:'I verified this exact total against confirmed enrolments and the matching future dining group. I release portions for this scheduled meal only.' },
  C320:{ check:'I verified the damage record on the signed handover.' },
  C332:{ private:true, check:'I confirmed the final observation is authorised for review as a common property defect.' },
  C416:{ private:true, check:'I verified the latest issued wedding total for the matching hall date.' },
  C093:{ at:'Checkout time on the departure date', count:'Requested linen packs' },
  C096:{ date:'Voucher visit date during the stay', count:'Consenting participants' },
  C097:{ at:'Collection deadline', count:'Measured units of the returned item on the collection sheet',
    check:'I matched the quantity to the selected linen SKU on this property pack.' },
  C106:{ date:'Unclaimed bag declaration date', private:true },
  C143:{ count:'Approved planting quantity' },
  C182:{ at:'Grooming time during the stay' },
  C207:{ date:'Sample due date' },
  C211:{ at:'Alteration deadline on or before the garment due date', private:true },
  C222:{ check:'I verified the selected item of match gear is available.' },
  C338:{ at:'Storage pickup time on the departure date', count:'Declared bags', private:true },
  C351:{ date:'Stem delivery due date', count:'Ordered stems' },
  C397:{ date:'Sample cleaning deadline' },
  C400:{ at:'Instrument request starts', end:'Instrument request ends', private:true,
    check:'I verified the requested interval for a single selected instrument.' },
};
export const defectPriorities = ['low','normal','high','urgent'];
const defects = ['structural','plumbing','electrical','safety','surface','other'];
const faults = ['mechanical','electrical','structural','other'];

const releaseTimes: Record<string, string> = {
  C025:'Board revision issue time', C178:'Approval time', C179:'Meter reading time',
  C199:'Delivery signature time', C215:'Competency expiry', C368:'Conflict start',
};
const serviceHandoffs = new Set(['C046','C060','C196','C013','C017','C322','C185','C191','C193','C360']);
const serviceRoutes = new Set([
  ...serviceHandoffs, 'C007','C009','C012','C033','C083','C331', 'C056','C195','C213','C068','C330',
  'C065','C082','C169','C188','C197','C233','C278','C289','C297','C445','C212','C216','C131',
  'C290','C066','C172','C201','C242','C274','C279',
]);
const financeChecks: Record<string,[string,string]> = {
  C034:['confirmedFinish','This approved room finish code, exact area and line price match the current schedule.'],
  C380:['confirmedCurrency','I verified this approved proposal used AUD at acceptance.'],
  C003:['confirmedCost','I verified the independently approved hire charge for internal costing of this job only.'],
  C132:['confirmedHandoff','I verified payment and the local collector. The item has not been released.'],
  C163:['confirmedMeasurement','I checked the exact tonne rate, period and source measurement and ruled out external duplicates.'],
  C166:['confirmedMeasurement','I checked the exact tonne rate, period and source measurement and ruled out external duplicates.'],
  C170:['confirmedCurrency','I confirmed the currency was AUD when the claim was approved.'],
  C286:['confirmedLabour','I checked this entry and its timesheet and ruled out duplicate costs.'],
  C302:['confirmedAggregate','I verified the final completed monthly cohort includes at least two jobs for the exact tagged service on this draft quote.'],
};
const assetRegistrations = new Set(['C031','C306','C311','C336','C372','C437']);
const assetMovements = new Set([...assetRegistrations,'C006','C070','C231','C267','C288','C130','C373','C381','C404']);
const assetHandoffs = new Set(['C109','C113','C116','C122','C123','C353','C152']);
const assetRoutes = new Set([...assetMovements,...assetHandoffs,'C181','C234','C296']);
export const assetReference = /^[A-Za-z0-9][A-Za-z0-9_.-]{0,39}$/;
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

function localMinute(value: string) {
  return value.length === 16 && value[10] === 'T' && validDay(value.slice(0,10)) && clock.test(value.slice(11));
}

const unconfirmed = {
  confirmed:false, confirmedPrivate:false, confirmedWindow:false, collectorVerified:false,
  confirmedHandling:false, confirmedHandoff:false, checkPeriodConfirmed:false,
  confirmedGroupMapping:false, confirmedAccount:false, confirmedPeriodBoundary:false, confirmedScope:false,
};
export const emptyDecision = {
  ...unconfirmed,
  instructionPriority:'', instructionAt:'', instructionEnd:'', instructionDate:'', instructionCount:'', instructionCode:'',
  approvedStart:'', approvedEnd:'', serviceCode:'', scheduledFor:'', scheduledEnd:'', approvedTime:'', approvedChargeMinor:'', financePeriod:'', assetCode:'', modelCode:'', mealCode:'', measureCode:'', minimumGroup:'',
  evidenceRef: '', calendarDate: '', calendarStart: '', calendarEndDate: '', calendarEnd: '',
  schemaRevision: '', approvedCutTenths: '', approvedPartsQuantity: '',
  travelMinutes: '', requiredLitres: '', availableUntil: '',
  durationMinutes: '', capacityCount: '',
  reviewedLanguage: '',
};
export type Draft = typeof emptyDecision;

export function changeDecision(value: Draft, changes: Partial<Draft> = {}): Draft {
  return { ...value, ...unconfirmed, ...changes };
}

export function validRouteNumber(text: string) {
  return positive.test(text) && Number(text) <= 1440;
}

export function ownerDecision(id: string, value: Draft, recipe?: Pick<Recipe,'finance' | 'privateFinance' | 'roster' | 'rosterShift' | 'media' | 'sourcing' | 'release'>) {
  const asset = assetRoutes.has(id);
  const assetPeriod = assetMovements.has(id);
  const registration = assetRegistrations.has(id);
  const assetHandoff = assetHandoffs.has(id);
  const codes = id === 'C019' ? faults : id === 'C051' ? defects : undefined;
  const instruction = Object.hasOwn(instructions, id) ? instructions[id] : undefined;
  const release = recipe?.release === true;
  const releaseTime = release ? releaseTimes[id] : undefined;
  const roster = recipe?.roster === true;
  const rosterShift = roster && recipe?.rosterShift === true;
  const media = recipe?.media === true;
  const sourcing = recipe?.sourcing === true;
  const privateMedia = media && id !== 'C252';
  const service = serviceRoutes.has(id);
  const finance = recipe?.finance === true;
  const financeCheck = finance ? financeChecks[id] : undefined;
  const privateFinance = finance && recipe?.privateFinance === true;
  const periodBoundary = finance && (id === 'C431' || id === 'C433');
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
  if (instruction) {
    Object.assign(data, { evidenceRef, confirmedSupplemental:confirmed });
    valid = code.test(evidenceRef);
    if (instruction.private) data.confirmedPrivate = value.confirmedPrivate;
    if (id === 'C103') data.confirmedGroupMapping = value.confirmedGroupMapping;
    if (instruction.date) {
      data.instructionDate = value.instructionDate;
      valid &&= validDay(value.instructionDate);
    }
    if (instruction.at) {
      data.instructionAt = value.instructionAt;
      valid &&= localMinute(value.instructionAt);
    }
    if (instruction.end) {
      data.instructionEnd = value.instructionEnd;
      valid &&= localMinute(value.instructionEnd) && value.instructionEnd > value.instructionAt &&
        value.instructionEnd.slice(0,10) === value.instructionAt.slice(0,10);
    }
    if (instruction.count) {
      data.instructionCount = Number(value.instructionCount);
      valid &&= positive.test(value.instructionCount) && data.instructionCount <= 9999;
    }
    if (codes) {
      data.instructionCode = value.instructionCode;
      valid &&= codes.includes(value.instructionCode);
    }
    if (id === 'C051') {
      data.instructionPriority = value.instructionPriority;
      valid &&= defectPriorities.includes(value.instructionPriority);
    }
  }
  if (release) {
    Object.assign(data, { evidenceRef, confirmedRelease:confirmed });
    valid = code.test(evidenceRef);
    if (['C072','C176','C199','C215','C253','C260'].includes(id)) data.confirmedPrivate = value.confirmedPrivate;
    if (['C075','C164','C146','C327'].includes(id)) data.checkPeriodConfirmed = value.checkPeriodConfirmed;
    if (releaseTime) {
      data.scheduledFor = value.scheduledFor;
      valid &&= localMinute(value.scheduledFor);
    }
    if (id === 'C368') {
      data.scheduledEnd = value.scheduledEnd;
      valid &&= localMinute(value.scheduledEnd) && value.scheduledEnd > value.scheduledFor &&
        value.scheduledEnd.slice(0,10) === value.scheduledFor.slice(0,10);
    }
  }
  if (media || sourcing) {
    Object.assign(data, { evidenceRef });
    if (sourcing || privateMedia) data.confirmedPrivate = value.confirmedPrivate;
    if (sourcing || !privateMedia) data.checkPeriodConfirmed = value.checkPeriodConfirmed;
    data[media ? 'confirmedMedia' : 'confirmedSourcing'] = confirmed;
    valid = code.test(evidenceRef);
  }
  if (service || roster) {
    Object.assign(data, { evidenceRef, confirmedPrivate:value.confirmedPrivate });
    data[roster ? 'confirmedRoster' : 'confirmedServiceReview'] = confirmed;
    valid = code.test(evidenceRef);
    if (rosterShift) {
      const { scheduledFor, scheduledEnd } = value;
      Object.assign(data, { scheduledFor, scheduledEnd });
      valid &&= localMinute(scheduledFor) && localMinute(scheduledEnd) && scheduledEnd > scheduledFor &&
        scheduledEnd.slice(0,10) === scheduledFor.slice(0,10);
    }
    if (serviceHandoffs.has(id)) data.confirmedHandoff = value.confirmedHandoff;
    if (id === 'C007') {
      const { approvedStart, approvedEnd } = value;
      Object.assign(data,{ approvedStart, approvedEnd });
      valid &&= clock.test(approvedStart) && clock.test(approvedEnd) && approvedEnd > approvedStart;
    }
    if (id === 'C012') {
      data.serviceCode = value.serviceCode;
      valid &&= assetReference.test(value.serviceCode);
    }
    if (id === 'C009' || id === 'C056' || id === 'C193') {
      data.approvedTime = value.approvedTime;
      valid &&= clock.test(value.approvedTime);
    }
    if (id === 'C242') {
      data.mealCode = value.mealCode;
      valid &&= assetReference.test(value.mealCode);
    }
    if (id === 'C445') {
      data.measureCode = value.measureCode;
      valid &&= assetReference.test(value.measureCode);
    }
  }
  if (['C103','C242','C341','C416'].includes(id)) {
    data.minimumGroup = Number(value.minimumGroup);
    valid &&= positive.test(value.minimumGroup) && data.minimumGroup >= 5 &&
      data.minimumGroup <= (id === 'C341' || id === 'C103' ? Number(value.instructionCount) : 1000000);
  }
  if (asset) {
    Object.assign(data, { evidenceRef, confirmedAsset: confirmed, confirmedPrivate: value.confirmedPrivate });
    valid = code.test(evidenceRef);
    if (id === 'C006') {
      data.approvedTime = value.approvedTime;
      valid &&= clock.test(value.approvedTime);
    }
    if (assetPeriod) data.checkPeriodConfirmed = value.checkPeriodConfirmed;
    if (registration) {
      data.assetCode = value.assetCode;
      valid &&= assetReference.test(value.assetCode);
      if (id === 'C031') {
        data.modelCode = value.modelCode;
        valid &&= assetReference.test(value.modelCode);
      }
    }
    if (assetHandoff) data.confirmedHandoff = value.confirmedHandoff;
    if (id === 'C152') data.confirmedHandling = value.confirmedHandling;
  }
  if (finance) {
    Object.assign(data, { evidenceRef, confirmedFinance: confirmed, financePeriod: value.financePeriod });
    if (financeCheck) data[financeCheck[0]] = value.confirmedScope;
    if (privateFinance) data.confirmedPrivate = value.confirmedPrivate;
    if (id === 'C111') data.confirmedAccount = value.confirmedAccount;
    if (periodBoundary) data.confirmedPeriodBoundary = value.confirmedPeriodBoundary;
    valid = code.test(evidenceRef) && validDay(value.financePeriod);
    if (id === 'C003') {
      data.approvedChargeMinor = Number(value.approvedChargeMinor);
      valid &&= positive.test(value.approvedChargeMinor) && data.approvedChargeMinor <= 99999999;
    }
  }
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
  const request = release || !!instruction || media || sourcing || roster || service || finance || asset || supply || trace || vacancy || production || slot || handoff || membership || support;
  const active = request || lookup;
  const blocked = active && (!valid || !confirmed || Object.values(data).some(item => item === false));
  return { active, supply, trace, production, request, slot, instant, lookup, restricted, short, window, calendar, vacancy, variable,
    release, releaseTime, codes, instruction, asset, assetPeriod, registration, assetHandoff, finance, privateFinance, periodBoundary, financeCheck, service, roster, rosterShift, media, sourcing, privateMedia,
    visit, collection, courier, handoff, visitTime, membership, support,
    expiryLimit: short ? 300 : membership || support ? 86400 : null,
    needsZone: request || (lookup && id !== 'C435'),
    valid, blocked, data };
}
