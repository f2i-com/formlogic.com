# Independent review in an installed suite

FormLogic can ask another person to verify a proposed handoff. The owner selects a specific source record, local destination, site, expiry and evidence reference. The receiving reviewer can accept the proposal for follow-up or decline it. A decision changes the FormLogic review receipt. No review creates a guest transaction.

## Set up a review

1. Install both apps through the same suite and finish their setup for the same business and site. Use the server workspace. The public demo and standalone setup wizard cannot create these links.
2. In each app, open **Roles** as its owner. Use a dedicated role. Expand **App-wide response access** and read the scope before enabling view and edit access. **These permissions cover all responses in the app, including future forms.** Use them only for someone trusted with that access. A per-form permission does not qualify. Have the same person join both apps and accept both invitations. The suite never creates the role or grants access.
3. Open **Review connections** for the installed suite. Match the two records and check the fields. Add a short reference that the reviewer can use to find the original evidence. Keep personal information out of this reference. Choose the reviewer, set a short expiry, check the preview and confirm the individual link. The reviewer picker offers only active members of both apps with the required permissions. Refresh the list after a role change.
4. Enable requests in the source app and send the proposal. Copy the review link to the designated reviewer using an approved channel. Copying sends no notification. The link identifies the receiving app and request. It carries no permission or sign-in token.
5. The reviewer opens that address using their own account, compares the evidence with the original records and either attests and accepts or selects a reason to decline. The owner can check the result in the source app. Use the destination app's normal workflow for any later operation.

Before submission, the receiving reviewer sees a waiting state. The host withholds the evidence reference, finance period, fields and decision token. A pending financial review shows a digest. Only an independent, explicit approval can disclose the reviewed financial values through this connection. Declining does not release them. Ordinary access to either app remains governed by the app's role permissions.

[The host](../../formlogic/backend/src/Services/Workspace/IndependentReview.php) binds the reviewer to both membership IDs and roles. Decisions check live permissions, link revision, the selected records and their versions, review gates and expiry. A stale token or a different identity cannot decide. If access has changed, refresh the mapping and obtain new approval. A role change can interrupt pending requests. The owner can remove existing app-wide grants even if new review setup is disabled.

## What each family permits

These 112 connections require a separate reviewer. Each group has a separate switch, off by default. They need suite delivery, the review inbox, workspace read, write and event access. All except non-private finance cases also need extra and private lookups. The selectors ship no default reviewer.

| Switch | Designs | Review boundary |
|---|---:|---|
| `SUITES_FINANCE_REVIEW` | 64 | [Quote, settlement, cost, renewal and specialist evidence](finance-and-instructions.md). No payment, tax, renewal or posting. |
| `SUITES_ROSTER_REVIEW` | 20 | Published time and eligibility or an exact appointment against a published shift. No shift creation or time entry. |
| `SUITES_MEDIA_REVIEW` | 8 | C214, C241, C252, C255, C262, C419, C424 and C429. Compare a specific production, approved version, session or delivery. No media files or publishing authority transfer. |
| `SUITES_SOURCING_REVIEW` | 6 | C015, C221, C226, C390, C403 and C443. Review missing quantities or an existing shortage against a purchasing desk. No purchase order or stock write. |
| `SUITES_RELEASE_REVIEW` | 14 | Verify current evidence against a local record. See the table below. |

The roster cases C024, C204, C217, C245, C283, C284, C292, C420, C423 and C441 use the selected schedule or decision. C030, C318, C325, C329, C366, C374, C379, C382, C387 and C438 require specific timing and local shift coverage. A due date alone cannot assign a person. C283 conveys a published schedule for review. Payroll needs separate approved time.

### Release checks

| IDs | Boundary |
|---|---|
| C025, C043, C052 | Verify a finalised board visit, an invited scope and matching local tender, or a sealed deliverable. The receiving tender's closing time stays local. |
| C072, C086 | Match the VIN and year or require an approved common-property motion tied to the tender item. Only a vehicle alias leaves the vehicle comparison. |
| C146 | Compare a completed work docket with a matching machine, latest normal hour reading and a maintenance plan already due. Only the machine reference crosses. The target retains the absolute reading and service decision. |
| C164 | Match an open rebuild to an existing work order and mandatory part requirement. The rebuild reference cannot authorise movement or determine the quantity. |
| C178, C179 | Verify a current accepted solar revision or a water reading in kL against the matching meter. |
| C199, C215 | Check an existing completed handover against an active loan or a current verified competency against a role requiring certification. No transfer of custody or new permission. |
| C327 | Match an approved aftermarket repair part with a planned internal manufacturing order by repair job, exact SKU, integer pieces, specification and active routing. A purchase or fabrication decision still belongs to its original app. |
| C368 | Confirm an irrigation interval against its recorded duration and the scheduled field dates. |
| C418 | Match a confirmed show to an existing approved poster proof. Check the signed revision, dimensions, quantity and delivery date. The reviewer verifies usage rights separately. Only the show reference crosses. |

## Verification and recovery

See [the installed checks](inbox.md) and [the two-account browser run](reviewer-browser.md). To test one family, use the documented isolated runner with `--group finance`, `roster`, `media`, `sourcing` or `release`. Omit `--record` on targeted runs. Both acceptance and decline have independent installations. Inspect [the ledger](progress.json) for the exact trial fields, fields excluded, versions, required gates and decision type. All 25 [unavailable designs](remaining.md) remain denied with every switch on.
