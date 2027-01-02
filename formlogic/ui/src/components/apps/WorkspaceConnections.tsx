import { useEffect, useId, useRef, useState } from 'react';
import { Link, useLocation } from 'react-router-dom';
import { BusinessConnections } from './BusinessConnections';
import { RoomReview } from './RoomReview';
import { HireReview } from './HireReview';
import { RoadRequestReview } from './RoadRequestReview';
import { AvSessionReview } from './AvSessionReview';
import { HallSessionReview } from './HallSessionReview';
import { TicketDecision } from './TicketDecision';
import { ReviewerPicker, ReviewerAddress, type Reviewer } from './ReviewAssignment';
import { changeDecision, decisionMatches, emptyDecision, ownerDecision } from './ownerDecisions';
import { dutyRequests, needsInstalledSuite } from './workspaceSetup';
import { OwnerDecisionFields } from './OwnerDecisionFields';
import { ServiceDue } from './ServiceDue';
import { RebuildApproval } from './RebuildApproval';
import { ArrowRight, Check, ChevronRight, Database, Link2, ShieldCheck } from 'lucide-react';
import { printReportDocument } from '../app-runtime/reportPrint';
import { NOTHING, writeQuery } from '../data/address';
import { softnWorkspacePath } from '../../lib/hostedAppPaths';
import { api } from '../../lib/api';
import { measurePilot } from '../../lib/pilotMetrics';
import { reconciliation, reportCsv, tonnes } from './workspaceModel';
import type { SuiteDecision } from '../../lib/suites';
import type { Choice, Connection, Inspection, Installation, Overview, Page, Preview, Recipe, ReconciliationPage, ReportRow } from './workspaceModel';

const primary = 'inline-flex min-h-10 items-center justify-center gap-2 rounded-lg bg-primary-700 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-800 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-offset-2';
const action = 'inline-flex min-h-10 items-center justify-center gap-2 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-800 hover:bg-slate-100 disabled:opacity-50 dark:border-slate-600 dark:bg-slate-800 dark:text-slate-100 dark:hover:bg-slate-700';
const control = 'mt-1 block min-h-10 w-full min-w-0 rounded-lg border border-slate-300 bg-white px-3 text-sm dark:border-slate-600 dark:bg-slate-950';
const panel = 'rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-900';
const muted = 'text-sm leading-6 text-slate-600 dark:text-slate-300';
const labels: Record<string,string> = {
  C004:'Reserve internal equipment', C005:'Courier handoff',
  C269:'Visible import errors',
  C035:'Array cleaning history', C187:'Current stable assignment', C259:'Recorded take references',
  C342:'Referral partner listings', C432:'Hosting renewal dates',
  C062:'Gate arrival', C089:'Room AV check', C321:'Delivery proof', C362:'Calibration status',
  C028:'Next routine visit', C184:'Horse lesson commitment', C202:'Chair occupancy',
  C209:'Released chair block', C415:'Venue closure',
  C078:'Fitted component', C098:'Confirmed tour', C101:'Return sailing',
  C041:'Current issued drawings', C071:'Pool vehicle', C151:'Irrigation meter', C174:'Reusable furniture', C210:'Sample return date',
  C157:'Rebuild completion review', C158:'Recorded downtime', C160:'Road inspections', C371:'Fitted components',
  C001:'Hire fleet lookup', C153:'Shift plant lookup', C154:'Rebuild machine lookup', C155:'Standby asset lookup',
  rebuild:'Component rebuilds', standby:'Equipment standby', road:'Haul road issues', stockpile:'Outbound stock transfer',
};
const lookupLabels:Record<string,[string,string]>={
  C004:['Confirmed reservation and kit component','Internal equipment asset'],
  C005:['Ready delivery load','Matching courier consignment'],
  C269:['Reviewed import','Scenario with a current outcome'],
  C035:['Cleaning site','Solar site'], C187:['Boarded horse','Lesson horse'], C259:['Voice take','Studio take'],
  C342:['Referral operator','Travel supplier'], C432:['Hosting client code','Retainer client code'],
  C062:['Arrived outbound booking','Same-day departure'], C089:['Confirmed meeting','Operational AV room'], C321:['Final delivery','Freight consignment'],
  C362:['Calibrated gauge','Registered asset'],
  C028:['Scheduled visit','Active service agreement'], C184:['Assigned lesson','Boarded horse'],
  C202:['Completed chair session','Matching rental block'], C209:['Released rental block','Available barber chair'],
  C415:['Room closure','Conference room'],
  C078:['Installed component','Delivered item'], C098:['Confirmed booking','Tour activity'],
  C101:['Open sailing','Cruise service'],
  C041:['Drawing project','Builder project'], C071:['Pool vehicle','Tyre vehicle by external code'],
  C151:['Irrigation meter','Utility water meter'], C174:['Salvage tag','Furniture product'], C210:['Loaned sample','Garment'],
};
const feedback: Record<string,string> = {
  slot_required:'Enter the approved date, site time and decision reference.',
  invalid_quantity:'Check the quantity against the selected item and unit.',
  unapproved_demand:'Confirm the required quantity and check whether any parts have already been issued.',
  unit_mismatch:'Choose a receiving record with the same unit.',
  existing_trace_reference:'Check the existing trace record before requesting another review.',
  missing_duration:'Select a service with a recorded duration.',
  outside_schedule:'Check that the requested time is within the approved schedule.',
  slot_conflict:'The selected time overlaps an existing commitment. Check the calendar in both apps.',
  capacity_unavailable:'Check the number of available places against the source record.',
  stale_release:'The approval has changed or expired. Verify availability and review again.',
  mapping_changed:'A selected record changed. Refresh the review and match the two records again.',
  missing_mapping:'Select a current matching record in each app.',
  invalid_zone:'Use a valid site time zone such as Australia/Sydney or UTC.',
  evidence_required:'Enter the local decision reference. Use a code without names or spaces.',
  private_confirmation_required:'Review the limited information to be shared before confirming.',
  window_confirmation_required:'Confirm the vacancy and choose an end time within five minutes.',
  route_window_required:'Check travel time, required litres and when this route must finish.',
  approved_cut_required:'Enter a cut length greater than available fabric. The shortage must be a whole number of metres.',
  schema_revision_mismatch:'The rule revision has changed. Check the version in the receiving code.',
  evidence_reference_required:'Enter the local decision reference. Use a code without names or spaces.',
  schema_approval_required:'Check the validation rule and approve the selected revision.',
  schema_revision_required:'Enter the current revision number from the receiving code.',
  effective_date_unresolved:'Check when this revision takes effect under the business policy.',
  calendar_required:'Enter the approved local dates and times and confirm them for this pair.',
  invalid_calendar:'Check the local time zone, dates and times against both records.',
  service_match_required: 'Check that the service record belongs to this local agreement.',
  service_term_required: 'The service and due date must both fall inside the current agreement term.',
  agreement_unavailable: 'Check the current agreement and any existing notices on this due date.',
  departure_day_required: 'Match the booking to a departure on the same local day.',
  gate_handoff_required: 'Confirm the gate booking and choose when the handoff will end.',
  ambiguous_time: 'The local clock time occurs twice. Verify the gate record in the source app.',
  ticket_subject_required: 'Check the support client and choose an access end time before previewing.',
  classification_required: 'Confirm this specific failed equipment check relates to IT hardware.',
  manual_ticket: 'An existing ticket has this code. Check the IT Support inbox.',
  ticket_rejected: 'IT Support declined this ticket. Recheck the client and its primary contact.',
  expiry_required:'Choose when the hire connection should expire.',
  reservation_conflict:'Check internal stock availability and the approved mapping before retrying.',
  retry_later:'Refresh the request after the retry delay. Check the equipment app before trying again.',
  orphan_receipt:'A booking may already exist. Reconcile the original request with the equipment owner.',
  report_changed: 'The report changed. Refresh the queue and check the entries before exporting.',
  export_unavailable: 'Export unavailable. Refresh the queue before trying again.',
  invalid_cursor: 'This page has expired. Return to the latest entries.',
  period_confirmation_required: 'Confirm the current calibration period and choose an end date for access.',
  invalid_instant: 'Check the site time zone and choose an unambiguous local time.',
  invalid_window: 'Check the date, start, end and duration against both calendars.',
  out_of_term: 'Choose a record inside the matching agreement, block or conference dates.',
  chair_conflict: 'A rental, appointment or current session may use this chair. Refresh both calendars.',
  chair_expiry_required: 'Choose an access end time no later than the start of this released block.',
  room_capacity: 'The booking exceeds this AV room’s capacity.',
  room_conflict: 'An AV event already uses this room during the booking. Check the room calendar.',
  cross_site: 'Choose installations configured for the same site.',
  cross_business: 'This app already belongs to another business.',
  exact_code_required: 'No exact match. Check both codes, including leading zeros.',
  site_confirmation_required: 'Confirm that both installations cover this one site.',
  mapping_ambiguous: 'More than one matching code. Resolve duplicates in the source app before trying again.',
  mapping_missing: 'No permitted record matches this code. Check the original record.',
  suite_review_required: 'Review this connection from its installed business suite.',
  setup_required: 'Complete setup in both apps first.',
  already_reviewed: 'A decision has already been recorded for this request.',
  checklist_unavailable: 'Select a published checklist with no other active run on that day.',
  schedule_required: 'Check the date, local time and source schedule. Choose a future time at this site.',
  expiry_and_zone_required: 'Enter an access end time and a valid site time zone.',
  space_unavailable: 'This space is already in use or closed during the requested time.',
  hall_window: 'Choose a future session that starts and ends on the same day, by 23:59 local time.',
  hall_group: 'Check the active regular group code in Community Hall Bookings, then refresh.',
  av_details: 'Check the event title, organiser, platform and attendee count in the AV app.',
  av_capacity: 'This attendee count exceeds the mapped room capacity.',
  av_checklist: 'Check the AV room checklist. Use up to 15 distinct plain text checks.',
  av_conflict: 'Refresh to check the AV room, event and receipt before trying again.',
  hall_title: 'Enter a title with unaccented English letters, numbers, spaces and basic punctuation only.',
  hall_pending: 'The hall may have saved this session. Refresh to check for its receipt before retrying.',
  hall_conflict: 'Check the hall schedule and active group. Refresh to verify availability before trying again.',
  stale_preview: 'The proposal changed. Review a new preview before confirming.',
  invalid_units: 'The pilot supports whole kilograms or tonnes stored as whole kilograms.',
  stale_record: 'The record changed. Refresh and check its latest version.',
  reviewed_request_required: 'Review the original assessment request before linking a completion.',
  reviewer_changed: 'Membership changed. Check both apps and request fresh approval.',
  independent_reviewer_required: 'Choose an eligible member other than yourself.',
  finance_approval_required: 'The reviewer must check the evidence against the original proposal.',
  period_required: 'Choose the accounting period end.',
  reviewer_required: 'Select an eligible independent reviewer.',
  reviewer_unavailable: 'Refresh reviewers and check the member’s permissions in both apps.',
  reviewer_mismatch: 'Only the assigned reviewer can respond to this request.',
  manual_approval_required: 'Check the evidence against this proposal first.',
  owner_review_required: 'Only the owner can review this connection.',
  calendar_unavailable: 'The matching shift calendar is incomplete or ambiguous. Confirm the shift in both apps.',
  open_interval: 'An event is still open. No final duration is available yet.',
  fields_required: 'Select the required fields for this operation.',
  grant_expired: 'Access has expired. Check the end date and preview a new link.',
  dispatch_pending: 'The dispatch may already be posted. Reconcile its receipt before requesting a return.',
  void_before_post: 'Voided before posting. The pending transfer was cancelled and no return is needed.',
  reviewer_declined: 'Declined by the reviewer.',
  duplicate: 'The reviewer identified a duplicate.',
  incorrect_mapping: 'Check the mapping before creating a new request.',
  incorrect_quantity: 'Check the quantity in the original document.',
  unauthorised: 'The reviewer could not confirm authority for this request.',
  missing_dispatch: 'No approved dispatch exists. Reconcile the original docket first.',
  manual_movement: 'A movement with this reference already exists. Reconcile it manually.',
  invalid_assessment:'Select an eligible removed core, opening date and fault choice.',
  stale_component:'This serial or its fitment history changed. Refresh and choose an eligible core.',
  stale_fault:'The local fault list changed. Refresh and check the selected code.',
  receiver_required:'Open Component Rebuilds to select and approve the serial.',
  assessment_rejected:'The workshop rejected this assessment. Review the serial and fault in Component Rebuilds.',
  completion_consent_required:'Approve sharing the recorded completion time to continue.',
  invalid_road_details: 'Choose a road defect, severity and a whole number of metres inside the section.',
  request_rejected: 'The road app declined this request. Check its section and request details.',
  manual_request: 'An existing road request has this reference. Reconcile it in the road app.',
  ack_pending: 'Already posted in the receiving app. Retry delivery to confirm the receipt.',
  receipt_conflict: 'The receiving record does not match the receipt. Check both apps before continuing.',
  receipt_missing: 'The original receiving record is unavailable. Check both apps before continuing.',
  destination_unavailable: 'The receiving app is unavailable. Retry after the displayed time.',
  period_unavailable: 'The approved stock period changed or is unavailable. Check the date and request fresh approval.',
  not_permitted: 'The current account does not have access to both apps.',
  confirmation_required: 'Review the current permissions and confirm again.',
  authority_conflict: 'This reference already has an authority. Check the existing link.',
  pause_before_remap: 'Pause the existing link before changing it.',
};
function message(code?: string) { return code && feedback[code] || 'Connection unavailable. Refresh and verify both installations and access rights.'; }
function date(seconds: number) { return new Date(seconds*1000).toLocaleString(); }

function Picker({app, business, recipe, instance, name, onChange, value, load}: {
  business:string; recipe:string; load?:string;
  app:string; instance:string; name:string; onChange:(id:string)=>void; value:string;
}) {
  const [items,setItems]=useState<Choice[]>([]);
  const [next,setNext]=useState<string|null>(null);
  const [error,setError]=useState('');
  const [cursor,setCursor]=useState('');
  const [loading,setLoading]=useState(true);
  const [attempt,retry]=useState(0);
  useEffect(()=>{
    let active=true;
    void api.workspace<Page<Choice>>(app,{operation:'choices',instance,business,recipe,cursor,...(load?{reference:load}:{})}).then(result=>{
      if (!active) return;
      setLoading(false);
      if (!result.data) {setError(message(result.code));return;}
      const {rows,next}=result.data;
      setItems(old=>cursor?[...old,...rows]:rows);
      setNext(next);
    });
    return ()=>{active=false;};
  },[app,instance,business,recipe,cursor,attempt,load]);
  return <div className="min-w-0">
    <label>{name}<select required value={value} onChange={e=>onChange(e.target.value)} className={control}>
      <option value="">{loading?'Loading…':items.length?'Choose a record':'No eligible live records'}</option>
      {items.map(i=><option value={i.id} key={i.id}>{[...new Set([i.code,i.label,i.area,i.id].filter(Boolean))].join(' · ')}</option>)}
    </select></label>
    {next && !error && <button type="button" disabled={loading} className={action} onClick={()=>{setCursor(next);setLoading(true);}}>More records</button>}
    {error && <button type="button" className={action} onClick={()=>{setError('');setLoading(true);retry(a=>a+1);}}>Retry records</button>}
    {error && <p role="alert">{error}</p>}
  </div>;
}

// Keep in sync with WorkspaceService::recipeFamily. These recipes still name the older family of an app.
const olderFamily:Record<string,Record<string,string>>={
  kitHire:{C002:'hire',C003:'hire',C248:'hire',C303:'hire',C304:'hire'},
  shift:{C370:'FL-111'},weighbridge:{C163:'FL-112'},rebuild:{C164:'FL-113'},stockpile:{C166:'FL-115'},
  road:{C167:'FL-116',C373:'FL-116'},standby:{C167:'FL-117'},
};
const recipeFamily=(key:string,type='')=>olderFamily[type]?.[key]??type;

// Keep in sync with WorkspaceService::matchesReceiver. The kit-hire depot also supports register lookups.
function acceptsReceiver(key:string, contract:Recipe, item:Installation) {
  return recipeFamily(key,item.type)===contract.destination || (key==='C001' && contract.source==='register' &&
    contract.destination==='hire' && item.type==='kitHire');
}

function SuitePlan({app,overview,choose}:{app:string;overview:Overview;choose:(recipe:string)=>void}) {
  const current=overview.instances.find(i=>i.id===app);
  return <details className={panel}>
    <summary className="cursor-pointer font-medium">{Object.entries(overview.recipes).some(([key,r])=>(r.desk || needsInstalledSuite(key,r)) && [r.source,r.destination].includes(recipeFamily(key,current?.type)))?'Connections available here':'Set up the Mining Operations suite'}</summary>
    <p className={muted}>Start each link from its source. Check both site names and approve one mapping at a time. You can stop after any step.</p>
    <ol className="mt-3 space-y-3">
      {Object.entries(overview.recipes).map(([key,recipe])=>{
        const available=overview.instances.filter(i=>!i.unavailable && i.site===current?.site
          && (!i.business || !current?.business || i.business===current.business));
        const sources=available.filter(i=>recipeFamily(key,i.type)===recipe.source);
        const targets=available.filter(i=>acceptsReceiver(key,recipe,i));
        if (!sources.length || !targets.length || ![...sources,...targets].some(i=>i.id===app)) return null;
        const active=overview.links.filter(i=>i.recipe===key && ['read','commands'].includes(i.status)).length;
        return <li className="space-y-1" key={key}>
          <p className="font-medium">{overview.recipes[key]?.title??labels[key]}</p>
          <p className={muted}>{recipe.effect}</p>
          <p className={muted}>{active} active here · {sources.length} source and {targets.length} receiving installations at this site</p>
          {needsInstalledSuite(key,recipe) ? <p>Review this connection from its installed business suite.</p>
            : recipeFamily(key,current?.type)===recipe.source
              ? <button className={action} type="button" onClick={()=>choose(key)}>Set up {overview.recipes[key]?.title??labels[key]}</button>
              : sources.map(i=><Link className="block underline" key={i.id} to={softnWorkspacePath(i.id)}>Start from {i.name} · {i.installation}</Link>)}
        </li>;
      })}
    </ol>
  </details>;
}

type ReferenceValue = string|number|boolean|{utc:string;zone:string};

function ReferenceFields({row}:{row:Record<string,ReferenceValue>}) {
  // Show the useful fact first. Long, pair-specific IDs are still selectable in full.
  const values=Object.entries(row).sort(([a],[b])=>Number(a.endsWith('_ref'))-Number(b.endsWith('_ref')));
  return <dl className="grid min-w-0 gap-3 sm:grid-cols-2">
    {values.map(([field,value])=>{
      const name=field.replace(/_ref$/,'_reference').replaceAll('_',' ');
      const label=name[0].toUpperCase()+name.slice(1);
      const opaque=field.endsWith('_ref') && typeof value==='string' && value.length>24;
      return <div key={field} className="min-w-0">
        <dt className={muted}>{label}</dt>
        <dd className="break-words font-medium">
          {opaque ? <details>
            <summary className="cursor-pointer rounded py-1 font-mono text-sm text-primary-700 underline underline-offset-4 focus-visible:outline-2 dark:text-primary-300">
              <span className="sr-only">Show full {name} </span>{value.slice(0,8)}…{value.slice(-6)}
            </summary>
            <code className="block select-all break-all rounded bg-slate-100 p-2 text-xs leading-5 dark:bg-slate-800">{value}</code>
          </details> : typeof value==='object' ?
            <time dateTime={value.utc}>{new Date(value.utc).toLocaleString(undefined,{timeZone:value.zone})} · {value.zone}</time>
            : typeof value==='boolean'?(value?'Yes':'No'):value}
        </dd>
      </div>;
    })}
  </dl>;
}

function fieldType(key:string) {
  if (key.endsWith('_kg')) return 'whole kg';
  if (key.endsWith('_date')) return 'calendar date';
  if (key.endsWith('_at')) return 'timestamp';
  if (['version','minutes_by_shift','open_actions','error_count'].includes(key)) return 'integer';
  if (key==='review_completion'||key.endsWith('_flag')) return 'yes or no';
  if (key.endsWith('_ref')) return 'scoped reference';
  if (key==='unit') return 'source unit';
  if (key.endsWith('_code')) return 'code';
  return 'text';
}

function expiredGrant(timestamp:number) {
  return !Number.isSafeInteger(timestamp) || timestamp*1000<=Date.now();
}

const lookupMatch: Record<string, string> = {
  ...decisionMatches,
  C121: 'I matched an active cup return kiosk to a pitch at the same event and zone. No opening hours or money are exchanged.',
  C229: 'I matched one scheduled bowling fixture to the local home or away fixture at the same time. Venue details stay local.',
  C138: 'I matched the label, product and variant to this planned run.',
  C142: 'I matched this gauge to the local manufacturing operation.',
  C358: 'I matched this direct input lot and exact unit to the receiving stock item.',
  C315: 'I verified these two approved drawing copies are the same issued revision.',
  C345: 'I matched this pack and grind to the receiving item in grams.',
  C363: 'I matched this saleable batch and variety to the receiving stock item in individual plants.',
  C180: 'I verified the source species and receiving variety correspond and measure demand in stems.',
};

interface SuiteBinding {
  reviewOnly?: boolean;
  installationId: string;
  revision: number;
  routeId: string;
  recipe: string;
  businessId: string;
  destinationId: string;
  requires?: string | null;
  stage?: (decision: SuiteDecision, mapping: string) => void;
}

export function Wizard({app,overview,onDone,binding}: {
  app:string; overview:Overview; onDone:()=>void; binding?:SuiteBinding;
}) {
  const source=overview.instances.find(i=>i.id===app);
  const recipes=Object.entries(overview.recipes).filter(([key,r])=>source && r.source===recipeFamily(key,source.type)
    && (binding ? key===binding.recipe : !needsInstalledSuite(key,r))
    && overview.instances.some(i=>acceptsReceiver(key,r,i) && !i.unavailable && i.site===source.site
      && (!source.business || !i.business || i.business===source.business)));
  const [business,setBusiness]=useState(source?.business || '');
  const [company,setCompany]=useState('');
  const [recipe,setRecipe]=useState(binding?.recipe ?? recipes[0]?.[0] ?? '');
  const [destination,setDestination]=useState(binding?.destinationId ?? '');
  const [stockPair,setStockPair]=useState(false);
  const [reference,setReference]=useState('');
  const [target,setTarget]=useState('');
  const [holding,setHolding]=useState('');
  const [delegate,setDelegate]=useState('');
  const [role,setRole]=useState('read');
  const [extra,setExtra]=useState<{id:string;label:string}[]>([]);
  const [preview,setPreview]=useState<Preview>();
  const [consent,setConsent]=useState(false);
  const [required,setRequired]=useState(false);
  const [includeOptional,setOptional]=useState(false);
  const [expiry,setExpiry]=useState('');
  const [expiryEnteredAt,setExpiryEnteredAt]=useState(0);
  const [confirmedSite,setConfirmedSite]=useState(false);
  const [zone,setZone]=useState('');
  const [scheduledFor,setScheduledFor]=useState('');
  const [materialMatch,setMaterialMatch]=useState(false);
  const needsMatch=['C099','C117','C120','C175','C314','C346'].includes(recipe);
  const [priority,setPriority]=useState('');
  const mediaDeadline=['C254','C255','C256','C261','C428'].includes(recipe);
  const needsSchedule=recipe==='C085'||recipe==='C228'||mediaDeadline;
  const [checkPeriodConfirmed,setCheckPeriodConfirmed]=useState(false);
  const [confirmedHandoff,setConfirmedHandoff]=useState(false);
  const [confirmedDuty,setConfirmedDuty]=useState(false);
  const duty=dutyRequests.has(recipe);
  const [limitedConsent,setLimitedConsent]=useState(false);
  const inbox=binding?.reviewOnly===true;
  const projectOnly=binding?.requires==='projectOnly';
  const limited=inbox || projectOnly;
  const [approval,setApproval]=useState(emptyDecision);
  const def=overview.recipes[recipe];
  const independent=!!(def?.requiresReviewer || def?.finance);
  const [reviewer,setReviewer]=useState<Reviewer>();
  const decision=ownerDecision(recipe,approval,def);
  const lookupPeriod=['C134','C386','C138','C142','C358','C345','C363'].includes(recipe);
  const needsZone=decision.needsZone || ['C002','C303','C121','C229','C138','C315','C345','C358','C180'].includes(recipe);
  const [roadRequest,setRoadRequest]=useState(false);
  const [ticketSubjectConfirmed,setTicketSubjectConfirmed]=useState(false);
  const [hardwareConfirmed,setHardwareConfirmed]=useState(false);
  const [factoryMatch,setFactoryMatch]=useState(false);
  const [confirmedGate,setConfirmedGate]=useState(false);
  const [confirmedService,setConfirmedService]=useState(false);
  const reminder=recipe==='C312'||recipe==='C385';
  const [avSessions,setAvSessions]=useState(false);
  const [hallSessions,setHallSessions]=useState(false);
  const clearSubject=()=>{setReviewer(undefined);setApproval(emptyDecision);setCheckPeriodConfirmed(false);setConfirmedHandoff(false);setConfirmedDuty(false);setLimitedConsent(false);setFactoryMatch(false);setConfirmedService(false);setMaterialMatch(false);setPriority('');setScheduledFor('');setAvSessions(false);setHallSessions(false);setConfirmedGate(false);setTicketSubjectConfirmed(false);setHardwareConfirmed(false);};
  const [assessment,setAssessment]=useState(false);
  const [completionEvidence,setCompletionEvidence]=useState(false);
  const clearScope=()=>{clearSubject();setAssessment(false);setCompletionEvidence(false);setRoadRequest(false);setRequired(false);setOptional(false);setExpiry('');setConfirmedSite(false);setZone('');setCheckPeriodConfirmed(false);};
  const [error,setError]=useState('');
  const [busy,setBusy]=useState(false);
  const form=useRef<HTMLFormElement>(null);
  const review=useRef<HTMLHeadingElement>(null);
  const candidates=overview.instances.filter(i=>def && acceptsReceiver(recipe,def,i) && !i.unavailable && i.site===source?.site
    && (!i.business || i.business===business));
  const optional=overview.optionalFields?.[recipe]??[];
  const selection={fields:required?def.fields.filter(f=>includeOptional||!optional.includes(f)):[],targetFields:required?def.targetFields.filter(f=>includeOptional||!optional.includes(f)):[]};
  const expiresAt=expiry?Math.floor(new Date(expiry).getTime()/1000):null;
  const stock=recipe==='stockpile';
  const dependsOnReference=independent || duty || decision.request || ['C002','C005','C303'].includes(recipe);
  const expiryRequired=!!binding || !!(recipe==='C062'||recipe==='C362'||recipe==='C209'||def?.desk||def?.ticket||def?.factoryLookup||def?.hireReview);
  const declinedAction=binding ? 'Required for this suite operation.' : 'Leave unchecked for review only.';
  const reset=()=>{setPreview(undefined);setError('');setConsent(false);};
  const data={business,recipe,destination,reference,target,holding,delegate,role,selection,expiresAt,
    ...decision.data,
    ...(independent && reviewer ? {reviewerId:reviewer.id}:{}),
    ...(inbox && limitedConsent ? {reviewOnly:true}:{}),
    ...(projectOnly && limitedConsent ? {projectOnly:true}:{}),
    ...(binding && stock && stockPair ? {stockPair}:{}),
    ...(recipe==='rebuild' && assessment?{assessment}:{}),
    ...(recipe==='C157' && completionEvidence?{completionEvidence}:{}),
    ...(recipe==='road' && roadRequest?{roadRequest}:{}),
    ...(def?.ticket?{ticketSubjectConfirmed,hardwareConfirmed}:{}),
    ...(recipe==='C062'?{confirmedGate,zone}:{}), ...(def?.factoryLookup?{factoryMatch}:{}),
    ...(reminder?{confirmedService}:{}),
    ...(recipe==='C089'||def?.desk||def?.calendar||def?.hireReview||needsZone?{zone}:{}),
    ...(recipe==='C362'||recipe==='C002'||lookupPeriod?{checkPeriodConfirmed}:{}),
    ...(recipe==='C303'?{confirmedHandoff}:{}),
    ...(duty?{confirmedDuty}:{}),
    ...(needsMatch?{materialMatch}:{}), ...(needsSchedule?{scheduledFor}:{}), ...(recipe==='C337'?{priority}:{}),
    ...(def?.avSessions && avSessions ? {avSessions}:{}),
    ...(def?.hallSessions && hallSessions ? {hallSessions}:{}),
    ...(def?.confirmSite?{confirmedSite}:{})};
  useEffect(()=>{if (preview) review.current?.focus();},[preview]);
  function changeRecipe(value:string) {
    reset();clearScope();setRecipe(value);setDelegate('');setRole('read');setDestination('');setTarget('');setReference('');setHolding('');
  }
  const suite=!binding && <SuitePlan app={app} overview={overview} choose={changeRecipe}/>;
  if (!source || !def) return <><p className={muted}>No standalone link can be set up from this app at this site. You can still review existing connections here.</p>{source && suite}</>;
  if (binding && (!overview.owner || source.business!==binding.businessId ||
    !recipes.some(([key])=>key===recipe) || !candidates.some(i=>i.id===destination && i.business===business))) {
    return <p role="alert">Access required. Check both apps belong to this business and site.</p>;
  }
  if (source.unavailable) return <p role="alert">{message(source.unavailable)}</p>;

  async function addBusiness() {
    setBusy(true);
    const result=await api.workspace<{id:string}>(app,{operation:'business',label:company});
    setBusy(false);
    if (!result.data) {setError(message(result.code));return;}
    const item={id:result.data.id,label:company};
    if (![...overview.businesses,...extra].some(i=>i.id===item.id)) setExtra([...extra,item]);
    clearScope();setDestination('');setTarget('');setHolding('');setBusiness(item.id);setCompany('');reset();
  }
  const accessLimit=decision.expiryLimit;
  const limitLabel=accessLimit===86400 ? '24 hours' : 'five minutes';
  const invalidWindow=accessLimit!==null && !!expiresAt &&
    (expiresAt*1000<=expiryEnteredAt || expiresAt*1000>expiryEnteredAt+accessLimit*1000);
  const needsConfirmation=(independent && (!reviewer || (needsSchedule && !scheduledFor))) || decision.blocked || invalidWindow ||
    (decision.active && (!reference || !target || !expiresAt || (decision.lookup && !factoryMatch) ||
      (decision.needsZone && !zone.trim()))) || (limited && !limitedConsent) || ((lookupPeriod || recipe==='C002') && !checkPeriodConfirmed)
    || (recipe==='C303' && !confirmedHandoff) || (duty && !confirmedDuty);
  async function submit() {
    if (busy || !required || (preview && !consent) || needsConfirmation || !form.current?.reportValidity()) return;
    if (expiresAt!=null && expiredGrant(expiresAt)) {reset();setError(message('grant_expired'));return;}
    setBusy(true);setError('');
    if (binding) {
      const response=await api.suiteReview(binding.installationId,[{
        ...data,routeId:binding.routeId,revision:binding.revision,
        ...(preview ? {operation:'activate',confirm:preview.digest,enrol:true} : {operation:'preview'}),
      }]);
      const result=response.data?.results[0];
      if (!result?.success) {reset();setError(message(result?.code || response.code));}
      else if (preview) onDone();
      else if (result.preview) setPreview(result.preview);
      else setError(message());
    } else if (!preview) {
      const result=await api.workspace<Preview>(app,{...data,operation:'preview'});
      if (result.data) setPreview(result.data);
      else setError(message(result.code));
    } else if (consent) {
      const result=await api.workspace<{id:string}>(app,{...data,operation:'activate',confirm:preview.digest,enrol:true});
      if (result.data) {measurePilot('connection_enabled',result.data.id);onDone();}
      else {reset();setError(message(result.code));}
    }
    setBusy(false);
  }

  return <form ref={form} onSubmit={e=>{e.preventDefault();void submit();}} className="mt-4 space-y-4">
    {!binding && <div className={muted}>Connect one pair or plan the suite. Customer details, pricing and unrelated records stay private.</div>}
    {!busy && suite}
    <fieldset disabled={busy} onChange={reset} className="grid min-w-0 gap-4 sm:grid-cols-2">
      <legend className="mb-2 font-medium">{binding ? '1. Check the business and installed apps' : '1. Choose a business and two installed apps'}</legend>
      <label>Business<select className={control} value={business} onChange={e=>{clearScope();setDestination('');setTarget('');setHolding('');setBusiness(e.target.value);}} required disabled={!!source.business}>
        <option value="">Choose or create a business</option>
        {[...overview.businesses,...extra].map(i=><option key={i.id} value={i.id}>{i.label}</option>)}
      </select></label>
      {!source.business && <div className="flex items-end gap-2"><label className="min-w-0 grow">New business<input className={control} maxLength={100} value={company} onChange={e=>setCompany(e.target.value)}/></label>
        <button className={action} type="button" disabled={!company.trim()} onClick={()=>void addBusiness()}>Create</button></div>}
      <div className={muted+' sm:col-span-2'}><strong>{source.name}</strong> · {source.site} · v{source.version} · You own this primary database · {source.installation}</div>
      <label>Workflow<select className={control} value={recipe} disabled={!!binding} onChange={e=>changeRecipe(e.target.value)}>
        {recipes.map(([key])=><option key={key} value={key}>{overview.recipes[key]?.title??labels[key]}</option>)}
      </select></label>
      <label>Receiving app<select className={control} required value={destination} disabled={!!binding || !business} onChange={e=>{clearScope();setDestination(e.target.value);setTarget('');setHolding('');}}>
        <option value="">Choose an installation</option>
        {candidates.map(i=><option key={i.id} value={i.id}>{i.name} · {i.site} · v{i.version} · {i.installation}</option>)}
      </select></label>
      {!candidates.length && <p className={muted}>Install the matching standalone app and complete its site setup to continue.</p>}
      {destination && <>
        {candidates.filter(i=>i.id===destination).map(i=><p key={i.id} className={muted+' break-all sm:col-span-2'}>{i.name} · {i.site} · v{i.version} · Installation {i.installation}</p>)}
        <h4 className="font-medium sm:col-span-2">2. Match a single reference</h4>
        {def.confirmSite && <label className="flex items-start gap-2 sm:col-span-2">
          <input type="checkbox" className="mt-1" required checked={confirmedSite} onChange={e=>setConfirmedSite(e.target.checked)}/>
          <span>I confirm both installations cover one site, <strong>{source.site}</strong>. I checked the site in both apps.</span>
        </label>}
        <Picker key={recipe+business+destination+'-source'} business={business} recipe={recipe} app={app} instance={app} name={def.sourceLabel??lookupLabels[recipe]?.[0]??(recipe==='C157'?'Completed rebuild':def.lookup?(def.source==='register'?'Register asset':recipe==='C160'?'Road section':'Plant record'):stock?'Product':'Outstanding shift action')} value={reference}
          onChange={id=>{setReference(id);clearSubject();if(dependsOnReference)setTarget('');}}/>
        {dependsOnReference && !reference ? <p className={muted}>{independent || decision.asset || decision.support
          ? 'Choose a source record to check suitable receiving records.' : decision.membership
          ? 'Choose an active member to check matching records.' : decision.handoff
          ? 'Choose a source record to check available handoffs.' : decision.vacancy
          ? 'Choose an available slot to check matching services.' : decision.slot
          ? 'Choose the source record to check compatible schedules.' : decision.request
          ? 'Choose a source record to check compatible items.' : duty
          ? 'Choose an event to check matching duties and shift times.' : recipe==='C002'
          ? 'Choose a damaged return to check its matching machine.' : recipe==='C005'
          ? 'Choose a ready load to check its matching consignment.'
          : 'Choose an issued line to check its matching courier stop.'}</p>
          : <Picker key={recipe+business+destination+(dependsOnReference?reference:'')} load={dependsOnReference?reference:undefined}
            business={business} recipe={recipe} app={app} instance={destination} name={def.destinationLabel??lookupLabels[recipe]?.[1]??(recipe==='C157'?'Original unresolved action':def.lookup?'Matching local record':stock?'Source stockpile':recipe==='road'?'Road section':'Equipment with the same code')} value={target} onChange={id=>{clearSubject();setTarget(id);}}/>}
        {binding && stock && <label className="flex items-start gap-2 sm:col-span-2">
          <input type="checkbox" required checked={stockPair} onChange={e=>setStockPair(e.target.checked)}/>
          I reviewed both the outbound stock movement (C161) and reversal of its original approved movement (C162). Each operation needs its own approval.
        </label>}
        {stock && <Picker key={destination+'-hold'} business={business} recipe={recipe} app={app} instance={destination} name="Outbound holding pile" value={holding} onChange={setHolding}/>}
        {recipe==='rebuild' && candidates.some(i=>i.id===destination) && <label className="flex items-start gap-2 sm:col-span-2">
          <input type="checkbox" className="mt-1" required={!!binding} checked={assessment} onChange={e=>setAssessment(e.target.checked)}/>
          <span>Allow the owner to select a removed component and an optional workshop fault code in Component Rebuilds. Each new internal assessment needs separate approval. {declinedAction}</span>
        </label>}
        {recipe==='C157' && <label className="flex items-start gap-2 sm:col-span-2">
          <input type="checkbox" required className="mt-1" checked={completionEvidence} onChange={e=>setCompletionEvidence(e.target.checked)}/>
          <span>Include the time the workshop recorded completion in UTC. The linked shift action remains open for safety review.</span>
        </label>}
        {recipe==='C062' && <label className="flex items-start gap-2 sm:col-span-2">
          <input type="checkbox" className="mt-1" required disabled={!reference || !target} checked={confirmedGate} onChange={e=>setConfirmedGate(e.target.checked)}/>
          <span>I verified this outbound booking is for the selected departure. The booking and freight apps use the same site time zone.</span>
        </label>}
        {reminder && <label className="flex items-start gap-2 sm:col-span-2">
          <input type="checkbox" className="mt-1" required disabled={!reference || !target} checked={confirmedService} onChange={e=>setConfirmedService(e.target.checked)}/>
          <span>I checked the {recipe==='C312'?'serviced unit':'tank reading'} and the local agreement cover the same customer and asset. This reminder stays inside the connection.</span>
        </label>}
        {def.ticket && <label className="flex items-start gap-2 sm:col-span-2">
          <input type="checkbox" className="mt-1" required disabled={!reference || !target} checked={ticketSubjectConfirmed} onChange={e=>setTicketSubjectConfirmed(e.target.checked)}/>
          <span>I verified the selected issue belongs to this support client and checked the client’s primary contact in IT Support.</span>
        </label>}
        {recipe==='C300' && <label className="flex items-start gap-2 sm:col-span-2">
          <input type="checkbox" className="mt-1" required disabled={!reference || !target} checked={hardwareConfirmed} onChange={e=>setHardwareConfirmed(e.target.checked)}/>
          <span>I verified the failed item in this branch checklist version concerns IT hardware.</span>
        </label>}
        {def.avSessions && !limited && <label className="flex items-start gap-2 sm:col-span-2">
          <input type="checkbox" className="mt-1" disabled={!reference || !target} required={binding?.requires==='avSessions'} checked={avSessions} onChange={e=>setAvSessions(e.target.checked)}/>
          <span>Allow the AV owner to confirm one event and seed the local room checklist after review. The AV owner supplies the organiser, title, platform and attendance. {declinedAction}</span>
        </label>}
        {def.hallSessions && !limited && <label className="flex items-start gap-2 sm:col-span-2">
          <input type="checkbox" className="mt-1" disabled={!reference || !target} required={binding?.requires==='hallSessions'} checked={hallSessions} onChange={e=>setHallSessions(e.target.checked)}/>
          <span>Allow the hall owner to book one session in the selected space after accepting the request. The owner must supply a local group and title, then confirm the booking in the hall app. {declinedAction}</span>
        </label>}
        {recipe==='road' && <label className="flex items-start gap-2 sm:col-span-2">
          <input type="checkbox" className="mt-1" required={!!binding} checked={roadRequest} onChange={e=>setRoadRequest(e.target.checked)}/>
          <span>Allow the owner to queue open requests in Haul Road Maintenance after enabling commands. Each request needs separate approval. {declinedAction}</span>
        </label>}
        <p className={muted+' sm:col-span-2'}>{def.effect} {stock?'Integer kg only. Both piles need the same material. No currency conversion.':recipe==='C160'?'Check the area and road section manually. No match is inferred from either name.':'Codes are text, including leading zeros. Empty codes cannot be matched.'}</p>
        <div className={panel+' space-y-2 sm:col-span-2'}>
          <h4 className="font-semibold">Choose what to share</h4>
          <p className={muted}>Required source fields · {def.fields.filter(f=>!optional.includes(f) && (!(def.desk||def.factoryLookup)||!def.targetFields.includes(f))).join(', ')}</p>
          <p className={muted}>Required local fields · {def.targetFields.filter(f=>!optional.includes(f)).join(', ')}</p>
          <p className={muted}>{stock?'The stock register supplies both local pile references. No customer or financial fields are shared.':'Each app keeps ownership of its records.'}</p>
          <button type="button" className={action} aria-pressed={required} onClick={()=>{reset();setRequired(!required);setOptional(false);setLimitedConsent(false);}}>
            {required?'Clear selected fields':'Select required fields'}
          </button>
          {required && optional.length>0 && <label className="flex items-center gap-2"><input type="checkbox" checked={includeOptional} onChange={e=>setOptional(e.target.checked)}/>Also include {optional.join(', ')}</label>}
          <p role="status" className={muted}>{new Set([...selection.fields,...selection.targetFields]).size} fields selected</p>
        </div>
        {(recipe==='C089' || recipe==='C062' || def.desk || def.calendar || def.hireReview || needsZone) && <label>Site time zone<input className={control} value={zone} required placeholder="Australia/Sydney" maxLength={100} onChange={e=>{
          setZone(e.target.value);
          if (decision.active) { setApproval(changeDecision(approval)); setLimitedConsent(false); }
        }}/></label>}
        {def.factoryLookup && <label className="flex items-start gap-2 sm:col-span-2">
          <input type="checkbox" required disabled={!reference||!target} checked={factoryMatch} onChange={e=>setFactoryMatch(e.target.checked)}/>
          {lookupMatch[recipe] ?? (recipe==='C136'?'I verified this specific shipment line and unit against the local delivery.':
            'I verified the production specification and revision independently against this local component.')}
        </label>}
        {independent && reference && target && <ReviewerPicker key={JSON.stringify([business,recipe,destination,reference,target])}
          app={app} business={business} recipe={recipe} destination={destination} value={reviewer} control={control} action={action}
          onChange={next=>{reset();setReviewer(next);setLimitedConsent(false);setApproval(changeDecision(approval));}}/>}
        {decision.active && <OwnerDecisionFields id={recipe} decision={decision} value={approval}
          disabled={!reference || !target || (independent && !reviewer)} control={control} muted={muted} onChange={next=>{
            setApproval(next);
            if (decision.request && !next.confirmed) setLimitedConsent(false);
          }}/>}
        {needsMatch && <label className="flex items-start gap-2 sm:col-span-2">
          <input type="checkbox" required disabled={!reference||!target} checked={materialMatch} onChange={e=>setMaterialMatch(e.target.checked)}/>
          {recipe==='C099'?'I verified the itinerary quantity is the number of passengers on this sailing.':
            recipe==='C117'?'I verified that each portion of the frozen dish requires one selected roll on this standing order, due at the sitting time.':
            recipe==='C120'?'I matched each returned cup to one unit of this returnable product.':
            recipe==='C314'?'I checked this approved choice and exact quantity against the receiving room and product.':
            recipe==='C175'?'I verified the same member in both apps and selected their exact plot allocation for this distribution.':
            'I verified the box and meal against this standing order. Each portion requires one roll.'}
        </label>}
        {needsSchedule && <label>{mediaDeadline?'Approved deadline in site time':'Approved schedule in site time'}
          <input className={control} type="datetime-local" value={scheduledFor} required onChange={e=>{
            setScheduledFor(e.target.value);
            if (independent) { setApproval(changeDecision(approval)); setLimitedConsent(false); }
          }}/>
          <span className={muted}>{recipe==='C255'?'Use the date shown in the segment code and the approved local time.':mediaDeadline?'Use the original due date. Confirm the time with the owner.':recipe==='C228'?'Use the scheduled reset day.':'Use the move-out date or a later day.'}</span>
        </label>}
        {recipe==='C337' && <label>Local review priority
          <select className={control} value={priority} required onChange={e=>setPriority(e.target.value)}>
            <option value="">Choose a priority</option><option value="low">Low</option><option value="medium">Medium</option>
            <option value="high">High</option><option value="critical">Critical</option>
          </select>
        </label>}
        {recipe==='C002' && <label className="flex items-start gap-2 sm:col-span-2">
          <input type="checkbox" required disabled={!reference || !target} checked={checkPeriodConfirmed} onChange={e=>setCheckPeriodConfirmed(e.target.checked)}/>
          I confirmed one damaged serialised unit, its matching machine and an open maintenance period. This requests an assessment only. No work order is created.
        </label>}
        {duty && <label className="flex items-start gap-2 sm:col-span-2">
          <input type="checkbox" required disabled={!reference || !target} checked={confirmedDuty} onChange={e=>setConfirmedDuty(e.target.checked)}/>
          I confirm this event needs the selected duty and shift times. This only requests review and does not assign a volunteer.
        </label>}
        {recipe==='C303' && <label className="flex items-start gap-2 sm:col-span-2">
          <input type="checkbox" required disabled={!reference || !target} checked={confirmedHandoff} onChange={e=>setConfirmedHandoff(e.target.checked)}/>
          I matched both records and independently checked the courier stop appointment, recipient and address. This creates no booking or dispatch.
        </label>}
        {lookupPeriod && <label className="flex items-start gap-2 sm:col-span-2">
          <input type="checkbox" required disabled={!reference || !target} checked={checkPeriodConfirmed} onChange={e=>setCheckPeriodConfirmed(e.target.checked)}/>
          I checked that the reporting period is open for this read-only comparison. No stock movement or release is authorised.
        </label>}
        {recipe==='C362' && <label className="flex items-start gap-2 sm:col-span-2">
          <input type="checkbox" required checked={checkPeriodConfirmed} onChange={e=>setCheckPeriodConfirmed(e.target.checked)}/>
          I verified the active check period and the single matching asset. Access will end within that period.
        </label>}
        <label>{expiryRequired?'Access ends (required, local time)':'Access ends (optional, local time)'}<input className={control} required={expiryRequired} type="datetime-local" value={expiry} onChange={e=>{setExpiryEnteredAt(Date.now());setExpiry(e.target.value);}}/></label>
        {accessLimit!==null && <div className="space-y-2">
          <p className={muted}>Access must end within {limitLabel}. The time above uses this device’s clock.</p>
          <button type="button" className={action} onClick={()=>{
            const now=Date.now();
            setExpiryEnteredAt(now);
            const end=new Date(now+accessLimit*1000);
            setExpiry(new Date(end.getTime()-end.getTimezoneOffset()*60000).toISOString().slice(0,16));
            reset();
          }}>End within {limitLabel}</button>
          {invalidWindow && <p role="alert">Choose a future time within the next {limitLabel}.</p>}
        </div>}
        {limited && <label className="flex items-start gap-2 sm:col-span-2">
          <input type="checkbox" required disabled={!reference || !target || !required} checked={limitedConsent}
            onChange={e=>setLimitedConsent(e.target.checked)}/>
          {projectOnly ? <span>I approve a project drawing revision lookup only. The drawing register (FL-022) has no room key.</span>
            : <span>I agree to an inbox review only for these records.
            {recipe==='C005' ? ' The courier may acknowledge the handoff. Collection and dispatch remain separate.'
              : ' The recipient reviews a request. No underlying action is authorised.'}
          </span>}
        </label>}
        {!binding && !independent && recipe!=='C157' && !def.ownerOnly && <label>Optional member ID<input className={control} value={delegate} onChange={e=>{setRole('read');setDelegate(e.target.value);}} maxLength={36}/></label>}
        {delegate && <label>Allow this member to<select value={role} onChange={e=>setRole(e.target.value)} className={control}>
          <option value="read">View the mapped references</option>
          {def.actions.length>0 && <option value="propose">View and propose for review</option>}
        </select></label>}
      </>}
    </fieldset>
    {preview && <div className={panel+' space-y-2'}>
      <h4 ref={review} tabIndex={-1} className="font-semibold">3. Check permissions and confirm</h4>
      <p>{preview.site} · {preview.map.source.code} <ArrowRight className="inline size-4" aria-hidden="true"/> {preview.map.destination.code} {preview.map.destination.holding && ' → '+preview.map.destination.holding.code}</p>
      <p className={muted}>New {preview.new} · Matched {preview.matched} · Ambiguous {preview.ambiguous} · Incompatible {preview.incompatible} · Skipped {preview.skipped}</p>
      <p className={muted}>Only mapped records are visible. Historical documents, receipts and approvals survive disconnection. Blank keys are rejected. Empty optional values stay empty.</p>
      <details>
        <summary className="cursor-pointer font-medium">Permitted fields and units</summary>
        <div className="grid gap-3 sm:grid-cols-2">
          {[preview.reviewFields?Object.keys(preview.reviewFields):preview.fields,preview.targetFields].map((fields,index)=><div key={index}>
            <h5 className="font-medium">{index?'Receiving app':'Source app'}</h5>
            <ul className={muted}>{fields.map(f=><li key={f}>{f} · {recipe==='C004' && f==='quantity'?'whole units':fieldType(f)}</li>)}</ul>
          </div>)}
        </div>
      </details>
      {expiresAt!=null && <p>Expires {date(expiresAt)} · {new Date(expiresAt*1000).toISOString()}</p>}
      {independent && reviewer && <div className={panel}>
        <p className="font-medium">Independent review by {reviewer.displayName} · {reviewer.roleName}</p>
        <p>Evidence {approval.evidenceRef}{decision.finance && <> · Period ending {approval.financePeriod}</>}</p>
        {decision.finance && <p className={muted}>The reviewer sees the proposal digest first. Only their approval releases the reviewed fields.</p>}
      </div>}
      {preview.reviewFields && <div className={panel+' space-y-2'}>
        <h5 className="font-semibold">{independent ? 'Evidence for independent review' : 'What the receiving app will see'}</h5>
        <ReferenceFields row={preview.reviewFields}/>
        {priority && <p>Local review priority · {priority}</p>}
        {scheduledFor && <p>Approved schedule · {scheduledFor.replace('T',' ')} · {zone}</p>}
        {preview.avFields && <p>Optional AV preparation · Receiver fields · {preview.avFields.join(', ')}. No payment is processed.</p>}
        {preview.hallFields && <p>Optional one-off hall booking · Receiver fields · {preview.hallFields.join(', ')}. No payment is processed.</p>}
        <p className={muted}>{def.lookup?'Only the receiving app can request the current reference.':'Access starts in read mode. You choose when to send this request.'}</p>
      </div>}
      {preview.assessment && <p>After enabling commands, the receiving owner can select a removed core and record a local fault code or explicitly omit it. Posting opens one internal assessment and moves the selected core into rebuild. The shift action stays open.</p>}
      {preview.completionEvidence && <p>Workshop completion recorded at {preview.map.source.completion_at}. The original request must match this exact job.</p>}
      {preview.road && <p>Review actions from area {preview.map.source.code} against section {preview.map.destination.code} ({preview.road.start}–{preview.road.end} m). A request shares the action and original shift references. The owner supplies the local defect, severity and chainage. The shift action stays open.</p>}
      {preview.ownerExport && <p>Only you can download or print a reconciliation report. Every export checks the link and records the request.</p>}
      {delegate && <p>{delegate} may {role==='read'?'view these fields only':'view and propose after commands are enabled'}. Only the owner may approve.</p>}
      <label className="flex items-start gap-2"><input type="checkbox" checked={consent} onChange={e=>setConsent(e.target.checked)} className="mt-1"/>I confirm both installations belong to this business and approve this read-only link{delegate?' with the specified member':''}. Commands require separate approval.</label>
    </div>}
    {error && <p role="alert" className="text-rose-700 dark:text-rose-300">{error}</p>}
    {preview && !independent && !limited && !decision.active && binding?.stage && <button type="button" className={action+' mr-2'}
      disabled={busy || !consent} onClick={()=>{
        if (!form.current?.reportValidity() || !expiresAt || expiredGrant(expiresAt)) {
          reset(); setError(message('grant_expired')); return;
        }
        binding.stage?.({
          ...data, routeId:binding.routeId, revision:binding.revision,
          operation:'activate', confirm:preview.digest, enrol:true,
        },preview.map.source.code+' → '+preview.map.destination.code);
      }}>Add to reviewed group</button>}
    <button type="submit" className={primary} disabled={busy || !required || !destination || !business ||
      needsConfirmation || (def.confirmSite && !confirmedSite) || (recipe==='C062' && (!confirmedGate || !expiry || !zone)) || (reminder && !confirmedService) || (def.ticket && (!ticketSubjectConfirmed || !expiry || (recipe==='C300' && !hardwareConfirmed))) || (!!preview && !consent)}>
      {busy?'Checking…':preview?(inbox?'Connect for inbox review':'Connect read-only'):'Preview mapping'}<ChevronRight className="size-4" aria-hidden="true"/>
    </button>
  </form>;
}
function ReportTable({rows}:{rows:ReportRow[]}) {
  const [head,...body]=reconciliation(rows);
  return <table className="w-full text-left text-xs print:table-fixed print:text-[8pt] print:[overflow-wrap:anywhere]">
    <thead><tr>{head.map(title=><th className="p-2" key={title}>{title}</th>)}</tr></thead>
    <tbody>{body.map(values=><tr key={values[7]}>{values.map((value,col)=><td key={col} className="p-2">{value}</td>)}</tr>)}</tbody>
  </table>;
}

function releaseReport(page:ReconciliationPage, format:'csv'|'print') {
  if (format==='print') {
    printReportDocument(<section><h1>Reconciliation report</h1>
      <p>{date(page.asOf)} · {page.events.length} {page.partial?'entries on this page':'entries'}</p>
      <ReportTable rows={page.events}/></section>);
    return;
  }
  const url=URL.createObjectURL(new Blob([reportCsv(page.events)],{type:'text/csv;charset=utf-8'}));
  const a=document.createElement('a');
  a.href=url; a.download='reconciliation.csv'; a.click();
  setTimeout(()=>URL.revokeObjectURL(url),1000);
}

function Report({view,busy,request}:{view:Inspection;busy:boolean;request:(format:'csv'|'print')=>Promise<void>}) {
  return <details className={panel}>
    <summary className="cursor-pointer font-medium">Reconciliation report · {view.events.length} {view.partial?'entries on this page':'entries'}</summary>
    <div className="my-2 overflow-auto"><ReportTable rows={view.events}/></div>
    {view.owner && view.reportToken && <>
      <p className={muted}>Each export checks your access and records the request in the audit history. Only the entries shown are included.</p>
      <div className="mt-2 flex flex-wrap gap-2 print:hidden">
        <button className={action} disabled={busy} onClick={()=>void request('csv')}>Download CSV</button>
        <button className={action} disabled={busy} onClick={()=>void request('print')}>Print report</button>
      </div>
    </>}
  </details>;
}

function recordPath(app:string, table:string, id:string) {
  return softnWorkspacePath(app,'data',table)+'?'+writeQuery({...NOTHING,row:{id}});
}

function Summary({view,destination}:{view:Inspection;destination?:string}) {
  const {state,events}=view;
  const plant=state.relatedRecipe==='rebuild'?state.relatedApp:destination;
  const standby=state.relatedRecipe==='standby'?state.relatedApp:destination;
  const proposed=events.filter(e=>!e.receipt && ['review','queued','failed'].includes(e.status))
    .reduce((sum,e)=>sum+(e.kind==='docket.voided'?1:-1)*(e.quantityKg??0),0);
  const stats=state.actualKg!=null
    ? [['Actual stock',tonnes(state.actualKg)],['After pending transfers',view.partial || events.some(e=>e.failure_code && ['receipt_missing','receipt_conflict'].includes(e.failure_code))?'Unavailable':tonnes(state.actualKg+proposed)]]
    : [['Open actions',String(state.openActions??view.rows.filter(i=>['open','blocked','in_progress'].includes(i.status)).length)],
      ['Linked jobs',state.jobs==null?'Unavailable':String(state.jobs.length)],
      ['Downtime',state.minutesByShift?Object.values(state.minutesByShift).reduce((a,b)=>a+b,0)+' min':'Unavailable']];
  return <>
    <dl className="grid gap-2 sm:grid-cols-3">{stats.map(([k,v])=><div key={k} className={panel}>
      <dt className={muted}>{k}</dt><dd className="mt-1 text-xl font-semibold tabular-nums">{v}</dd>
    </div>)}</dl>
    {state.jobs?.map(job=><p key={job.id}>{plant?<Link className="underline" to={recordPath(plant,'rebuilds',job.id)}>{job.code}</Link>:job.code}{job.stage && ' · '+job.stage} · {job.status}</p>)}
    {state.reviewCompletion && <p>Check the completed rebuild in the source app. Only the responsible supervisor may resolve a safety action.</p>}
    {state.standby?.map(e=><p key={e.id}>{standby?<Link className="underline" to={recordPath(standby,'events',e.id)}>{e.status}</Link>:e.status} · {e.start_at} – {e.end_at || 'in progress'}</p>)}
    {state.issues?.map(i=><p key={i.id}>{destination?<Link className="underline" to={recordPath(destination,'requests',i.id)}>{i.id}</Link>:i.id} · {i.status}</p>)}
    {state.minutesByShift && <details><summary>Downtime by shift</summary>
      {Object.entries(state.minutesByShift).map(([code,minutes])=><p key={code}>{code} · {minutes} min</p>)}</details>}
  </>;
}

function RequestDecision({view,busy,act}:{view:Inspection;busy:boolean;act:(op:string,data:Record<string,unknown>)=>Promise<void>}) {
  const {requestStatus:status,sending,canRespond,references,decisionToken,reason,requiresReviewer,reviewerLabel,financePeriod,evidenceRef}=view.state;
  const [decline,setDecline]=useState('');
  const [confirm,setConfirm]=useState(false);
  const descriptions={
    unsent:sending?'Ready for your review':'Waiting for the source app to send a request',
    review:sending?'Sent · awaiting review':'Review this request',
    reviewed:'Accepted for follow-up',rejected:'Declined',
  };
  if (!status) return <p role="alert">Refresh to check the latest request.</p>;
  return <section className={panel+' space-y-4'}>
    <h4 className="font-semibold">{requiresReviewer && status==='review' && !canRespond ? 'Waiting for independent review' : descriptions[status]}</h4>
    {requiresReviewer && <div className="space-y-1">
      <p className="font-medium">Independent reviewer · {reviewerLabel}</p>
      {financePeriod && <p>Period ending {financePeriod}</p>}
      {evidenceRef && <p>Evidence reference · {evidenceRef}</p>}
      {status==='review' && <p>{canRespond
        ? financePeriod ? 'Check this digest against the original evidence. Approval releases the reviewed facts here. It creates no transaction or payment.'
          : 'Check the selected records against the original evidence. This review does not change either app.'
        : 'Only the assigned reviewer can accept or decline this proposal.'}</p>}
    </div>}
    {view.state.serviceDue && <ServiceDue due={view.state.serviceDue} agreement={view.map.destination.code} zone={view.state.zone}/>}
    {view.state.localPriority && <p>Local review priority · {view.state.localPriority}</p>}
    {reason && <p className={muted}>Reason · {reason.replaceAll('_',' ')}</p>}
    {references?.map((row,i)=><ReferenceFields key={i} row={row}/>)}
    {!sending && status==='reviewed' && view.state.avSession &&
      <AvSessionReview key={view.state.avSession.token} view={view} busy={busy} act={act}/>}
    {!sending && status==='reviewed' && view.state.hallSession &&
      <HallSessionReview key={view.state.hallSession.token} view={view} busy={busy} act={act}/>}
    {sending && view.canPropose && <button type="button" className={primary} disabled={busy} onClick={()=>void act('propose',{confirm:view.digest})}>Send for review</button>}
    {canRespond && decisionToken && (!requiresReviewer || (!sending && !view.owner && status==='review')) && <div className="space-y-3">
      <label className="flex items-center gap-2">
        <input type="checkbox" checked={confirm} onChange={e=>setConfirm(e.target.checked)}/>
        {requiresReviewer ? financePeriod ? 'I independently verified the evidence, period and proposal digest. I approve releasing the reviewed fields.'
          : 'I independently verified the evidence and matched the records. I approve this request for follow-up only.'
          : 'I checked the mapping and will complete any follow-up work in this app.'}
      </label>
      <button type="button" className={primary} disabled={!confirm || busy} onClick={()=>void act('acknowledge',{confirm:decisionToken,...(requiresReviewer?{manualApproval:true}:{})})}>{requiresReviewer?financePeriod?'Approve evidence':'Approve for follow-up':'Accept for follow-up'}</button>
      <details>
        <summary className="cursor-pointer py-2 font-medium">Decline request</summary>
        <label>Reason<select value={decline} className={control} onChange={e=>setDecline(e.target.value)}>
          <option value="">Choose a reason</option><option value="duplicate">Duplicate</option>
          <option value="stale">Out of date</option><option value="incorrect_mapping">Wrong mapping</option>
          <option value="ineligible">Ineligible</option><option value="declined">Other</option>
        </select></label>
        <button type="button" className={action} disabled={!decline || busy} onClick={()=>void act('decline',{confirm:decisionToken,reason:decline})}>Confirm decline</button>
      </details>
    </div>}
  </section>;
}

export function LinkView({app,link,overview,refresh}:{app:string; link:Connection; overview:Overview; refresh:()=>void}) {
  const [view,setView]=useState<Inspection>();
  const [error,setError]=useState('');
  const [busy,setBusy]=useState(false);
  const [revision,reload]=useState(0);
  const [cursor,setCursor]=useState('');
  const [eventPages,setEventPages]=useState(['']);
  const eventCursor=eventPages[eventPages.length-1];
  const [confirm,setConfirm]=useState('');
  const [notice,setNotice]=useState('');
  const [reason,setReason]=useState('');
  const seq=useRef(0);
  const [combined,setCombined]=useState(false);
  const recipe=overview.recipes[link.recipe];
  const independent=!!(recipe?.requiresReviewer || recipe?.finance);
  const active=!!recipe && ['read','commands'].includes(link.status);
  const stock=link.recipe==='stockpile';
  const commands=link.status==='commands' && overview.flags.write;
  useEffect(()=>{
    if (!active) return;
    let activeView=true;
    const load=async()=>{
      const current=++seq.current;
      const res=await api.workspace<Inspection>(app,{operation:'inspect',link:link.id,revision:link.revision,cursor,...(eventCursor?{eventCursor}:{}),...(combined?{includeShiftSummary:true}:{})});
      if (!activeView || current!==seq.current) return;
      if (!res.data) {setError(message(res.code));setView(undefined);setConfirm('');return;}
      const state=res.data.state;
      // Membership alone does not release the evidence. An assigned recipient
      // sees only a waiting state until the sender explicitly proposes.
      const waiting = !overview.owner && state?.requestStatus === 'unsent';
      const invalidEvidence = waiting
        ? 'evidenceRef' in state || 'financePeriod' in state || state.canRespond !== false ||
          state.decisionToken !== null || !Array.isArray(state.references) || state.references.length !== 0
        : !state?.evidenceRef || (!!recipe.finance && !state.financePeriod);
      if (independent && (!state?.requiresReviewer || !state.reviewerLabel || invalidEvidence ||
          (!overview.owner && (res.data.owner !== false || app!==link.destination || state.sending!==false)))) {
        setError(message('reviewer_changed')); setView(undefined); setConfirm(''); return;
      }
      setView(res.data);setError('');
    };
    const invalidate=()=>{++seq.current;};
    const visible=()=>{if (document.hidden) {invalidate();setView(undefined);setConfirm('');} else void load();};
    void load();
    const timer=window.setInterval(()=>{if(!document.hidden) void load();},30000);
    document.addEventListener('visibilitychange',visible);
    return ()=>{activeView=false;invalidate();clearInterval(timer);document.removeEventListener('visibilitychange',visible);};
  },[active,app,link.id,link.destination,link.revision,cursor,eventCursor,revision,combined,independent,recipe?.finance,overview.owner]);

  useEffect(()=>{
    if(!view?.expiresAt) return;
    const remaining=view.expiresAt*1000-Date.now();
    if(remaining>2147483000) return;
    const timer=window.setTimeout(()=>{++seq.current;setView(undefined);setConfirm('');setError(message('grant_expired'));},Math.max(remaining,0));
    return ()=>window.clearTimeout(timer);
  },[view]);

  function changeEvents(pages:string[]) {
    ++seq.current;
    setView(undefined);setConfirm('');setReason('');setNotice('');setEventPages(pages);
  }

  async function requestReport(format:'csv'|'print') {
    if (busy || !active || !view?.owner || !view.reportToken) return;
    const current=++seq.current;
    setBusy(true);setConfirm('');setNotice('');
    function refuse(code?:string) {
      if (current!==seq.current) return;
      ++seq.current;
      setView(undefined);setError(message(code));setReason('');
    }
    try {
      const result=await api.workspace<ReconciliationPage>(app,{operation:'export',link:link.id,
        revision:link.revision,eventCursor,confirm:view.reportToken,format});
      if (current!==seq.current || document.hidden) return;
      if (!result.data) {refuse(result.code);return;}
      if (result.data.expiresAt!=null && result.data.expiresAt*1000<=Date.now()) {refuse('grant_expired');return;}
      releaseReport(result.data,format);
      reload(n=>n+1);
    } catch {
      refuse('export_unavailable');
    } finally {
      setBusy(false);
    }
  }

  async function run(operation:string,values:Record<string,unknown>={}) {
    if (busy) return;
    setBusy(true);setConfirm('');setNotice('');
    const res=await api.workspace<{status:string;failure?:string}>(app,{link:link.id,revision:link.revision,operation,...values});
    setBusy(false);
    if (!res.data) {++seq.current;setView(undefined);setError(message(res.code));return;}
    if (['pause','revoke','enable'].includes(operation)) {setView(undefined);refresh();return;}
    if (res.data.status==='delivered' || res.data.status==='reviewed') measurePilot('first_linked_task',link.id);
    setNotice(res.data.failure?message(res.data.failure):'Saved · '+res.data.status);
    reload(x=>x+1);
  }
  if (!recipe) return <p role="alert">This workflow is unavailable. Ask the owner to check the installed apps and review settings.</p>;
  const permission=overview.owner && active;
  const who=overview.instances.find(i=>i.id===link.source);
  const to=overview.instances.find(i=>i.id===link.destination);
  return <div className="space-y-3">
    <p className={muted}>{overview.recipes[link.recipe]?.title??labels[link.recipe]} · {link.status} · revision {link.revision}
      {overview.owner && <> · Approved by {link.approvedBy} on {date(link.approvedAt)}</>}</p>
    {who && to && <p><Link to={softnWorkspacePath(who.id)} className="underline">{who.name}</Link> → <Link to={softnWorkspacePath(to.id)} className="underline">{to.name}</Link></p>}
    <p className={muted}>{recipe.effect}</p>
    {overview.owner && view?.state.requiresReviewer && view.state.requestStatus==='review' &&
      <ReviewerAddress destination={link.destination} link={link.id} action={action}/>}
    {!active && <p>The connection is inactive. Review setup in both apps, then preview the same mapping to reconnect read-only.</p>}
    {error && <p role="alert">{error}</p>}
    <div role="status" className={muted}>{busy?'Saving…':notice}</div>
    <div className="flex flex-wrap gap-2">
      {active && <button type="button" className={action} disabled={busy} onClick={()=>reload(x=>x+1)}>Test and refresh</button>}
      {active && eventCursor && <button className={action} disabled={busy} onClick={()=>changeEvents([''])}>Latest events</button>}
      {permission && overview.flags.write && link.status==='read' && view && recipe.actions.length>0 && <button className={action} onClick={()=>setConfirm('enable')}>Review commands</button>}
      {permission && <button className={action} disabled={busy} onClick={()=>void run('pause')}>Pause</button>}
      {overview.owner && link.status!=='revoked' && <button className={action} onClick={()=>setConfirm('revoke')}>Disconnect</button>}
    </div>
    {confirm==='revoke' && <div className={panel}>This stops live access and holds pending work. Existing documents, movement receipts and audit history remain.
      <button className={primary} disabled={busy} onClick={()=>void run('revoke')}>Confirm disconnect</button>
      <button className={action} onClick={()=>setConfirm('')}>Cancel</button></div>}
    {confirm==='enable' && view && <div className={panel}>{recipe.hireReview||recipe.ticket||recipe.desk?recipe.effect:stock?'Allow reviewed stock movements. Each dispatch or reversal requires separate owner approval.':view.state.assessmentEnabled?'Allow the receiving owner to queue an internal assessment after selecting a core. Each job requires separate approval. The shift action stays open.':view.state.road?'Allow reviewed road requests. Each one needs owner approval. The handover remains open.':'Allow proposals for staff review only. No automatic action closure.'}
      {view.state.avEnabled && <p>The AV owner can confirm a single AV event and checklist after review.</p>}
      {view.state.hallEnabled && <p>The hall owner can also prepare and confirm one booking in this space after review.</p>}
      <button className={primary} disabled={busy} onClick={()=>void run('enable',{confirm:view.digest})}>Enable commands</button>
      <button className={action} onClick={()=>setConfirm('')}>Cancel</button></div>}
    {view && <>
      <p className={muted}>{view.site} · {view.map.source.code} → {view.map.destination.code} · Checked {date(view.asOf)}</p>
      {['standby','rebuild'].includes(link.recipe) && <label className="flex gap-2">
        <input type="checkbox" checked={combined} onChange={e=>{setView(undefined); setCombined(e.target.checked);}}/>
        Include permitted rebuild and standby records for this machine
      </label>}
      {recipe.ticket?<TicketDecision key={view.state.token} destination={link.destination} view={view} busy={busy} act={run}/> :
        recipe.hireReview?<HireReview key={view.state.token} view={view} busy={busy} act={run}/> :
        recipe.desk?<RequestDecision key={JSON.stringify([view.state.requestStatus,view.state.decisionToken,view.state.evidenceRef,view.state.financePeriod])} view={view} busy={busy} act={run}/> :
        link.recipe==='C089'? <RoomReview view={view} busy={busy} act={run}/> : recipe.lookup ? <div className={panel+' space-y-3'}>
        {view.state.destinationOnly ? <p>Open the receiving app to request the current reference.</p> : view.state.references ? <>
          <h4 className="font-semibold">{overview.recipes[link.recipe]?.title??labels[link.recipe]} · Source revision {view.state.sourceRevision}</h4>
          <p className={muted}>{who?.name} · {date(view.asOf)} · {recipe.effect}</p>
          {view.state.downtimeMinutes!=null && <p className="text-xl font-semibold">{view.state.downtimeMinutes} minutes of downtime</p>}
          {view.state.partial && <p className={muted}>Showing the first 50 permitted entries only.</p>}
          {view.state.references.length===0 && <p>No matching live records.</p>}
          {view.state.references.map((row,index)=><div key={index} className="border-t border-slate-300 py-3 dark:border-slate-700">
            <ReferenceFields row={row}/>
          </div>)}
        </> : <>
          <h4 className="font-semibold">Live asset reference · Source revision {view.state.sourceRevision}</h4>
          <p className={muted}>Source · {who?.name??'Asset register'} · {date(view.asOf)}</p>
          <ReferenceFields row={view.state.reference??{}}/>
          <p className={muted}>This lookup cannot edit the asset, authorise hire or certify equipment.</p>
        </>}
      </div> : <>
      {link.recipe==='C157'? <p>Review against action {view.state.action}. {view.map.source.completion_at && <>Workshop completion recorded at {view.map.source.completion_at}. </>} This leaves the action open.</p>:<Summary view={view} destination={to?.id}/>}
      <h4 className="font-semibold">{stock?'Mapped dockets':link.recipe==='C157'?'Completed rebuild':'Shift actions'}</h4>
      {!view.rows.length && <p className={muted}>No matching live records on this page.</p>}
      {view.rows.map(row=><div key={row.id} className="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 py-2 dark:border-slate-700">
        <div><strong>{who?<Link className="underline" to={recordPath(who.id,stock?'dockets':link.recipe==='C157'?'rebuilds':'actions',row.id)}>{row.code}</Link>:row.code}</strong> · {row.status} {row.net_kg!=null && tonnes(row.net_kg)}
          {link.recipe!=='C157' && <p className={muted}>{row.dispatch_date || 'Original shift '+row.origin_shift_id+' · Current '+row.current_shift_id}</p>}</div>
        {commands && view.canPropose && (stock?['issued','voided']:link.recipe==='C157'?['completed']:['open','in_progress','blocked']).includes(row.status)
          && !view.events.some(e=>e.resource_id===row.id && e.status!=='held'
            && !(view.owner && link.recipe==='rebuild' && e.status==='conflict')
            && !(view.owner && stock && e.status==='conflict' && e.failure_code==='period_unavailable')
            && (stock?e.kind===(row.status==='voided'?'docket.voided':'docket.issued')
              : e.status!=='review' || row.version==null || e.sourceVersion==null || e.sourceVersion>=row.version)) &&
          <button className={action} disabled={busy} onClick={()=>void run('propose',{record:row.id,version:row.version})}>
            {stock?row.status==='voided'?'Propose reversal':'Propose transfer':link.recipe==='road'?'Propose inspection':link.recipe==='C157'?'Send completion for review':'Propose rebuild'}</button>}
      </div>)}
      {cursor && <button className={action} onClick={()=>setCursor('')}>First page</button>}
      {view.next && <button className={action} onClick={()=>setCursor(view.next!)}>Next records</button>}
      <h4 className="font-semibold">Review queue · {view.events.filter(e=>e.status==='review').length} awaiting review{view.partial?' on this page':''}</h4>
      {view.partial && <nav aria-label="Review queue pages" className="flex flex-wrap items-center gap-2">
        {eventCursor && <button className={action} disabled={busy} onClick={()=>changeEvents(eventPages.slice(0,-1))}>Newer events</button>}
        {view.eventNext && <button className={action} disabled={busy} onClick={()=>changeEvents([...eventPages,view.eventNext!])}>Older events</button>}
        <p role="status" className={muted}>Page {eventPages.length} · Report totals cover only the entries shown.</p>
      </nav>}
      {view.events.map(e=><div key={e.id} className={panel+' space-y-2'}>
        <p>{e.code} · {e.kind} · {e.status} {e.quantityKg!=null && tonnes(e.quantityKg)} {e.receipt && <> · {e.kind==='road.requested'?'Road request':e.kind==='rebuild.requested'?'Rebuild':'Movement'} {to?<Link className="underline" to={recordPath(to.id,e.kind==='road.requested'?'requests':e.kind==='rebuild.requested'?'rebuilds':'movements',e.receipt)}>{e.receipt}</Link>:e.receipt}</>}</p>
        {e.failure_code && <p role="alert">{message(e.failure_code)} ({e.failure_code})</p>}
        {commands && view.owner && e.status==='review' && !e.receipt && <div className="flex flex-wrap gap-2">
          {view.state.assessment && <RebuildApproval key={e.reviewToken+JSON.stringify(view.state.assessment)} machine={view.map.destination.code}
            event={e} options={view.state.assessment} busy={busy} run={run}/>}
          {view.state.assessmentEnabled && app!==link.destination && overview.flags.events && <p className="w-full text-sm">
            Open <Link className="underline" to={softnWorkspacePath(link.destination)}>Component Rebuilds</Link> to choose a core and approve this assessment.
          </p>}
          {link.recipe==='road' && view.state.road && overview.flags.events && <RoadRequestReview key={e.reviewToken}
            section={view.map.destination.code} event={e} bounds={view.state.road} busy={busy} run={run}/>}
          {stock ? overview.flags.events && (confirm===e.id ?
            <button className={primary} disabled={busy} onClick={()=>void run('approve',{event:e.id,confirm:e.id})}>Confirm {e.kind==='docket.voided'?'return to':'deduction from'} {view.map.destination.code}</button>
            : <button className={action} onClick={()=>setConfirm(e.id)}>Review transfer</button>)
            : <button className={action} disabled={!e.reviewToken || busy} onClick={()=>void run('acknowledge',{event:e.id,reviewToken:e.reviewToken})}>{view.state.road||view.state.assessmentEnabled?'Finish review without sending':'Mark proposal reviewed'}</button>}
          {confirm==='dismiss-'+e.id ? <>
            <label>Reason for dismissal<select className={control} value={reason} onChange={ev=>setReason(ev.target.value)}>
              <option value="">Choose a reason</option><option value="duplicate">Duplicate</option>
              <option value="incorrect_mapping">Incorrect mapping</option><option value="incorrect_quantity">Incorrect quantity</option>
              <option value="unauthorised">Authority missing</option><option value="reviewer_declined">Reviewer declined</option>
            </select></label>
            <button className={action} disabled={busy || !reason} onClick={()=>void run('dismiss',{event:e.id,reason,reviewToken:e.reviewToken})}>Confirm dismissal</button>
            <button className={action} onClick={()=>setConfirm('')}>Cancel</button>
          </> : <button className={action} disabled={busy} onClick={()=>{setReason('');setConfirm('dismiss-'+e.id);}}>Dismiss</button>}
        </div>}
        {e.status==='failed' && e.retry_at && <p className={muted}>Retry after {date(e.retry_at)}</p>}
        {commands && view.owner && overview.flags.events && ['queued','failed'].includes(e.status) &&
          <button className={action} disabled={busy || !!e.retry_at && e.retry_at>view.asOf} onClick={()=>void run(e.status==='queued'?'deliver':'retry',{event:e.id})}>
            {e.status==='queued'?e.kind==='road.requested'?'Send approved road request':e.kind==='rebuild.requested'?'Send approved assessment':'Post approved movement':'Retry delivery'}</button>}
      </div>)}
      {view.events.length>0 && <Report view={view} busy={busy} request={requestReport}/>}
      </>}
      {view.audit.length>0 && <details className={panel}><summary className="cursor-pointer">Recent audit history</summary>
        {view.audit.map((entry,i)=><p className={muted} key={i}>{date(entry.occurred_at)} · {entry.action} · {entry.actor} · {entry.trace_id}</p>)}
      </details>}
    </>}
  </div>;
}

export default function WorkspaceConnections({app,linkedOnly=false}:{app:string;linkedOnly?:boolean}) {
  const [overview,setOverview]=useState<Overview>();
  const [paging,setPaging]=useState(false);
  const [pageFailure,setPageFailure]=useState(false);
  const pageRequest=useRef<symbol|null>(null);
  const more=async()=>{
    if (!overview?.linksNext || paging) return;
    const request=Symbol();
    pageRequest.current=request;
    setPaging(true);
    const result=await api.workspace<Pick<Overview,'links'|'linksNext'>>(app,{operation:'link_page',cursor:overview.linksNext});
    if (request!==pageRequest.current) return;
    setPaging(false);
    setPageFailure(!result.data);
    if (!result.data) return;
    const links=new Map(overview.links.map(item=>[item.id,item]));
    for(const item of result.data.links) links.set(item.id,item);
    setOverview({...overview,links:[...links.values()],linksNext:result.data.linksNext});
  };
  const [revision,setRevision]=useState(0);
  const {search}=useLocation();
  const requested=linkedOnly?'':new URLSearchParams(search).get('connection')??'';
  const [selected,setSelected]=useState(requested);
  const [open,setOpen]=useState(!!requested);
  const [failure,setFailure]=useState(false);
  const section=useId();
  const button=useRef<HTMLButtonElement>(null);
  useEffect(()=>{
    let active=true;
    void api.workspace<Overview>(app).then(result=>{
      if (!active) return;
      if (result.data?.enabled) {
        setOverview(result.data);
        if (linkedOnly) setSelected(result.data.links.find(i=>['read','commands'].includes(i.status))?.id??'');
      }
      else { setOverview(undefined);setFailure(!!result.error); }
    });
    return ()=>{active=false;pageRequest.current=null;};
  },[app,revision,linkedOnly]);
  const refresh=()=>{pageRequest.current=null;setPaging(false);setPageFailure(false);setOverview(undefined);setSelected(requested);setFailure(false);setRevision(r=>r+1);};
  if (linkedOnly && !overview?.linksNext && !overview?.links.some(i=>['read','commands'].includes(i.status))) return null;
  if (failure) return <button className={action} onClick={refresh}>Retry connections</button>;
  if (!overview) return null;
  // The manifest list includes opt-in packs. An owner may have workspace
  // access while this particular pack is off. Keep existing links manageable.
  if (overview.owner && !overview.links.length && !overview.linksNext &&
      !overview.instances.some(item=>item.id===app)) return null;
  const current=overview.links.find(i=>i.id===selected);
  return <section aria-label="Connections" className={panel+' space-y-3 break-words text-sm text-slate-900 dark:text-slate-100 [overflow-wrap:anywhere]'}
    onKeyDown={e=>{if (e.key==='Escape' && open) {setOpen(false);button.current?.focus();}}}>
    <div className="flex flex-wrap items-center justify-between gap-2">
      <div><h3 className="flex items-center gap-2 font-semibold"><Link2 aria-hidden="true" className="size-5"/>Connections</h3>
        <p className={muted}>{overview.links.length}{overview.linksNext?'+':''} configured</p></div>
      <button ref={button} aria-expanded={open} aria-controls={section} onClick={()=>setOpen(!open)} className={action}>
        {open?'Close connections':linkedOnly?'View linked records':'Manage connections'}</button>
    </div>
    <div id={section} hidden={!open}>
      {open && <>
        <div className="mb-3 flex items-center gap-2 text-sm"><ShieldCheck aria-hidden="true" className="size-5"/>Each app keeps its own data. Only approved references are visible.</div>
        <div className="mb-4 flex flex-wrap gap-2">
          {!linkedOnly && overview.owner && <button className={action} aria-pressed={!selected} onClick={()=>setSelected('')}><Database className="size-4" aria-hidden="true"/>New link or reconnect</button>}
          {!linkedOnly && overview.owner && overview.businesses.length>0 && <button className={action} aria-pressed={selected==='business'} onClick={()=>setSelected('business')}>All business connections</button>}
          {overview.links.map(link=><button key={link.id} className={action} aria-pressed={selected===link.id} onClick={()=>setSelected(link.id)}>
            {selected===link.id && <Check className="size-4" aria-hidden="true"/>}{overview.recipes[link.recipe]?.title??labels[link.recipe]} · {link.id.slice(0,6)} · {link.status}</button>)}
        </div>
        {overview.linksNext && <button className={action+' mb-3'} disabled={paging} type="button" onClick={()=>void more()}>
          {paging?'Loading connections…':pageFailure?'Retry loading connections':'Show more connections'}
        </button>}
        {selected==='business' && overview.owner && !linkedOnly ? <BusinessConnections app={app} overview={overview} labels={labels} refresh={refresh}/> : current ? <LinkView key={current.id+'-'+current.revision} app={app} link={current} overview={overview} refresh={refresh}/> :
          !linkedOnly && overview.owner && <Wizard app={app} overview={overview} onDone={refresh}/>}
      </>}
    </div>
  </section>;
}
