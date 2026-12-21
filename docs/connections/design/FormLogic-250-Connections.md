# FormLogic · 250 connected apps
## Codex implementation specification · 21 December 2026

Implement the connections programme in [f2i-com/formlogic.com](https://github.com/f2i-com/formlogic.com) and available authorised SoftN pack source checkouts. Start with the mining pilot, deliver working adapters, then proceed through every wave. This extends the earlier implementation brief's item 24. Keep unrelated marketplace changes separate. Treat this package as design input. Runtime features require implementation, validation and explicit activation.

### 1. Inventory and handoff

- Read this file and run `python validate.py` with Python 3.10+ in the extracted kit. Load `connections.json` as the normative list of 450 candidate workflows between 425 distinct pairs. There are 317 cross-industry routes. IDs are permanent. Do not renumber when deferring a recipe.
- The JSON apps map contains all 250 numbered app names, slugs, industry, candidate tables, original business regression rule and the reverse index. Use `App-directory.md` for per-app planning, `connections.csv` for review and the offline HTML explorer for walkthroughs. The explorer is a design catalogue only. It accesses no accounts.
- Source basis is the original FormLogic-250-Gemini-Batch-Kit, briefs/catalogue.json, cross-checked by numeric code against [the repository profiles](https://github.com/f2i-com/formlogic.com/blob/2788865859e00fa47a1209d89b79676bcd1b23f6/formlogic/ui/src/data/turnkeyReceptionists.json). The profile blob ID is in the JSON. The original app titles and profile slugs can differ. All 900 table hints have been checked against the briefs. Actual columns, endpoints, installed versions, roles and package semantics remain to be verified. A profile describes phone intake only.
- Keep the 29 bundled business apps and other unnumbered site additions out of scope unless separately mapped. Reconcile identifiers before connecting. Read docs/PACK_PROJECTS.md and docs/CONNECTED_APPS.md. Locate the source corresponding to each approved site pack, including staged copies of PUBLISHED_SOFTN_PACKS_DIR or LOCAL_SOFTN_PACKS_DIR where available. Preserve live operator directories. Do not infer a missing app from a missing Git folder.
- For every route, produce a ledger recording installed version, source revision, actual read operation and state predicate, field paths and transformations, destination operation, grant names, business tests, evidence and owner. Start every row at brief-only. Progress through schema-verified, fixture-tested, pack-tested and eligible. Block with a precise reason if either side is missing or the use case is unsupported. Store this separately from the supplied baseline. A successful fixture does not qualify a real pack.

### 2. Product decisions

Keep apps independently installable. A company can connect two instances without buying a suite. Only suggest recipes where both sides exist and support compatible contracts. Offer separate business groups to a user operating more than one business. Start with same-business, owner-approved links. Cross-industry is common, cross-company transfer is outside v1. A hire company operating its own delivery fleet can use the courier workflow. An unrelated carrier cannot browse its dispatches.

Three different features must remain distinct.

1. Same record in two FormLogic interfaces. Reuse existing shared form IDs and permissions.
2. Companion forms over a SoftN app's own managed SQLite database. Preserve bundle, softn_only and link_forms, target compatibility checks and the direct-primary limitation.
3. Independent apps sharing a specific business fact. Use a versioned operation and a narrow payload. Each owns its own database, migrations, approvals and ledger. Do not point unrelated installs at a common SQLite file, copy whole tables, or move automations implicitly.

Build shared code by capability such as vacancy, asset reference, review queue, dispatch, inventory, quote and cost. One adapter can implement several routes with independent grants. Avoid 450 custom controllers. Inspect the current equivalents of PackService, NativeAppService, SoftnPackCatalog, MarketplaceController, app roles, worker queue, existing action APIs and workspace bridge. Retain the bridge's current app boundary. Route through trusted host services, with feature detection for standalone use.

### 3. How to interpret a route

The arrow always follows the data. For Lookup the destination initiates a scoped request to the source. For all other modes an authorised user selects an eligible record or an explicit source transition creates a proposal. Destination hints describe the screen or domain context. Never write directly into a hinted table. Approval uses a supported destination action with fresh validation. If unavailable, show a read-only review card and mark the command incomplete.

| Mode | Count | Trigger and permitted effect |
|---|---:|---|
| Lookup | 52 | Authorised destination view requests a current reference. Show source, revision and as-of time. Never mutate business state. |
| Propose | 221 | Source owner submits a committed fact or approved request. Create at most one pending proposal. A permitted destination operator reviews and applies it. |
| Restricted | 109 | Deliberate release of a minimal alias or aggregate by a designated source role. Named destination reviewers only. No automatic historical transfer. |
| Finance | 68 | Approved amounts, quantities or cost evidence. A finance reviewer checks currency, period, version and possible duplication. Never post, pay or approve automatically. |

The policies array adds constraints. Apply their intersection, including to lookup and pilot routes. A wave number never relaxes a policy. Treat all unclassified sensitive data as private.

| Policy | Required guard |
|---|---|
| standard | Both owners authorise the recipe. Source operator may propose only within granted sites. Destination reviewer can reject with a reason. |
| read-only | No materialised business rows, mutation commands or write-through cache. Show unavailable on expired access. |
| private | Default off. Use pair-specific, purpose-bound references. Require reviewer access, business justification, expiry, field preview and a restricted audit trail. No free text, attachment, contact record or identity details. Recheck membership and purpose on every read. |
| finance | Finance scope in addition to app role. Exact numeric arithmetic, approved versions, locked-period checks and separate reviewer for monetary changes. No payment instructions, wages, account details or implicit tax calculation. |
| vacancy | Publish confirmed free capacity only. Never send the cancelling customer or their reason. Expire on rebooking. Source calendar owns the final atomic reservation. |
| handoff | Route, window and opaque consignment references only. Destination must resolve its own permitted contact or address. Never treat a reference as collection authority, door access or identity evidence. |
| ledger | Resolve item, site and unit first. Detect manual duplicates. Append a compensating entry for a posted correction. Preserve original quantities and approvals. |
| workforce | Schedule data cannot authorise employment, certify competence, approve attendance or change payroll. Share only needed availability or eligibility, without leave reasons or evidence. |

### 4. Field mapping and data authority

Each fields list is a maximum allowlist of proposed business keys. Start with none selected. Require users to choose the minimum set, while enforcing mandatory keys for the operation. Distinguish source values from destination-local mapping values. For example, pile_ref can be chosen locally from site and product. Do not assume a weighbridge has a pile column. A mapped destination value needs its own provenance and validation. Never fill a missing quantity, consent or decision with a default. Block until resolved.

Use the field_types dictionary. References are opaque scoped text, aliases are revocable purpose-specific tokens, serials and identifiers retain leading zeros, codes use declared vocabularies, integers are bounded and flags are true or false. Decimal values travel as exact strings with an explicit unit. Integer minor amounts require an ISO currency and declared scale. Dates are local calendar dates. Instants include an offset, persist in UTC and retain the origin's IANA zone for display. Enforce valid start/end order and handle midnight and daylight saving. Reject unknown fields, incompatible units and unapproved currency conversion. Mass and volume cannot be interchanged without a separately approved conversion.

Authority is per business and resource. Prefer FL-243 for a designated equipment register, FL-231 for published shifts, FL-234 for approved time, FL-242 for accepted quote versions, FL-250 for cost analysis, FL-112 for issued dockets, FL-115 for stock movements and FL-245 for offer expiry. The service calendar owns actual slot occupation. FL-241 controls its own document access. FL-181 indicates membership only. No single customer register is assumed. Maintain pair-scoped crosswalks instead of joining on names, email or phone. If FL-243 is absent, a company can select a local plant authority. Do not allow multiple active authorities for one field in the same scope.

### 5. Delivery, lifecycle and failure semantics

Use existing equivalents of these logical records. Add reversible migrations with tenant-scoped indexes and ID constraints.

- Connection includes business ID, exact source and target installation IDs, recipe, contract version, selected fields, site filter, approval digest, state, expiry, grant revision and approvers.
- Mapping includes connection, resource, immutable source key, destination key, source revision, unit transform, status and review timestamp. Require uniqueness on the source key in scope. Flag multiple candidates. Never silently merge.
- Envelope includes event ID, route, connection ID, contract revision, source record alias, record version, committed time, operation, correlation and causation IDs, payload and source provenance. Resolve authority from the authenticated host. Do not trust caller-supplied business IDs. Include only scoped metadata in logs.
- Outbox and inbox use a unique delivery key over connection, source operation, revision and intended effect. Also enforce domain uniqueness across reconnections and overlapping paths, for example issuer plus docket line plus posting type. Retries retain the original event ID. Persist receipt with the applied effect in one destination transaction. Use a transactional outbox at source or a durable reconciliation cursor where atomic emission is unavailable.
- States progress from pending to accepted, rejected, expired, superseded or blocked. Only an accepted proposal can apply. Commit applied status and receipt atomically. Prevent a second reviewer from applying the same proposal. Retain a rejection tombstone. Source changes before approval invalidate the preview. New versions do not silently overwrite accepted historical documents.
- Reject loops using causation history and one authoritative field owner. Inverse edges require separate grants. A replicated change cannot emit its own echo. Retry temporary faults with bounded exponential delay and jitter. Quarantine validation failures and out-of-order reversals for operator review. Require permission checks again on retry.
- Use an owner-visible kill switch and separate read, proposal and apply controls. On pause stop deliveries. On revoke invalidate tokens, pending access, live pointers, cache and queued operations immediately. Preserve legitimate historical records under destination policy. Archive and restore suspend links. Revalidate every grant after clone, ownership change, schema upgrade or restore. Backups must include mappings and receipts. Run rollback drills against seeded data.

### 6. Pilot and acceptance scenarios

**Wave 1 · 18 mining and supply links.** Start with C153–155 and C158 as permitted lookups. Then C156–157 and C159–160. Finish C161–164, C166, C168, C170–171, C371 and C375. Use three named test roles and two sites with a duplicated plant code.

- C156 transfers an unresolved action to a proposed component assessment. Match CAT-793F-04 by site and stable identity. Keep original shift and owner in FL-111. A second handover must carry the same action with no second rebuild request. C157 returns completion for review. It never clears a safety action or releases plant. C158 downtime overlaps must be unioned before reporting. A road inspection can inform a shift without declaring a road safe.
- C161 acts only on a final outbound docket line assigned to a mapped pile. Start with 100.000 t. A proposed 18.000 t dispatch leaves actual stock at 100.000 t. Acceptance makes it 82.000 t. Replay three times, still 82.000 t. C162 requires an authorised void and the original movement reference. Accept the compensating 18.000 t once. End at 100.000 t with both entries. A void before posting cancels the pending proposal. Quarantine a reversal arriving ahead of its original. Reject mismatched product, period or units. C163 is evidence for claims and can never cause another inventory deduction.

**Wave 2 · 32 common routes.** Verify shared adapter behaviour outside mining. Resolve high-risk policies before any write. Use test fixtures followed by isolated installed packs.

- C004 requests components for party hire. Two simultaneous requests for the last kit produce at most one reservation. A returned subset only releases those units. C005 dispatch receives no price history.
- C134 uses an approved bill revision. C133 carries accepted output only. C139 stages spare parts, and C140 suggests a purchase after outstanding supply is counted. C301 must not overwrite a historic costing snapshot. Block missing pack-size conversions.
- C242 sends meal totals by code from a final wedding response snapshot. Suppress small sensitive breakdowns. No guest list, seating notes, medical information or individual preferences. Changing one meal supersedes the prior summary.
- C292 conveys published unavailability only. A private leave reason must never appear. C291 proposes a service meter reading. In wave 4, C283 supplies scheduled times for a draft. Only C286 from the later finance wave can transfer approved labour as a cost. Never count both a shift and the resulting timesheet.

**Wave 3 · 188 further routes.** Batch by shared adapter, then industry. For each batch prioritise deployed industries with two compatible apps. Validate domain exceptions first. C117 requires an existing bakery standing order. C343 must retain batch lineage. C120 concerns physical cup stock only and never refunds deposits. C229 shows a fixture without changing standings. C300 creates a draft support ticket only for an IT-classified exception.

**Wave 4 · 212 remaining routes.** Require explicit specialist review. C201 is a coded administrative deadline only. No health record or release authority. C274 can propose an empty matter workspace only after conflict clearance. C279 records a decision reference and never grants file access. C192 may publish free capacity only, subject to clinic policy. Also recheck earlier routes during specialist review. C299 requires a completed warranty decision. C302 returns an approved aggregate benchmark with no customer, worker or job identity and cannot alter accepted quotes.

### 7. UI and release contract

Build an app Overview → Connections wizard and a business-wide connections list. Explain which data moves, who can read it, which actions require review and what happens on disconnect. Show only eligible peers, instance labels, sites and versions. Provide field previews, source versus local distinction, proposed mappings, conflict counts, scope warnings and a test action. Tie confirmation to an immutable preview digest. Provide an accessible queue for exceptions, retry, audit, export and revocation. Preserve independent operation during a host outage. No silent activation on installation.

Generate a contract test per route using original_rule from both endpoints. Test normal flow, missing mapping, duplicate input, stale revision, revoked grant, incompatible versions, disabled deployment, cross-business and cross-site denial, replay after crash, export redaction and safe disconnect. For read-only routes assert zero writes. For restricted routes assert unknown fields cannot leave the source. Exercise mixed policy combinations, old pack versions and migrations. Run real browser flows at narrow and desktop widths. Separate design validation from real-pack evidence.

Use the project's current composer test, composer analyse, npm test, npm run typecheck:test, npm run lint, npm run build and configured Playwright checks. Respect repository prerequisites. Never run migrations against live databases or contact real people. Record baseline failures. Report coverage by app, route, version and policy with passed, failed, blocked and unavailable counts. Include a fixture generator, migration and rollback runbook, adapter author guide and a five-minute pilot demo. Do not equate eligible with enabled.

Work autonomously through the waves. Commit or checkpoint per repository convention, retain progress in a machine-readable ledger and resume at the next unblocked route. Do not stop after scaffolding. If a route is a poor fit for actual package behaviour, document the reason and a safer replacement for review. Never force an integration to meet a number.
