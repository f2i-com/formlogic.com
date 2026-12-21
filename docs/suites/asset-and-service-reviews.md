# Asset and service reviews

These routes put a single, signed proposal in the receiving workspace. Acknowledgement records a review decision in FormLogic. The receiving app remains responsible for registration, stock movement, bookings, custody, dispatch, contact and any other operational action. A matching row is evidence at the time of review. No time, equipment, room, vehicle or seat is reserved.

## Scope

A local test needs the suite installer, the workspace read, write and event controls, and `SUITES_DELIVERY`, `SUITES_REVIEW_INBOX`, `SUITES_EXTRA_LOOKUPS` and `SUITES_PRIVATE_LOOKUPS`. Use `SUITES_ASSET_REVIEW` for assets or `SUITES_SERVICE_REVIEW` for services and transport. All of these controls require explicit activation. Nothing here enables an existing customer's connections.

Both apps must belong to the same authorised business and site. A common owner must have active runtime access to both, confirm the site, choose an exact record and destination, specify the time zone and expiry, identify the supporting local decision, and approve a review-only release. The reference to that decision is part of the signed policy and stays out of the receiver payload. The owner is responsible for verifying that external record. They review an exact field preview, activate that version and separately enable it. Delegation and ad hoc links outside the suite are denied.

Enabling a link does not send anything. The proposer explicitly submits the approved record. The receiver inspects the same projection before acknowledging it. Each request checks current permissions, installation identities, pack hashes, the selected mapping and its versions. A changed selection needs a fresh review. Repeating an action on the same record must not create a second business action.

## Assets and materials

| Routes | Evidence and limit |
|---|---|
| C006 | Require the latest item-level issue event, its checkout, the issued gear and kit member, and an active production. Match the single asset by tag and serial, check later transfer history and select an active receiving custodian. The owner supplies an authorised return time on the recorded kit end date. |
| C231, C267, C288, C070 | Match a team return to an open stocktake, a deployment or return to the local custodian, or the latest stored tyre movement to an existing asset and rack. A receipt without a precise return instant omits that time. |
| C306, C311, C336, C372, C437, C031 | Confirm the receiving location, available capacity, proposed asset code, and absence of duplicate codes, QR identifiers and applicable serials. C031 verifies the approved model. C306 has no authoritative model code and C311 does not release a serial. |
| C109, C113, C116, C122, C123, C353 | Match an eligible collection record to an open slot or a shelf with capacity. Respect pickup dates, expiry or holds where present. No inferred cake box count or produce quantity. |
| C130, C373, C381, C404 | Compare cut work in millimetres, a scheduled shutdown job or a documented repair issue with a receiving work order or machine. |
| C152, C181, C234, C296 | Require local handling confirmation for dispatched wool. Keep weights and bale quantities local. Verify donation partners, an open unfilled pantry request with matching unit, quantity and need date, or a completed collection with matching order. |

Ledger scopes require the owner to confirm the period and reconciliation. Collection and freight scopes require separate confirmation of the handoff. None of these reviews posts a ledger entry.

## Services

| Routes | Evidence and limit |
|---|---|
| C065, C082, C169, C188 | Match a scheduled move, open ride wave, published assignment or acknowledged pet journey to a local vehicle, dated event, clean room or species-compatible enclosure. Capacity is the configured limit. |
| C197, C278, C233, C289, C297 | Check practice room conflicts, a radio slot within the confirmed shift, an unassigned visitor bay, or a confirmed opening and accepted offer against an active station. No identity or contact data is needed by the receiver. |
| C212, C216, C131 | Check rehearsal space closures and overlaps, a locked trip and vehicle seat capacity, or a bridal fitting and its exact deadline. |
| C445, C290 | Only a result with at least ten observations for the approved measure goes to committee review. Checklist review requires an adopted trial, an effective, published and locked checklist, and no duplicate run. |
| C066, C172, C360 | Match an unresolved miss or stop exception to an unassigned local thread. No deadline is inferred for C172. A completed pick needs explicit readiness confirmation and a booked or assigned consignment. No parcel count is inferred. |
| C201, C274, C279 | Check an actionable deadline, a cleared matter without an ethical wall, or a verified, approved release. Handoff contains scoped aliases and dates or instants. Documents, file access, contacts and identities stay local. |
| C242 | The owner designates the latest issued snapshot as final. Reconcile live RSVPs first. Release only the approved main meal code and total meeting the selected threshold of at least five. Suppress individual dietary choices. |

## Transport

| Routes | Evidence and limit |
|---|---|
| C013, C017 | Match a posted dispatch or confirmed relocation to a consignment ready on the same date and an active route. Reconcile the dispatch to unreversed component movements. The owner verifies the manifest or both local endpoints. Keep component quantities and location labels local. |
| C056, C322 | Check the dated bin pickup or access-confirmed delivery against a scheduled collection or confirmed bay booking. For C056 the owner supplies the authorised local time. For C322 the owner approves the precise bay window. A window label alone cannot supply an instant. |
| C185, C191 | Require an approved placement or cleared poultry entry, verified transport authority and a matching scheduled journey leg. C191 is limited to a poultry entry explicitly matched to a bird record arriving before judging. |
| C193 | Only an active home-delivery loan and an approved local installation within its dates qualify. The owner supplies the authorised due time. The device and accessory list stay local. |
| C195, C213 | Match a planned accessible van trip or scheduled dual-control lesson to a reserved vehicle on the same date. Check registration, seats or transmission and the approved window. The receiving vehicle class stays local. The owner verifies the required equipment. |
| C068, C330 | Check an exact VIN and a booked package completing before delivery or auction. VIN and registration matching use keyed fingerprints. No customer details or pricing are sent. |

## Scheduling and issue records

| Routes | Evidence and limit |
|---|---|
| C007, C009 | Verify a prepared kit with available gear on the shoot date or a single ordered costume with a reserved garment of exactly the approved size. The owner supplies the authorised shoot times or return time. Kit composition and performer identity stay local. |
| C012, C033 | Match the scheduled service visit to an active local stop on the same day and verify the owner-approved container code. Key releases must be signed, collected and restricted to one key. The local cabinet must have one matching key. |
| C046, C060 | Verify the scheduled pour slot or dispatched manifest against a planned departure or confirmed dock window. The owner approves the specific load and arrival. Carrier, truck and pallet counts stay local. |
| C083 | A published duty with an active role must cover the planned checkpoint time. The authorised interval comes from the duty. |
| C196 | A separate trip request must have a pickup window ending before the authorised arrival deadline. Only an opaque reference and that instant can be released. |
| C331 | Require an occupied unit, its current agreement and an outstanding key loan issued on the same local date as move-in. The due instant comes from the loan. |

## Verification

Use a disposable database and the reviewed local catalogue. From the repository root in PowerShell run

```powershell
$env:FORMLOGIC_SPECIALIST_PROJECTS='1'
python -B scripts/test-workspace.py --projects .git/workspace/live7/catalogue tests/Integration/SuiteAssetReviewTest.php tests/Integration/SuiteServiceReviewTest.php tests/Integration/SuiteTransportReviewTest.php tests/Integration/SuiteScheduleReviewTest.php -- --fail-on-skipped --fail-on-warning
```

The integration tests install the selected apps through the suite planner, job and worker. They seed synthetic records in the installed guest schemas, run the host review and delivery operations, exercise negative decisions and compare all guest table contents before and after. The generated [inbox evidence](inbox.json) tracks recorded proof separately. Synthetic fixture coverage does not establish external authority, real-world availability, operational completion or production approval.
