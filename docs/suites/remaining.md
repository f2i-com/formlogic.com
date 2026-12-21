# Suite connections awaiting installed verification

These routes have no installed suite workflow. Earlier guest or policy tests may cover only part of a route. Each row links to the recorded evidence and describes the outstanding requirement. A successful recheck alone does not authorise activation.

Run `python -B scripts/suites/progress.py --check --resume C442` with any ID below for its app versions, fields and test references. Use `python -B scripts/connections/recheck.py ID` to list the existing installed tests. Re-run them in isolated databases using [the verification instructions](route-verification.md).

## Finance (68)

| ID | Source → destination | Required controls | Evidence or dependency |
|---|---|---|---|
| [C003](../connections/reviews/factory.json) | FL-001 → FL-250 | finance | The charge is customer-facing. Never infer internal cost from a charge alone. Requires the finance approval record and a future receipt-bound cost action. |
| [C014](../connections/reviews/settlement.json) | FL-007 → FL-030 | finance | Period-end count for one mapped site and component using the latest movement and its dispatch revision. Require an active local package and contract with one submitted claim for the exact period end. No rental rate, fee, cumulative monetary claim or day count is calculated. Specialist sign-off and live host approval storage remain outstanding. |
| [C018](../connections/reviews/renewal.json) | FL-009 → FL-246 | finance | Planned end is a review date. It never extends a cabin booking, orders a move or resolves a clash. |
| [C020](../connections/reviews/renewal.json) | FL-010 → FL-246 | private, finance | No loaner, student detail, charge or repair history. Verify aliases and finance authority. |
| [C022](../connections/reviews/finance.json) | FL-011 → FL-250 | finance | Evidence only. A separate authorised destination action and atomic receipt are required before any cost allocation. |
| [C029](../connections/reviews/finance.json) | FL-015 → FL-242 | finance | Draft comparison only. No quote issue, renewal, approval or changes to accepted snapshots. |
| [C034](../connections/reviews/finance.json) | FL-018 → FL-242 | finance | Net area is a REAL value on a selection. Require exact versioned measurements and an approved finish vocabulary. |
| [C036](../connections/reviews/finance.json) | FL-019 → FL-250 | finance | Access delay is not working time. Require an approved duration from the timesheet authority. |
| [C038](../connections/reviews/finance.json) | FL-020 → FL-242 | finance | Run lengths are mutable. Require a length snapshot belonging to the exact accepted estimate. |
| [C044](../connections/reviews/settlement.json) | FL-023 → FL-030 | finance | Every scope line must have a priced amount and exclusions must be waived. Even an acknowledged incomplete award is withheld. Local contract, trade and package setup require separate review. Specialist sign-off and live host approval storage remain outstanding. |
| [C045](../connections/reviews/settlement.json) | FL-024 → FL-030 | finance | Require the selected pour to be bound to an active contract at the approved revision. Exclude disputes, duplicate supplier dockets and pours with live returns. Volume evidence only. Specialist sign-off and live host approval storage remain outstanding. |
| [C048](../connections/reviews/finance.json) | FL-026 → FL-250 | finance | Evidence only. A separate authorised destination action and atomic receipt are required before any cost allocation. |
| [C050](../connections/reviews/finance.json) | FL-027 → FL-242 | finance | Draft comparison only. No quote issue, renewal, approval or changes to accepted snapshots. |
| [C054](../connections/reviews/finance.json) | FL-030 → FL-250 | finance | Evidence only. A separate authorised destination action and atomic receipt are required before any cost allocation. |
| [C055](../connections/reviews/finance.json) | FL-031 → FL-242 | finance | Draft comparison only. No quote issue, renewal, approval or changes to accepted snapshots. |
| [C057](../connections/reviews/finance.json) | FL-032 → FL-250 | finance | Evidence only. A separate authorised destination action and atomic receipt are required before any cost allocation. |
| [C067](../connections/reviews/settlement.json) | FL-040 → FL-225 | private, finance | Remaining positive loss for a lodged or offered claim with required evidence present. A replacement reduces exposure once. Exclude photographs, contact information and carrier notes. Specialist sign-off and live host approval storage remain outstanding. |
| [C069](../connections/reviews/finance.json) | FL-041 → FL-242 | finance | Draft comparison only. No quote issue, renewal, approval or changes to accepted snapshots. |
| [C073](../connections/reviews/settlement.json) | FL-044 → FL-225 | private, finance | One active line tied to one fully approved matching scope and amount. No vehicle identifiers, customer information, repairs or stage changes. Specialist sign-off and live host approval storage remain outstanding. |
| [C077](../connections/reviews/finance.json) | FL-046 → FL-242 | finance | Draft comparison only. No quote issue, renewal, approval or changes to accepted snapshots. |
| [C084](../connections/reviews/renewal.json) | FL-051 → FL-246 | finance | Actual expiry reconciliation only. Notice and next billing dates do not establish the term end. No unit availability change. |
| [C092](../connections/reviews/renewal.json) | FL-057 → FL-246 | finance | No draft amendments, lease execution or notices. |
| [C100](../connections/reviews/settlement.json) | FL-065 → FL-058 | finance | Single charged loss reconciled to its pack and property. Verify the receiving property owner and revision separately. Multiple losses, waived charges and unconfirmed property mappings require review. Specialist sign-off and live host approval storage remain outstanding. |
| [C111](../connections/reviews/settlement.json) | FL-073 → FL-099 | finance | Require account-scoped consent and one dispatched allocation linked to the exact bag. No prices or implied bag-to-carton conversion. The receiver needs a product mapping and its own price authority. Specialist sign-off and live host approval storage remain outstanding. |
| [C119](../connections/reviews/finance.json) | FL-079 → FL-250 | finance | Evidence only. A separate authorised destination action and atomic receipt are required before any cost allocation. |
| [C125](../connections/reviews/settlement.json) | FL-084 → FL-206 | finance | Bind the consignment item to an existing sold original with a matching gallery sale, gross and net artist proceeds. Exclude refunded and settled items. No payment or work status change. Specialist sign-off and live host approval storage remain outstanding. |
| [C127](../connections/reviews/finance.json) | FL-085 → FL-242 | finance | Build approval does not attest one option version. Require an immutable approved option list. |
| [C132](../connections/reviews/collection.json) | FL-090 → FL-244 | finance, handoff | FL-090 releases are terminal. Stage only paid but unreleased reservations. Requires independent finance review. No receipts, collector or ID details. The receiving app retains identity, payment and release checks. |
| [C163](../connections/reviews/specialist.json) | FL-112 → FL-119 | finance, ledger | No BCM, LCM or inferred densities. Requires current reviewed product crosswalk and external duplicate check. Re-read before finance review. |
| [C166](../connections/reviews/specialist.json) | FL-115 → FL-119 | finance, ledger | FL-115 surveys have no revision column. The trusted host must retain reviewed tuple and period revision, plus current rate and contract mappings. |
| [C168](../connections/reviews/specialist.json) | FL-117 → FL-119 | finance, ledger | Requires a versioned event-level finance decision, contract and rule to allocate payable non-overlapping minutes, plus decision timestamp. Paired-pack denial only. |
| [C170](../connections/reviews/specialist.json) | FL-119 → FL-250 | finance | Host must establish currency continuity, approved version, duplicates and independent reviewer. Paid, cancelled and closed periods excluded. |
| [C235](../connections/reviews/settlement.json) | FL-184 → FL-185 | finance | Only approved awards within the decided round budget and request limits. Any declared or confirmed conflict blocks the application. No scores, panel reasons, names, minutes or disbursements. Specialist sign-off and live host approval storage remain outstanding. |
| [C263](../connections/reviews/finance.json) | FL-211 → FL-250 | finance | Evidence only. A separate authorised destination action and atomic receipt are required before any cost allocation. |
| [C264](../connections/reviews/renewal.json) | FL-212 → FL-246 | finance | Client approval alone is insufficient. No domains, receipts, credentials, costs or renewal commands. |
| [C276](../connections/reviews/finance.json) | FL-224 → FL-250 | finance | Evidence only. A separate authorised destination action and atomic receipt are required before any cost allocation. |
| [C286](../connections/reviews/specialist.json) | FL-234 → FL-250 | private, finance | Host must bind existing labour checks to the entry and timesheet before review. No roster, rejected, exported or duplicate labour. Writing would require separate local worker and hours semantics. |
| [C294](../connections/reviews/finance.json) | FL-242 → FL-250 | finance | Evidence only. A separate authorised destination action and atomic receipt are required before any cost allocation. |
| [C298](../connections/reviews/finance.json) | FL-246 → FL-242 | finance | Draft comparison only. No quote issue, renewal, approval or changes to accepted snapshots. |
| [C301](../connections/reviews/factory.json) | FL-249 → FL-092 | finance | FL-092 rates are for labour. Compare against a mapped component only. Any future update needs separate finance approval, preserving historical snapshots. |
| [C302](../connections/reviews/factory.json) | FL-250 → FL-242 | finance | Needs an audited finance approval for the service mapping, minimum group, dates and aggregate before sharing. Fractional-cent averages require a reviewed rounding rule. Accepted quotes stay unchanged. |
| [C309](../connections/reviews/finance.json) | FL-007 → FL-250 | finance | Evidence only. A separate authorised destination action and atomic receipt are required before any cost allocation. |
| [C316](../connections/reviews/finance.json) | FL-023 → FL-250 | finance | Evidence only. A separate authorised destination action and atomic receipt are required before any cost allocation. |
| [C319](../connections/reviews/renewal.json) | FL-030 → FL-246 | finance | DLP expiry is the planned review date for outstanding retention. No actual release or cumulative claim amount is transmitted. |
| [C326](../connections/reviews/finance.json) | FL-043 → FL-242 | finance | Draft comparison only. No quote issue, renewal, approval or changes to accepted snapshots. |
| [C335](../connections/reviews/finance.json) | FL-058 → FL-250 | finance | Evidence only. A separate authorised destination action and atomic receipt are required before any cost allocation. |
| [C348](../connections/reviews/finance.json) | FL-076 → FL-250 | finance | Evidence only. A separate authorised destination action and atomic receipt are required before any cost allocation. |
| [C352](../connections/reviews/finance.json) | FL-084 → FL-250 | finance | Evidence only. A separate authorised destination action and atomic receipt are required before any cost allocation. |
| [C354](../connections/reviews/finance.json) | FL-088 → FL-242 | finance | Draft comparison only. No quote issue, renewal, approval or changes to accepted snapshots. |
| [C355](../connections/reviews/settlement.json) | FL-089 → FL-090 | private, finance | Outstanding positive balance for an active order. A later payment invalidates the review even if the order revision is unchanged. No client details, appointment dates or automatic instalment plan. Specialist sign-off and live host approval storage remain outstanding. |
| [C357](../connections/reviews/settlement.json) | FL-092 → FL-093 | finance | One kilogram output only. Require a released revision before the snapshot and no later product edit. The creator stamp alone cannot authorise finance release. No BOM expansion, setup charge, margin or quote edit. Specialist sign-off and live host approval storage remain outstanding. |
| [C361](../connections/reviews/finance.json) | FL-099 → FL-242 | finance | Draft comparison only. No quote issue, renewal, approval or changes to accepted snapshots. |
| [C365](../connections/reviews/finance.json) | FL-103 → FL-250 | finance | Evidence only. A separate authorised destination action and atomic receipt are required before any cost allocation. |
| [C376](../connections/reviews/finance.json) | FL-122 → FL-250 | finance | Evidence only. A separate authorised destination action and atomic receipt are required before any cost allocation. |
| [C380](../connections/reviews/finance.json) | FL-127 → FL-242 | finance | No approved currency on the proposal or settings. Do not substitute the deposit for a quote total. |
| [C393](../connections/reviews/finance.json) | FL-152 → FL-242 | finance | Draft comparison only. No quote issue, renewal, approval or changes to accepted snapshots. |
| [C394](../connections/reviews/finance.json) | FL-154 → FL-250 | private, finance | Evidence only. A separate authorised destination action and atomic receipt are required before any cost allocation. |
| [C396](../connections/reviews/finance.json) | FL-157 → FL-250 | finance | Evidence only. A separate authorised destination action and atomic receipt are required before any cost allocation. |
| [C422](../connections/reviews/finance.json) | FL-199 → FL-250 | finance | Evidence only. A separate authorised destination action and atomic receipt are required before any cost allocation. |
| [C426](../connections/reviews/finance.json) | FL-205 → FL-242 | finance | Draft comparison only. No quote issue, renewal, approval or changes to accepted snapshots. |
| [C430](../connections/reviews/finance.json) | FL-209 → FL-242 | finance | Draft comparison only. No quote issue, renewal, approval or changes to accepted snapshots. |
| [C431](../connections/reviews/renewal.json) | FL-211 → FL-246 | finance | A billing cycle is not proof of contract expiry. Require explicit owner-confirmed boundary equal to the existing FL-246 end date. No minute or balance changes. |
| [C433](../connections/reviews/renewal.json) | FL-214 → FL-246 | private, finance | Require explicit owner confirmation that the renewal boundary equals the existing FL-246 term end. No seat assignment, subscriber or costs. |
| [C436](../connections/reviews/finance.json) | FL-218 → FL-242 | finance | Draft comparison only. No quote issue, renewal, approval or changes to accepted snapshots. |
| [C439](../connections/reviews/finance.json) | FL-224 → FL-242 | finance | Draft comparison only. No quote issue, renewal, approval or changes to accepted snapshots. |
| [C440](../connections/reviews/finance.json) | FL-228 → FL-250 | finance | Physical receipt lacks an approved line expense. Require a reconciled supplier invoice. |
| [C446](../connections/reviews/finance.json) | FL-239 → FL-250 | finance | Evidence only. A separate authorised destination action and atomic receipt are required before any cost allocation. |
| [C450](../connections/reviews/finance.json) | FL-249 → FL-250 | finance | Evidence only. A separate authorised destination action and atomic receipt are required before any cost allocation. |

## Lookup (1)

| ID | Source → destination | Required controls | Evidence or dependency |
|---|---|---|---|
| [C442](../connections/reviews/lookups.json) | FL-232 → FL-164 | private, workforce, read-only | FL-232 requests.role_title is optional free text. Neither a canonical skill nor a published role-to-skill relationship is available. C442 contains only role_ref and skill_ref, which cannot satisfy workforce scheduling restrictions. Requires a verified published source and an approved change to the design or policy. |

## Propose (95)

| ID | Source → destination | Required controls | Evidence or dependency |
|---|---|---|---|
| [C006](../connections/reviews/field.json) | FL-003 → FL-243 | ledger | A kit handover does not establish item custody or a precise return time. Require an approved item schedule. |
| [C007](../connections/reviews/request.json) | FL-202 → FL-003 | private | Shoot date without start or end. Require a timed kit list and explicit party-independent mapping. |
| [C008](../connections/reviews/field.json) | FL-004 → FL-082 | standard | due_ready_date lacks a due instant. Obtain a dated cleaning slot and approved service code. |
| [C012](../connections/reviews/field.json) | FL-006 → FL-121 | standard | No contracted waste service code on a visit. Require an authorised service selection. |
| [C013](../connections/reviews/field.json) | FL-007 → FL-035 | handoff | A docket total cannot identify each component. Restrict the handoff to an opaque consignment and resolve the manifest locally. |
| [C015](../connections/reviews/sourcing.json) | FL-008 → FL-249 | private, ledger | Never clears a quarantine, places a household charge or conveys household records. |
| [C017](../connections/reviews/field.json) | FL-009 → FL-035 | handoff | Origin and destination labels cannot serve as location grants. Require separate local location bindings. |
| [C019](../connections/reviews/materials.json) | FL-010 → FL-097 | private, ledger | The repair has a free-text fault summary and a calendar estimate. A controlled fault code and precise deadline are both missing. Do not infer either from bench notes. |
| [C024](../connections/reviews/roster.json) | FL-012 → FL-231 | private, workforce | Restricted roster preview only. Never assign a worker, grant access, infer competence or create payroll entries. |
| [C025](../connections/reviews/field.json) | FL-013 → FL-028 | standard | created_at does not establish issuance. Require an issued board revision with an issue timestamp. |
| [C026](../connections/reviews/session.json) | FL-013 → FL-234 | private, workforce | A locked board snapshot supplies neither approved minutes nor an approved job. Require signed work time. |
| [C027](../connections/reviews/field.json) | FL-014 → FL-052 | standard | An applied treatment cannot establish a follow-up deadline. Require a separate escalation schedule. |
| [C030](../connections/reviews/roster.json) | FL-015 → FL-231 | private, workforce | Next visit date and estimated duration give no published start time. Require a dated appointment. |
| [C031](../connections/reviews/field.json) | FL-016 → FL-243 | ledger | Evidence preview only. Confirm the authorised destination operation, mapping and reviewer before release. |
| [C043](../connections/reviews/field.json) | FL-023 → FL-229 | standard | A due date and document URL cannot establish a scoped invitation or precise closing instant. Request explicit tender issuance. |
| [C046](../connections/reviews/field.json) | FL-024 → FL-035 | handoff | A pour date cannot authorise a truck window. Resolve the load and capacity within the destination using a consignment reference. |
| [C051](../connections/reviews/field.json) | FL-028 → FL-052 | standard | Require a confirmed common-area classification, approved defect taxonomy and priority before referral. |
| [C052](../connections/reviews/field.json) | FL-029 → FL-022 | standard | An issue ticket with file_id is insufficient to prove an issued survey revision. Require the sealed survey release. |
| [C056](../connections/reviews/field.json) | FL-032 → FL-121 | standard | A date and a time window label do not certify a precise instant. Require a confirmed time with source zone. |
| [C060](../connections/reviews/dispatch.json) | FL-035 → FL-036 | handoff | Require a separately approved dock plan. Never substitute the driver, vehicle registration, occupied positions or dispatch time. Keep pallet count local. |
| [C065](../connections/reviews/request.json) | FL-038 → FL-031 | private | Manual review only. Destination revalidation and a supported domain action are still required for execution. |
| [C066](../connections/reviews/support.json) | FL-039 → FL-220 | private | Require a locally resolved contact. No message, charge, credit, address or identity leaves the guest. |
| [C068](../connections/reviews/field.json) | FL-043 → FL-041 | standard | A delivery date cannot identify the service package or due instant. Require a dated detailing order. |
| [C070](../connections/reviews/field.json) | FL-042 → FL-243 | ledger | Evidence preview only. Confirm the authorised destination operation, mapping and reviewer before release. |
| [C072](../connections/reviews/request.json) | FL-043 → FL-049 | private | Free-text model and variant cannot supply an approved auction model code. Require an explicit model vocabulary. |
| [C075](../connections/reviews/trace.json) | FL-045 → FL-098 | ledger | Neither the source reservation nor the warehouse order records a route. Van identity and service zone cannot establish route_ref. Require an approved route source and pane unit before any proposal. |
| [C082](../connections/reviews/request.json) | FL-050 → FL-176 | private | Manual review only. Destination revalidation and a supported domain action are still required for execution. Declared wave capacity is a limit, never a count of current vacancies. |
| [C083](../connections/reviews/session.json) | FL-050 → FL-182 | private | An estimated arrival lacks a duty end and a role assignment. Require a dated, approved duty window. |
| [C086](../connections/reviews/request.json) | FL-052 → FL-023 | standard | A strata vote alone cannot establish a tender scope and closing deadline. Require the separately issued scope. |
| [C087](../connections/reviews/request.json) | FL-053 → FL-028 | standard | A fixture describes inventory without an inspection. Use an issued observation with condition and inspection time. |
| [C093](../connections/reviews/request.json) | FL-058 → FL-065 | standard | Stay dates and nights cannot prove a precise checkout or linen count. Require a signed linen request. |
| [C095](../connections/reviews/request.json) | FL-060 → FL-034 | standard | Placement does not establish a delivery window. Require a current released delivery order. |
| [C096](../connections/reviews/request.json) | FL-061 → FL-069 | standard | Occupancy counts do not establish activity consent, selected operator or visit date. Require an explicit opt-in. |
| [C097](../connections/reviews/specialist.json) | FL-062 → FL-065 | standard | Needs measured SKU quantities per task, collection instant with time zone and approved pack and property mapping. FL-065 soiled_bags_collected is a bag count. Paired denial only. |
| [C109](../connections/reviews/collection.json) | FL-072 → FL-244 | handoff | No box count, customer, cake design or allergy information. The receiving app retains identity, payment and release checks. |
| [C113](../connections/reviews/collection.json) | FL-075 → FL-244 | handoff | No weight, cost or label information leaves the butcher. Cold storage remains a local requirement. The receiving app retains identity, payment and release checks. |
| [C116](../connections/reviews/collection.json) | FL-077 → FL-244 | handoff | FL-077 pickups are terminal outcomes. Use them only to exclude completed or diverted boxes. No quantity, proof or subscriber details. The receiving app retains identity, payment and release checks. |
| [C118](../connections/reviews/request.json) | FL-079 → FL-192 | standard | Power availability is a flag. Require an exact unit load and timed site allocation. |
| [C122](../connections/reviews/collection.json) | FL-081 → FL-244 | handoff | Latest completed task only. Do not infer collection or whole-ticket readiness. The receiving app retains identity, payment and release checks. |
| [C123](../connections/reviews/collection.json) | FL-082 → FL-244 | handoff | Requires a receiving shelf with free bag capacity. No contractor, tag or locker code is transmitted. The receiving app retains identity, payment and release checks. |
| [C130](../connections/reviews/materials.json) | FL-088 → FL-091 | ledger | Total nominal length of one approved two-rail line. Preserve the original cut line identity. A saw operator still needs the dimensions, mitre allowance and stock selection. Host activation and an authorised native action remain outstanding. |
| [C143](../connections/reviews/request.json) | FL-101 → FL-129 | standard | Variety identity does not establish a species crosswalk or an approved planting quantity. Require a released planting allocation. |
| [C146](../connections/reviews/materials.json) | FL-104 → FL-097 | ledger | Logs have work, travel and weather minutes and hectares. These measures cannot establish the absolute machine meter or its reading time required by FL-097. |
| [C152](../connections/reviews/materials.json) | FL-110 → FL-035 | handoff | Handoff permits only the scoped dispatch reference here. The host must confirm the local route, contact and handling requirements. Exclude bale count, weight and unit from this grant. Only the receiver can assess load capacity. Host activation and an authorised native action remain outstanding. |
| [C164](../connections/reviews/specialist.json) | FL-113 → FL-120 | ledger | Requires an approved, versioned bill of materials with line identity, quantity, unit and local job crosswalk. Paired-pack denial only. |
| [C172](../connections/reviews/support.json) | FL-121 → FL-220 | private | Require a locally resolved contact. No message, charge, credit, address or identity leaves the guest. Use the closed reason vocabulary. Never expose the generated incident number. |
| [C178](../connections/reviews/request.json) | FL-127 → FL-013 | standard | An approval date and option revision cannot establish an exact approved array and site instant. Require signed array release. |
| [C179](../connections/reviews/request.json) | FL-128 → FL-109 | standard | A period reading date lacks a reading instant. Require an actual timestamp and an explicit choice of register or consumption. |
| [C182](../connections/reviews/request.json) | FL-131 → FL-132 | standard | Boarding dates and check-in events cannot authorise a grooming slot. Require a separate service selection and time. |
| [C204](../connections/reviews/roster.json) | FL-153 → FL-231 | private, workforce | Restricted roster preview only. Never assign a worker, grant access, infer competence or create payroll entries. |
| [C207](../connections/reviews/request.json) | FL-156 → FL-159 | standard | A procurement request lacks a selected sample and loan deadline. Require the exact sample and loan window. |
| [C221](../connections/reviews/sourcing.json) | FL-170 → FL-249 | private, ledger | No teacher or loan data. No issue authority or restocking operation. |
| [C222](../connections/reviews/request.json) | FL-171 → FL-180 | standard | The fixture sets playing slots. Require an approved equipment manifest with quantities and units. |
| [C226](../connections/reviews/sourcing.json) | FL-175 → FL-249 | private, ledger | No invitations, names or results released. Does not award a rank or order belts. |
| [C231](../connections/reviews/custody.json) | FL-180 → FL-243 | ledger | Requires active mapped asset at the stocktake location and no prior count. Provides review evidence only, never substitutes for a physical scan. |
| [C234](../connections/reviews/materials.json) | FL-183 → FL-187 | private | Require a current reviewer-approved supply to request binding and exact category and unit agreement. No free-text product matching. Share the requested quantity only. Keep household details local. Host activation and an authorised native action remain outstanding. |
| [C241](../connections/reviews/media.json) | FL-190 → FL-204 | private | No presenter, series owner, recording or sponsor copy. No changes to an existing episode. |
| [C245](../connections/reviews/roster.json) | FL-194 → FL-231 | private, workforce | Restricted roster preview only. Never assign a worker, grant access, infer competence or create payroll entries. |
| [C252](../connections/reviews/media.json) | FL-201 → FL-091 | ledger | Review only. No production order or inventory posting. The print app remains the authority for proof approval. |
| [C255](../connections/reviews/media.json) | FL-204 → FL-210 | private | Recording day alone cannot establish a due instant. Requires an approved clock. No studio availability assurance or booking. |
| [C281](../connections/reviews/support.json) | FL-229 → FL-224 | standard | A submission is not an award. Require verified award evidence and a contractual delivery date. Paired denial only. |
| [C290](../connections/reviews/checklist.json) | FL-238 → FL-248 | private | Private alias and date only. No suggestion text, contributor identities or edits to locked template versions. |
| [C306](../connections/reviews/custody.json) | FL-003 → FL-243 | ledger | Require unique destination code, serial and approved location. Never use gear name as model code. |
| [C311](../connections/reviews/custody.json) | FL-010 → FL-243 | private, ledger | Only the revocable instrument alias may leave. Reconcile serials locally before registration. |
| [C318](../connections/reviews/roster.json) | FL-028 → FL-231 | private, workforce | Due date provides neither due instant nor duration. Require an appointed repair slot. |
| [C320](../connections/reviews/request.json) | FL-031 → FL-040 | standard | Damage counts and narrative cannot determine one authorised exception code. Require an issued structured exception. |
| [C322](../connections/reviews/request.json) | FL-034 → FL-036 | handoff | A time window label cannot supply two precise instants. Require an opaque consignment with a dated window. |
| [C325](../connections/reviews/roster.json) | FL-039 → FL-231 | private, workforce | The run date and stop counts do not establish planned start and duration. Use the schedule owner. |
| [C327](../connections/reviews/materials.json) | FL-044 → FL-091 | ledger | Part types describe OEM, aftermarket, recycled or consumable parts. A base or supplementary estimate approval cannot establish an in-house fabrication instruction. A build decision and manufacturing specification are missing. |
| [C329](../connections/reviews/roster.json) | FL-048 → FL-231 | private, workforce | A lift time alone cannot establish the end of the operator booking. Require a crane booking interval. |
| [C330](../connections/reviews/request.json) | FL-049 → FL-041 | private | A vehicle description lacks an authoritative vehicle crosswalk and detailing due time. Require a timed work request. |
| [C336](../connections/reviews/custody.json) | FL-060 → FL-243 | ledger | The bay alias must match a reviewed active destination location. No address or customer property. |
| [C351](../connections/reviews/materials.json) | FL-083 → FL-106 | standard | The arrangement stores a free-text stem summary. There is no per-variety stem recipe or dated requirement in this record. Do not parse notes or treat the arrangement quantity as a stem count. |
| [C353](../connections/reviews/collection.json) | FL-087 → FL-244 | handoff | A raw arrival does not select a recipient. No title, ISBN, reader or queue data. The receiving app retains identity, payment and release checks. |
| [C356](../connections/reviews/factory.json) | FL-091 → FL-234 | private, workforce | Use a separately approved published schedule from C283 and ask an authorised person to enter actual time. Only C286 may convey approved labour cost. |
| [C360](../connections/reviews/factory.json) | FL-098 → FL-033 | handoff | The source lacks a distinct parcel count. A readiness review cannot authorise collection or mark a delivery complete. |
| [C366](../connections/reviews/roster.json) | FL-104 → FL-231 | private, workforce | Calendar day boundaries cannot stand in for shift start and end. Use the approved machine schedule. |
| [C368](../connections/reviews/request.json) | FL-109 → FL-104 | standard | A zone reading with elapsed minutes lacks an authorised field and exact interval. Require a dated irrigation plan. |
| [C372](../connections/reviews/custody.json) | FL-114 → FL-243 | private, ledger | The rack alias must match the destination location. No sample history, depth or exploration data. |
| [C373](../connections/reviews/materials.json) | FL-116 → FL-120 | ledger | One scheduled work order and its active primary section. The planned day is the date the kit is needed. No kit contents, stock movement or road closure decision. Host activation and an authorised native action remain outstanding. |
| [C374](../connections/reviews/roster.json) | FL-118 → FL-231 | private, workforce | Cleaning deadline alone cannot establish start and duration. Require an explicit turnaround appointment. |
| [C379](../connections/reviews/roster.json) | FL-126 → FL-231 | private, workforce | Visit dates and recorded work hours cannot prove an approved crew schedule. Require a dispatch window. |
| [C381](../connections/reviews/materials.json) | FL-130 → FL-097 | ledger | Latest recorded failed post-repair test requiring further work. The code describes the failed test only. No fault diagnosis, salvage decision or clearance to donate. Host activation and an authorised native action remain outstanding. |
| [C382](../connections/reviews/roster.json) | FL-131 → FL-231 | private, workforce | Completed sanitation evidence has no planned start or duration. Require a scheduled task. |
| [C390](../connections/reviews/sourcing.json) | FL-147 → FL-249 | private, ledger | Compare only, without allocating a frame or changing a collection. |
| [C397](../connections/reviews/request.json) | FL-159 → FL-082 | standard | A multi-piece return lacks a selected piece, service and due date. Require a per-piece cleaning instruction. |
| [C403](../connections/reviews/sourcing.json) | FL-168 → FL-249 | private, ledger | Aliases and count only. No pupil, family or exchange record leaves the source. |
| [C404](../connections/reviews/materials.json) | FL-170 → FL-097 | private, ledger | Open required-component damage with matching return check and incomplete or quarantined kit. Exclude teacher and borrower details. The kit remains unavailable until its own checks pass. Host activation and an authorised native action remain outstanding. |
| [C418](../connections/reviews/media.json) | FL-193 → FL-201 | standard | FL-193 shows have no cleared artwork reference, print quantity or print unit. A separate approved artwork authority is needed. |
| [C420](../connections/reviews/roster.json) | FL-196 → FL-231 | private, workforce | Restricted roster preview only. Never assign a worker, grant access, infer competence or create payroll entries. |
| [C423](../connections/reviews/roster.json) | FL-200 → FL-231 | private, workforce | Restricted roster preview only. Never assign a worker, grant access, infer competence or create payroll entries. |
| [C424](../connections/reviews/media.json) | FL-202 → FL-203 | private | No authoritative edit due_at. Selection deadlines are unrelated. No image, licence or permission to reuse or publish media. |
| [C437](../connections/reviews/custody.json) | FL-219 → FL-243 | ledger | Owner-only registration proposal with reviewed room mapping and unique serial and code, including prior disposed assets. |
| [C443](../connections/reviews/sourcing.json) | FL-233 → FL-249 | private, ledger | No worker allocation, return or allowance consumption. |
| [C447](../connections/reviews/request.json) | FL-240 → FL-232 | private, workforce | Team minimums cannot prove role, site or uncovered count. Require a published gap after reconciling roster capacity. |

## Restricted (64)

| ID | Source → destination | Required controls | Evidence or dependency |
|---|---|---|---|
| [C009](../connections/reviews/request.json) | FL-161 → FL-004 | private | A catalogue costume does not document sized demand. Require released order lines with dated fulfilment windows. |
| [C033](../connections/reviews/request.json) | FL-017 → FL-054 | private | A sealed release can contain multiple keys. Require an immutable released key line and exact count per line. |
| [C088](../connections/reviews/custody.json) | FL-054 → FL-236 | private, workforce | Key return time is not a schedule window. Reconcile receipts locally, retaining security details in FL-054. Requires a separately reviewed custody permission and minimal contract before exchange. Paired denial only. |
| [C103](../connections/reviews/request.json) | FL-067 → FL-062 | private | A named guest allocation cannot establish an approved bed block by room type. Require de-identified group totals. |
| [C106](../connections/reviews/request.json) | FL-070 → FL-068 | private | A baggage ticket lacks a dedicated lost-property location authority and declaration. Require explicit unclaimed release. |
| [C131](../connections/reviews/specialist.json) | FL-089 → FL-081 | private | A separate fitting approval, calendar and local customer mapping are required for scheduling. Impossible and conflicting dates are blocked. |
| [C145](../connections/reviews/request.json) | FL-103 → FL-136 | private | Grazing herd movement is aggregated. Require an individual horse transfer and verified origin and destination. |
| [C165](../connections/reviews/request.json) | FL-114 → FL-125 | private | A dispatch date cannot prove an individual sample seal. Require container-level seal event and sample manifest. |
| [C169](../connections/reviews/request.json) | FL-231 → FL-118 | private | Manual review only. Destination revalidation and a supported domain action are still required for execution. Published accommodation request only. Do not use for attendance, pay or access. |
| [C176](../connections/reviews/request.json) | FL-125 → FL-129 | private | Receipt code lists and dates cannot prove a plot-level receipt instant. Require a scoped sample receipt without lab results. |
| [C181](../connections/reviews/materials.json) | FL-130 → FL-187 | private | Latest recorded donation approval transaction time for an allocated, electrically verified item without salvaged parts. No recipient details, reservation or permission to release the item. Host activation and an authorised native action remain outstanding. |
| [C185](../connections/reviews/request.json) | FL-134 → FL-137 | private, handoff | A placement does not certify pickup time or transport authority. Use a scoped consignment with a pickup window. |
| [C188](../connections/reviews/request.json) | FL-137 → FL-131 | private | Manual review only. Destination revalidation and a supported domain action are still required for execution. |
| [C191](../connections/reviews/request.json) | FL-140 → FL-137 | private, handoff | A show entry is not a consignment. Require an authorised transport window and keep exhibitor identity local. |
| [C193](../connections/reviews/request.json) | FL-142 → FL-148 | private, handoff | Loan due date lacks an exact instant. Accessory counts cannot cross this handoff policy. Resolve items locally. |
| [C195](../connections/reviews/session.json) | FL-144 → FL-239 | private | A shift label cannot establish exact pickup times or accessible vehicle requirements. Ask for a coded request with a dated interval. |
| [C196](../connections/reviews/request.json) | FL-145 → FL-144 | private, handoff | Visit service information must stay private. Require a separate opaque trip, coded area and approved pickup window. |
| [C197](../connections/reviews/request.json) | FL-146 → FL-149 | private | Manual review only. Destination revalidation and a supported domain action are still required for execution. |
| [C199](../connections/reviews/request.json) | FL-148 → FL-142 | private | A signoff date does not establish a signed instant or a unique loan binding. Require an authorised dated receipt. |
| [C201](../connections/reviews/specialist.json) | FL-150 → FL-241 | private | Reviewed purpose and alias bindings required. No live clinical or document portal authorisation. |
| [C211](../connections/reviews/request.json) | FL-160 → FL-081 | private | A fitting cannot establish a garment-level alteration or deadline. Require an approved alteration line. |
| [C212](../connections/reviews/session.json) | FL-161 → FL-188 | private | Review only. Revalidate through the destination calendar or assignment authority. No reservation, access, staffing or vehicle grant. |
| [C213](../connections/reviews/session.json) | FL-162 → FL-239 | private | An existing training vehicle and its transmission do not establish a fleet class. Require a reviewed class crosswalk. |
| [C214](../connections/reviews/media.json) | FL-163 → FL-194 | private | No stage_ref. FL-163 stores venue text without a canonical stage. Later slots lack authoritative start clocks. No performers or cues. |
| [C215](../connections/reviews/roster.json) | FL-164 → FL-231 | private, workforce | Date-only validity cannot provide valid_until. Obtain an approved eligibility code and expiry from the competency owner. |
| [C216](../connections/reviews/session.json) | FL-165 → FL-239 | private | Review only. Revalidate through the destination calendar or assignment authority. No reservation, access, staffing or vehicle grant. |
| [C217](../connections/reviews/roster.json) | FL-166 → FL-231 | private, workforce | Restricted roster preview only. Never assign a worker, grant access, infer competence or create payroll entries. |
| [C218](../connections/reviews/request.json) | FL-167 → FL-164 | private, workforce | Decision references alone cannot satisfy workforce scope. Obtain explicitly published eligibility with a limited period. |
| [C220](../connections/reviews/request.json) | FL-169 → FL-164 | private, workforce | A certificate date lacks a precise issue instant. Require an explicit eligibility release. Never grant competence from a certificate alone. |
| [C233](../connections/reviews/request.json) | FL-182 → FL-190 | private | Manual review only. Destination revalidation and a supported domain action are still required for execution. |
| [C242](../connections/reviews/specialist.json) | FL-191 → FL-078 | private | The source has no final flag. Require a designated final snapshot. A changed count invalidates the old read. Persisting replacement cards needs a reviewed release service and named reviewers. |
| [C253](../connections/reviews/media.json) | FL-202 → FL-201 | private | FL-202 selections have no release_ref or print licence. Pixel dimensions cannot establish print_size. No authorized quantity or unit. |
| [C260](../connections/reviews/media.json) | FL-208 → FL-201 | private | FL-208 deliveries describe chapter files. There is no approved print edition, proof-run authorization, quantity or unit. |
| [C262](../connections/reviews/media.json) | FL-210 → FL-204 | private | No audio files, links, recipient or internal notes. Does not publish an episode. |
| [C267](../connections/reviews/custody.json) | FL-215 → FL-243 | private, ledger | Acknowledgement is the reviewed custody event. The asset must be unassigned, destination custodian active, with no intervening or reversed transfers. |
| [C274](../connections/reviews/specialist.json) | FL-222 → FL-241 | private | A destination-local client and explicit approval are required before any creation. Ethical walls require separate specialist review. |
| [C278](../connections/reviews/request.json) | FL-226 → FL-149 | private | Manual review only. Destination revalidation and a supported domain action are still required for execution. |
| [C279](../connections/reviews/specialist.json) | FL-227 → FL-241 | private | Only verified NDA and active decisions qualify. Waivers require separate review. Do not treat the decision as portal authority. |
| [C282](../connections/reviews/support.json) | FL-230 → FL-235 | private, workforce | A mentoring action is outside workforce scheduling scope. Keep induction tasks local pending separately reviewed permission. Paired denial only. |
| [C283](../connections/reviews/specialist.json) | FL-231 → FL-234 | private, workforce | No project key in shifts. Require the independent local job mapping. Only approved actual timesheets may contribute labour cost. |
| [C284](../connections/reviews/roster.json) | FL-232 → FL-231 | private, workforce | Restricted roster preview only. Never assign a worker, grant access, infer competence or create payroll entries. |
| [C285](../connections/reviews/custody.json) | FL-233 → FL-236 | private, workforce | A uniform loan is neither availability nor eligibility. Reconcile unreturned quantities in FL-233. Requires a separately reviewed custody permission and minimal contract before exchange. Paired denial only. |
| [C288](../connections/reviews/custody.json) | FL-236 → FL-243 | private, ledger | Requires current mapped holder. Same-day or later transfers require local reconciliation. No invented midnight, departure clearance or historical write. |
| [C289](../connections/reviews/request.json) | FL-237 → FL-059 | private | Manual review only. Destination revalidation and a supported domain action are still required for execution. |
| [C292](../connections/reviews/specialist.json) | FL-240 → FL-231 | private, workforce | The source stores dates, with no partial-day clock. Reject partial days and ambiguous local times. Anonymous worker aliases must be mapped by authorised administrators. |
| [C296](../connections/reviews/materials.json) | FL-244 → FL-247 | private | One recorded handover matching a collected bag and parent order. Exclude internal records, collector identity, verification details and collection credentials. No second release. Host activation and an authorised native action remain outstanding. |
| [C297](../connections/reviews/request.json) | FL-245 → FL-132 | private | Manual review only. Destination revalidation and a supported domain action are still required for execution. Revalidate the exact existing booking at the service calendar. No new reservation. |
| [C331](../connections/reviews/request.json) | FL-051 → FL-054 | private | Move-in date cannot authorise key collection or specify the deadline. Require an approved key issue request. |
| [C332](../connections/reviews/request.json) | FL-053 → FL-052 | private | An inspection date and tenant signoff cannot identify the defect or precise observation time. Require a common-property observation. |
| [C338](../connections/reviews/request.json) | FL-062 → FL-070 | private | Bed occupancy cannot determine bag count or pickup time. Require a separate storage request. |
| [C341](../connections/reviews/request.json) | FL-067 → FL-078 | private | Enrolments do not establish catering quantities. Require a released aggregate of confirmed meal selections with suppression. |
| [C387](../connections/reviews/roster.json) | FL-144 → FL-231 | private, workforce | Morning or afternoon labels have no precise bounds. Require explicit departure and return times. |
| [C388](../connections/reviews/session.json) | FL-145 → FL-234 | private, workforce | The workforce field list has no approved day or window. Require a dated time release and explicit job mapping. |
| [C389](../connections/reviews/session.json) | FL-146 → FL-234 | private, workforce | A workforce release needs an authorised day or window. Keep actual, billable and paid time separate. |
| [C400](../connections/reviews/request.json) | FL-163 → FL-010 | private | Programme order and duration lack an exact interval and equipment list. Require approved instrument demand by slot. |
| [C402](../connections/reviews/session.json) | FL-167 → FL-234 | private, workforce | The workforce contract omits the approved work date. Require the latest signed revision and a mapped job. |
| [C416](../connections/reviews/session.json) | FL-191 → FL-188 | private | An individual response cannot certify the final total. Require a released versioned event aggregate with small-group suppression. |
| [C419](../connections/reviews/media.json) | FL-195 → FL-194 | private | No speaker name, contact, access code, session title or changes to schedules or issued sheets. |
| [C429](../connections/reviews/media.json) | FL-208 → FL-223 | private | No manuscript, author, file or word count. The receiving app owns document creation and revision review. |
| [C434](../connections/reviews/custody.json) | FL-215 → FL-236 | private, workforce | Issued accessory history is outside schedule permissions. Resolve remaining quantities in FL-215. Requires a separately reviewed custody permission and minimal contract before exchange. Paired denial only. |
| [C438](../connections/reviews/roster.json) | FL-220 → FL-231 | private, workforce | An assignment timestamp is not a planned start or service duration. Require dated queue coverage. |
| [C441](../connections/reviews/roster.json) | FL-230 → FL-231 | private, workforce | Restricted roster preview only. Never assign a worker, grant access, infer competence or create payroll entries. |
| [C444](../connections/reviews/custody.json) | FL-235 → FL-236 | private, workforce | A desk or asset confirmation lacks an unambiguous physical obligation and row version. Keep manual reconciliation in FL-235. Requires a separately reviewed custody permission and minimal contract before exchange. Paired denial only. |
| [C445](../connections/reviews/request.json) | FL-238 → FL-185 | private | Manual review only. Destination revalidation and a supported domain action are still required for execution. |
