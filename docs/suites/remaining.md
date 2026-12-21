# Suite connections unavailable on the released packages

The released packages cannot perform these workflows. Earlier guest or policy tests may cover only part of a route. Each row links to the recorded evidence and describes the outstanding requirement. All of these pairs also passed [installed refusal checks](unavailable.json) with every review family on. A successful recheck alone does not authorise activation. See [the proposed scope changes](authority-gaps.md).

Run `python -B scripts/suites/progress.py --check --resume C442` with any ID below for its app versions, fields and test references. Use `python -B scripts/connections/recheck.py ID` to list the existing installed tests. Re-run them in isolated databases using [the verification instructions](route-verification.md).

## Private guest builds only

These additional pairs passed both decisions in an isolated CLI host with a versioned SoftN migration. They still fail closed in the stock catalogue. [Build and test instructions](authority-trials.md).

| ID | Candidate → stock app | Missing from the released build |
|---|---|---|
| C075 | FL-045 → FL-098 | Neither the source reservation nor the warehouse order records a route. Van identity and service zone cannot establish route_ref. Require an approved route source and pane unit before any proposal. |
| C176 | FL-125 → FL-129 | Receipt code lists and dates cannot prove a plot-level receipt instant. Require a scoped sample receipt without lab results. |
| C253 | FL-202 → FL-201 | FL-202 selections have no release_ref or print licence. Pixel dimensions cannot establish print_size. No authorized quantity or unit. |
| C260 | FL-208 → FL-201 | FL-208 deliveries describe chapter files. There is no approved print edition, proof-run authorization, quantity or unit. |
| C281 | FL-229 → FL-224 | A submission is not an award. Require verified award evidence and a contractual delivery date. Paired denial only. |

## No installed workflow in any tested build

## Finance (4)

| ID | Source → destination | Required controls | Evidence or dependency |
|---|---|---|---|
| [C036](../connections/reviews/finance.json) | FL-019 → FL-250 | finance | Access delay is not working time. Require an approved duration from the timesheet authority. |
| [C127](../connections/reviews/finance.json) | FL-085 → FL-242 | finance | Build approval does not attest one option version. Require an immutable approved option list. |
| [C168](../connections/reviews/specialist.json) | FL-117 → FL-119 | finance, ledger | Requires a versioned event-level finance decision, contract and rule to allocate payable non-overlapping minutes, plus decision timestamp. Paired-pack denial only. |
| [C440](../connections/reviews/finance.json) | FL-228 → FL-250 | finance | Physical receipt lacks an approved line expense. Require a reconciled supplier invoice. |

## Lookup (1)

| ID | Source → destination | Required controls | Evidence or dependency |
|---|---|---|---|
| [C442](../connections/reviews/lookups.json) | FL-232 → FL-164 | private, workforce, read-only | FL-232 requests.role_title is optional free text. Neither a canonical skill nor a published role-to-skill relationship is available. C442 contains only role_ref and skill_ref, which cannot satisfy workforce scheduling restrictions. Requires a verified published source and an approved change to the design or policy. |

## Propose (3)

| ID | Source → destination | Required controls | Evidence or dependency |
|---|---|---|---|
| [C026](../connections/reviews/session.json) | FL-013 → FL-234 | private, workforce | A locked board snapshot supplies neither approved minutes nor an approved job. Require signed work time. |
| [C356](../connections/reviews/factory.json) | FL-091 → FL-234 | private, workforce | Use a separately approved published schedule from C283 and ask an authorised person to enter actual time. Only C286 may convey approved labour cost. |
| [C447](../connections/reviews/request.json) | FL-240 → FL-232 | private, workforce | Team minimums cannot prove role, site or uncovered count. Require a published gap after reconciling roster capacity. |

## Restricted (12)

| ID | Source → destination | Required controls | Evidence or dependency |
|---|---|---|---|
| [C088](../connections/reviews/custody.json) | FL-054 → FL-236 | private, workforce | Key return time is not a schedule window. Reconcile receipts locally, retaining security details in FL-054. Requires a separately reviewed custody permission and minimal contract before exchange. Paired denial only. |
| [C145](../connections/reviews/request.json) | FL-103 → FL-136 | private | Grazing herd movement is aggregated. Require an individual horse transfer and verified origin and destination. |
| [C165](../connections/reviews/request.json) | FL-114 → FL-125 | private | A dispatch date cannot prove an individual sample seal. Require container-level seal event and sample manifest. |
| [C218](../connections/reviews/request.json) | FL-167 → FL-164 | private, workforce | Decision references alone cannot satisfy workforce scope. Obtain explicitly published eligibility with a limited period. |
| [C220](../connections/reviews/request.json) | FL-169 → FL-164 | private, workforce | A certificate date lacks a precise issue instant. Require an explicit eligibility release. Never grant competence from a certificate alone. |
| [C282](../connections/reviews/support.json) | FL-230 → FL-235 | private, workforce | A mentoring action is outside workforce scheduling scope. Keep induction tasks local pending separately reviewed permission. Paired denial only. |
| [C285](../connections/reviews/custody.json) | FL-233 → FL-236 | private, workforce | A uniform loan is neither availability nor eligibility. Reconcile unreturned quantities in FL-233. Requires a separately reviewed custody permission and minimal contract before exchange. Paired denial only. |
| [C388](../connections/reviews/session.json) | FL-145 → FL-234 | private, workforce | The workforce field list has no approved day or window. Require a dated time release and explicit job mapping. |
| [C389](../connections/reviews/session.json) | FL-146 → FL-234 | private, workforce | A workforce release needs an authorised day or window. Keep actual, billable and paid time separate. |
| [C402](../connections/reviews/session.json) | FL-167 → FL-234 | private, workforce | The workforce contract omits the approved work date. Require the latest signed revision and a mapped job. |
| [C434](../connections/reviews/custody.json) | FL-215 → FL-236 | private, workforce | Issued accessory history is outside schedule permissions. Resolve remaining quantities in FL-215. Requires a separately reviewed custody permission and minimal contract before exchange. Paired denial only. |
| [C444](../connections/reviews/custody.json) | FL-235 → FL-236 | private, workforce | A desk or asset confirmation lacks an unambiguous physical obligation and row version. Keep manual reconciliation in FL-235. Requires a separately reviewed custody permission and minimal contract before exchange. Paired denial only. |
