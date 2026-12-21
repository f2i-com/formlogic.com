# Events, media and publishing reviews

The connection wizard supports 12 standard requests. A single owner of both installations can record a follow-up decision in FormLogic. This decision has no effect on licences, reservations, stock, printing or production in the SoftN apps. Neither guest receives a write. The owner must select the two records, confirm the site, set an expiry and time zone, preview the fields and explicitly enable the connection and its review events.

| Route | Eligible source and receiving choice | Review limit |
| --- | --- | --- |
| C243 | Approved stallholder with one compliant powered pitch and an active power service | Pitch, exhibitor and start time only. The service stays local. |
| C244 | Confirmed performance in an active venue and a draft production covering that date | Doors must precede the set time. |
| C247 | Confirmed party with one eligible reserved prop allocation and an active kit with the same code | Setup and pack-down are included. No availability promise. |
| C248 | One unpacked item at a confirmed or ready booth event and an active asset matching SKU and unit | Event and equipment references with a verified bump-in and pack-down window. |
| C254 | Sound task matched to one open, external audio marker and a recorded or approved line with no active pickup | The due date needs an approved clock time. |
| C256 | Approved digital deliverable and a site collecting content with the same due date | A time is required. The content stays in its source. |
| C257 | Active client's design brief and active video project | The due date must fall within the project. |
| C258 | Available consigned work on active exhibition placement and an active frame profile | Positive width and height in the recorded millimetres. |
| C261 | Submitted advert with confirmed order matching the slot and a draft print job matching the dimensions | An approved deadline is required. No proof is made. |
| C344 | Currently approved cake design revision and a draft print job | Only design and revision references. No quantity or unit is supplied. |
| C421 | Approved current booth proof with a matching layout and draft print job | Only layout and revision references. No quantity or unit is supplied. |
| C428 | Open pickup for the current script line revision and an active recording room | The due date needs a time. Duration is unavailable. |

C254, C256, C261 and C428 display the recorded date in the source picker. The owner must approve a time on that same date. Missing times, mismatched dates and ambiguous or nonexistent local times are refused. A deadline can be historical because the workflow only records a review.

`MediaPicker` uses the same eligibility queries as `MediaReader`. It offers local record codes, excludes ambiguous matches and checks the exact records again in query-only transactions. The signed mapping includes a keyed digest of the reviewed evidence. The host rejects changed records, roles, grants, scope or expired decisions. Only the approved source fields enter the review. References are opaque and scoped to the connection. Receiver-side service codes, record IDs and profile choices remain local.

The separate `MediaReader::read` path still requires a distinct release actor and reviewer and checks the preview digest. Private and ledger routes stay outside this wizard. [Per-route evidence](media.json) covers these additional paired checks. C214 lacks an authoritative stage and C424 lacks a due instant. C253, C260 and C418 remain blocked because their sources do not establish a print licence, edition authority or artwork release.

## Isolated verification

```powershell
$env:FORMLOGIC_SPECIALIST_PROJECTS='1'
python scripts/test-workspace.py --projects .git/workspace/staged tests/Integration/MediaRoutesTest.php
```

The test installs both real packs in temporary guest stores, applies their migrations and triggers and seeds synthetic rows. It compares guest tables around the separate preview and review, changes the source and verifies rejection. For each registered standard request it also calls the installed workspace service for both apps, including choices, preview, activation, event permissions, review, replay and pause. These checks use synthetic local owners and never contact a public controller.
