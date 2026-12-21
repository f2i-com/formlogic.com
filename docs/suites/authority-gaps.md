# Why 20 connections need paired app upgrades

These designs need a different permission, an approved source record, or both. The [local paired handoffs](paired-handoffs.md) exercise these changes with synthetic evidence. The released versions still refuse them. [The installed refusal tests](../../formlogic/backend/tests/Integration/SuiteUnavailableTest.php) check the current source and receiver tables, including relevant absent fields, with all review gates set. A missing field cannot be filled by copying an unrelated date, total or identity.

## Time, custody and staff scope

The existing [workforce policy](../../formlogic/backend/src/Services/Workspace/RoutePolicy.php) is limited to schedules, availability and eligibility. A duration requires an approved date or instant. Giving a user a broader role leaves those limits in place.

| Designs | Verified gap | Proposed boundary and test |
|---|---|---|
| C026, C356 | An electrical visit locks a board snapshot. Factory logs record production effort. Neither signs off a person's work against the receiving job. | Source approved work from the time authority. Bind the exact employee, job, date and approved minutes. Refuse an elapsed-time estimate, a schedule or an unsigned entry. |
| C388, C389, C402 | Care visits have recorded time. Interpreter bookings have distinct actual and billable minutes. Apprentice entries can have signed decisions. All three designs omit the required work date. | Review a separate dated time-entry permission. Require an unvoided approved revision, the actual work date and explicit local worker and job mapping. Reject a superseded decision or substitution of billable minutes for actual time. |
| C088, C285, C434, C444 | Key returns, uniform loans, accessory handovers and new starter confirmations concern custody. The current grants allow schedules. A desk confirmation alone cannot identify an outstanding item. | Define a separate custody reconciliation scope. Require a versioned item, obligation and staff mapping. Account for prior partial returns. Reject duplicate receipts, unrelated workers and over-returns. Keep security and access details local. |
| C218, C220 | An apprentice decision or a course certificate can support review. Neither releases current role eligibility. The course certificate date also lacks an issue instant. | Have the competency authority publish a scoped result and validity window. Require exact skill mapping and reject expired, superseded or revoked evidence. |
| C282 | A mentoring follow-up is an induction task outside the schedule permission. | Review a dedicated task handoff with a mapped starter, deadline and named recipient. Reject a closed action or an unrelated induction. |
| C442 | The staffing request has optional free-text role information. The lookup design contains only role and skill references. | Publish a reviewed role-to-skill catalogue and a distinct read permission. Reject free-text matches and outdated skill revisions. |
| C447 | A team minimum cannot identify uncovered capacity by role, site and interval. | Source a published shortage from the roster authority after committed placements and absences are reconciled. Reject a filled gap or overlapping request. |

## Financial evidence

| Design | Verified gap | Proposed boundary and test |
|---|---|---|
| C036 | The cleaning visit records access delay. A delay is insufficient evidence of approved labour. | Require approved minutes from a timesheet explicitly linked to that visit and job. Reject waiting-time substitution. |
| C127 | An approved build total does not bind the identity, version, quantity and price of every component option. | Store an immutable list at approval and require the receiving quote to match its version and currency. Reject edited options even when the total stays the same. |
| C168 | Standby approval covers an asset and shift. It lacks a versioned event and contract allocation. | Define how to split payable minutes across non-overlapping events, store the decision and timestamp, and reject ambiguous or overlapping claims. |
| C440 | Furniture receipt quantities and customer invoices cannot establish an approved supplier expense. | Require a reconciled supplier invoice line with a job allocation, currency and approved amount. Reject partial deliveries charged twice. |

## Identity and chain of custody

- **C145** needs an individual horse's verified movement with origin and destination. A one-head change in herd numbers cannot identify the animal. Require an individual transfer record and reject ambiguous identities or a move from a different location.
- **C165** needs an original container-level sealing event and a verified dispatch manifest. A dispatch date and a later intact-seal check cannot establish the sealing instant. Confirm that the receiving sample type is compatible, reject broken or resealed containers and keep lab results private.

The remaining designs retain the original [field and app inventory](../connections/ledger.json). See [the generated queue](remaining.md) for exact IDs and [the five source-only trials](authority-trials.md) for earlier private evidence.
