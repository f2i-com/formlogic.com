# Finance evidence and owner instructions

These optional connections record a decision in the receiving FormLogic workspace. Each request names one installed source, one destination, a business, a site, the approved fields and an expiry. The tests use disposable installations of the SoftN packages. Neither family updates a guest database. Acknowledging a request leaves all bookings, releases, movement journals, claims, quotes and payments under the receiving app's normal controls.

## Reviewing financial evidence

[FinanceInbox](../../formlogic/backend/src/Services/Workspace/FinanceInbox.php) registers 64 designs. Local testing needs workspace read, write and event access, suite delivery, the review inbox and `SUITES_FINANCE_REVIEW=1`. Restricted cases also require private lookups. The switches default to off. Each installation still needs explicit approval and activation.

1. As owner, finish setup in both apps for the same business and site. Select a valid source, a specific destination record or review desk, a time zone and an expiry. Record the finance period and a short reference to the supporting evidence. Confirm that the period is open and the item is approved and has been checked for duplicates. These are owner attestations where no external register is connected.
2. Select a different active member with access to both apps. Confirm the preview, enable the link, then submit the proposal. Proposals include a digest. The owner cannot acknowledge their own submission.
3. As the assigned reviewer, compare the reference and period with the original records in the two apps. Use the current decision token to decline or explicitly approve the financial evidence. Only the reviewer receives the approved projection. A decline leaves the facts undisclosed.
4. A changed source or destination, expired mapping, revoked grant or changed membership may require a fresh approval. Repeating the same decision is safe. An approved review is never authority to make an accounting entry.

### What the checks cover

The installed tests cover 34 quote and cost cases, 11 settlement cases, eight agreement and renewal cases, and eleven specialist cases. [FinanceChoices](../../formlogic/backend/src/Services/Workspace/FinanceChoices.php) defines eligible records. [FinanceSupplement](../../formlogic/backend/src/Services/Workspace/FinanceSupplement.php) supplies the specialist readers with the approved matches and validates the additional quote snapshots.

| Design | Evidence required |
|---|---|
| C003 | A paid hire charge on a returned booking, an active job and the exact separately approved internal cost in AUD cents. A customer bill alone is insufficient. |
| C034 | Approved selection and room finish matching the approved version and line price. Only positive square metre values exactly representable in quarters qualify. |
| C038 | Accepted fence estimate with matching saved run lengths, total millimetres and price. Edits to today's runs cannot recreate a missing approved snapshot. |
| C132 | Paid, unreleased plan with a single reserved item and an eligible collection slot. The collector is verified locally. |
| C163, C166 | Issued quarry docket or current stockpile survey matched to an active contract, tonne rate and open period. The measurement must fit integer tenths of a tonne exactly. The stock public sources are FL-112 and FL-115 version 1.0.0. Separate candidate mining versions retain their own gates. |
| C170 | Reviewed and approved claim whose subtotal matches the approved lines, AUD currency confirmed at approval, and an eligible open job. |
| C286 | An approved, unpaid entry on an approved or partially approved timesheet. Hours must convert exactly to minutes and the cost must match the approved rate. |
| C301 | Active supplier offer valid for the selected date, same unit and currency on the receiving component. The pack count and full price remain together. |
| C302 | Closed calendar month with at least two distinct completed jobs and finalised costs for one confirmed service code. The average must be exact in cents. Only a draft quote option priced per job qualifies. |
| C380 | Customer acceptance tied to the same solar proposal and current option revision. The reader recomputes the guest specification hash and reconciles the net payable with gross, rebate and GST. The owner confirms that AUD applied when approved. |

### Dependencies still outstanding

| Design | Missing authority |
|---|---|
| C036 | An approved work duration from the timesheet authority linked to the cleaning visit. Access delay cannot establish labour time. |
| C127 | An immutable approval covering the exact build options and their revisions. A build total cannot establish a line approval. |
| C168 | A versioned event-level standby decision, contract allocation rule for eligible non-overlapping minutes and decision timestamp. The guest approves a shift snapshot. |
| C440 | A reconciled supplier invoice with the approved expense allocated to this receipt. Delivery quantities alone cannot establish the cost. |

## Reviewing new operating instructions

[SupplementalInbox](../../formlogic/backend/src/Services/Workspace/SupplementalInbox.php) registers 25 owner-only designs. Local tests require suite delivery, the review inbox, private lookups, workspace read, write and event access, and `SUITES_SUPPLEMENTAL_REVIEW=1`. Select the exact pair using [SupplementalChoices](../../formlogic/backend/src/Services/Workspace/SupplementalChoices.php), supply the approved instruction reference, complete each required control and review the projected fields before enabling. Private routes require separate consent. The owner is responsible for checking local service instructions and authorisations. FormLogic checks the supplied instruction against the current eligible records. It cannot independently verify a reference stored outside those apps.

| Designs | Scope and limits |
|---|---|
| C008, C019, C211, C397 | Cleaning, repair and alteration instructions. Confirm the selected item and exact deadline. C019 requires an approved fault category and open period. C397 binds an individual returned piece to its return. |
| C027, C051, C087, C332 | Common property escalation and inspection observations. Safety-critical defects require urgent priority. The finalised observation routes require a locked item with a precise recorded time and controlled condition. |
| C093, C096, C097 | Checkout and linen quantities, a visitor activity request, or a measured linen collection. The requested collection must fit the outstanding delivered SKU and pickup date. |
| C095, C118, C320 | One reserved piece with matching delivery date, time window and SKU, one powered pitch, or one structured damage exception on a signed handover. C118 checks explicitly approved amps against a matched requirement, applicant, allocation and pitch. The selected arrival must fall within the allocated setup window before trading. |
| C106, C338 | An issued unclaimed declaration after an elapsed pickup window or an authorised future baggage request within the selected position's free capacity. |
| C143, C351 | Planting quantity matched by botanical name and available batch, or an explicit variety, stem count and deadline. Arrangement descriptions are never parsed as quantities. |
| C182, C207, C222, C400 | Grooming during a stay, an available styling sample, one available kit item for a matching team, or one available instrument for a sufficient interval on the recital date. |
| C103 | The owner confirms the mapping from shared bunks to a mixed dorm, exact count, dates and minimum group of at least five. Compare the complete eligible retreat against a single active group block with adequate ready beds. Conflicting bookings or mismatched rooms prevent release. No names, room keys or bed assignments transfer. |
| C341, C416 | Owner-released totals only, with a minimum group of at least five. C341 requires the stated portion total to match distinct guests enrolled in that specific meal session and fit the matched dining sitting. C416 checks a current issued venue snapshot against active confirmed guests and hall capacity. Names and dietary details stay local. |

## Reproducing the installed tests

Use the disposable workspace runner from the repository root. Prepare the locally reviewed package trees before running. The staged tree supplies the original FL-052 archive for the fixture check. The catalogue supplies its reviewed 1.0.1 presentation update.

```powershell
$env:FORMLOGIC_TEST_INBOX = '1'
$env:FORMLOGIC_SPECIALIST_PROJECTS = '1'
$env:FORMLOGIC_TEST_CATALOGUE = (Resolve-Path .git/workspace/live7/catalogue).Path
python -B scripts/test-workspace.py --projects .git/workspace/live7/catalogue tests/Integration/SuiteFinanceReviewTest.php -- --fail-on-warning --fail-on-skipped
python -B scripts/test-workspace.py --projects .git/workspace/staged tests/Integration/SuiteSupplementalReviewTest.php -- --fail-on-warning --fail-on-skipped
```

Expect 128 finance cases across approval and decline, and 25 owner instruction cases. Inspect the complete process exit status as well as the per-route markers. The tests exercise real installed app schemas and the FormLogic services with synthetic guest records. Browser coverage is described separately in [reviewer-browser.md](reviewer-browser.md). No live accounts, calls, payment providers or production deployments are part of these checks.
