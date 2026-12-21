export interface Recipe {
  ticket?:boolean;
  desk?:boolean;
  factoryLookup?:boolean;
  avSessions?:boolean;
  hallSessions?:boolean;
  title?:string;
  sourceLabel?:string;
  destinationLabel?:string;
  hireReview?:boolean;
  calendar?:boolean;
  ownerOnly?:boolean;
  requiresReviewer?:boolean;
  finance?:boolean;
  roster?:boolean;
  rosterShift?:boolean;
  media?:boolean;
  sourcing?:boolean;
  release?:boolean;
  privateFinance?:boolean;
  confirmSite?:boolean;
  lookup?:boolean;
  source: string; destination: string; consumes: string; provides: string;
  key: string; targetKey: string; actions: string[]; events: string[]; effect: string;
  fields: string[]; targetFields: string[];
}
export interface Installation {
  id: string; name: string; type: string; version: string; business: string | null;
  site: string; owner: string; installation: string; unavailable?: string;
}
export interface Connection {
  id: string; status: string; recipe: string; revision: number; source: string; destination: string;
  approvedAt: number; approvedBy: string; syncedAt: number | null;
}
export interface Overview {
  enabled: boolean; owner: boolean; flags: { read: boolean; write: boolean; events: boolean };
  instances: Installation[]; businesses: { id: string; label: string }[];
  optionalFields?: Record<string,string[]>;
  recipes: Record<string, Recipe>; links: Connection[]; linksNext?: string|null;
}
interface MappingItem { id: string; code: string; version?: number; completion_at?:string }
export interface Mapping { source: MappingItem; destination: MappingItem & { holding?: MappingItem } }
export interface Choice extends MappingItem { label: string; area?: string }
export interface Page<T> { rows: T[]; next: string | null }
export interface RoadBounds { start:number; end:number }
export interface AssessmentOptions {
  today:string;
  components:{id:string;code:string;label:string;version:number;fitment:string;fitmentVersion:number;removed:string}[];
  faults:{code:string;version:number}[];
}
export interface Preview {
  avFields?:string[] | null;
  hallFields?:string[] | null;
  assessment?:string[] | null;
  completionEvidence?:boolean;
  reviewFields?:Record<string,string|boolean|number|{utc:string;zone:string}> | null;
  road?:RoadBounds | null;
  ownerExport?:boolean;
  digest: string; revision: number; fields: string[]; targetFields: string[]; map: Mapping;
  site: string; effect: string; matched: number; new: number; ambiguous: number; skipped: number;
  incompatible: number; unit: string | null;
}
export interface RecordRow extends MappingItem {
  status: string; net_kg?: number; dispatch_date?: string; origin_shift_id?: string; current_shift_id?: string;
}
export interface Delivery {
  id: string; kind: string; code: string; receipt: string | null; attempts: number; quantityKg?: number; reviewToken?: string; sourceVersion?: number;
  resource_id: string; status: string; failure_code: string | null; retry_at: number | null; date: string | null;
}
export interface Inspection extends Page<RecordRow> {
  eventNext?:string | null;
  reportToken?:string | null;
  expiresAt?:number | null;
  map: Mapping; digest: string | null; site: string; owner: boolean; canPropose: boolean; asOf: number;
  events: Delivery[]; partial?: boolean;
  audit: { action: string; actor: string; trace_id: string; occurred_at: number }[];
  state: {
    ticketStatus?:string; subject?:string; priority?:string; category?:string;
    ticketCode?:string; ticketId?:string; retryAt?:number|null;
    serviceDue?:{date:string;days:number};
    road?:RoadBounds;
    assessmentEnabled?:boolean;
    assessment?:AssessmentOptions;
    localPriority?:string|null;
    requiresReviewer?:boolean;
    reviewerLabel?:string;
    financePeriod?:string;
    evidenceRef?:string;
    requestStatus?:'unsent'|'review'|'reviewed'|'rejected';
    avEnabled?:boolean;
    avSession?:{
      status:'ready'|'accepted'|'recover'|'delivered'; token:string; canBook:boolean;
      event_date?:string; session_date?:string; start_time:string; end_time:string; event_code?:string;
      title?:string; organiser_name?:string; attendee_count?:number; conferencing_platform?:string;
      prep_check_time?:string; checks?:string[];
    };
    hallEnabled?:boolean;
    hallSession?:{
      status:'ready'|'accepted'|'recover'|'delivered'; token:string; canBook:boolean;
      session_date:string; start_time:string; end_time:string; session_code?:string;
      groupCode?:string; title?:string; booking?:string|null;
    };
    sending?:boolean; decisionToken?:string|null; reason?:string|null;
    avStatus?:string; avSide?:'sender'|'receiver'; canRespond?:boolean;
    hireStatus?:string; hireSide?:'sender'|'receiver'; stock?:boolean; token?:string;
    firstDay?:string; lastDay?:string; quantity?:string; component?:string; kit?:string; zone?:string;
    loadRef?:string; eta?:{utc:string;zone:string}; booking?:string; failure?:string|null; attempts?:number;
    action?:string;
    references?: Record<string,string|boolean|number|{utc:string;zone:string}>[]; downtimeMinutes?:number; partial?:boolean;
    destinationOnly?:boolean; sourceRevision?:number; sourceApp?:string; reference?:Record<string,string>;
    relatedApp?: string; relatedRecipe?: string;
    actualKg?: number; openActions?: number; jobs?: { id: string; code: string; status: string; stage?: string }[];
    issues?: { id: string; status: string }[]; reviewCompletion?: boolean;
    standby?: { id: string; start_at: string; end_at: string; status: string }[];
    minutesByShift?: Record<string, number> | null;
  };
}

export function tonnes(kg: number) {
  if (!Number.isSafeInteger(kg)) return 'Unavailable';
  return (kg < 0 ? '−' : '') + Math.trunc(Math.abs(kg) / 1000) + '.' + String(Math.abs(kg) % 1000).padStart(3, '0') + ' t';
}

export type ReportRow = Pick<Delivery,'id'|'resource_id'|'kind'|'code'|'date'|'quantityKg'|'receipt'|'status'|'failure_code'>;
export interface ReconciliationPage {
  events: ReportRow[]; partial: boolean; expiresAt: number | null; asOf: number;
}

export function reconciliation(rows: ReportRow[]) {
  const net=rows.reduce((kg,r)=>r.status==='delivered' && !r.failure_code && r.quantityKg!=null
    ? kg+(r.kind==='docket.voided'?-r.quantityKg:r.quantityKg) : kg,0);
  return [
    ['Source','Document ID',rows.some(r=>r.kind==='road.requested')?'Road request ID':rows.some(r=>r.kind==='rebuild.requested')?'Rebuild ID':'Movement ID','Date','Quantity','State','Review','Trace'],
    ...rows.map(row => [row.code,row.resource_id,row.receipt ?? '',row.date ?? '',
      row.quantityKg == null ? '' : tonnes(row.kind==='docket.voided'?-row.quantityKg:row.quantityKg),row.status,row.failure_code ?? '',row.id]),
    ...(rows.some(r=>r.quantityKg!=null) ? [['Net dispatched','','','',tonnes(net),'Delivered','Verified entries shown only','']] : []),
  ];
}

export function reportCsv(rows: ReportRow[]) {
  return reconciliation(rows).map(row => row.map(value => {
    const safe = /^[\s]*[+=@-]/.test(value) ? "'" + value : value;
    return '"' + safe.replaceAll('"','""') + '"';
  }).join(',')).join('\r\n') + '\r\n';
}
