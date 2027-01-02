# Suite connections unavailable on the released packages

The released packages cannot perform these workflows. Earlier guest or policy tests may cover only part of a route. Each row links to the recorded evidence and describes the outstanding requirement. All of these pairs also passed [installed refusal checks](unavailable.json) with every review family on. A successful recheck alone does not authorise activation. See [the proposed scope changes](authority-gaps.md).

Run `python -B scripts/suites/progress.py --check --resume C442` with any ID below for its app versions, fields and test references. Use `python -B scripts/connections/recheck.py ID` to list the existing installed tests. Re-run them in isolated databases using [the verification instructions](route-verification.md).

## Suite release build only

The published apps hold the code for these 25 workflows. An ordinary FormLogic release refuses them, because only [the suite release build](release-37.md) has the host side. The [site receipt](site-14.json) records FormLogic.com build 2026-12-21.14 with an earlier release of the packages. Installation and delivery stayed paused. The present packages have not been deployed yet.

Five use [owner releases](authority-trials.md) of the source app. The other 20 use [paired handoffs](paired-handoffs.md) with separate review permissions or a read-only lookup.

| ID | Source → destination | Tested versions | Missing from an ordinary release |
|---|---|---|---|
| C026 | FL-013 → FL-234 | 1.1.0 → 1.1.0 | A locked board snapshot supplies neither approved minutes nor an approved job. Require signed work time. |
| C036 | FL-019 → FL-250 | 1.1.0 → 1.1.0 | Access delay is not working time. Require an approved duration from the timesheet authority. |
| C075 | FL-045 → FL-098 | 1.1.0 → 1.1.0 | Neither the source reservation nor the warehouse order records a route. Van identity and service zone cannot establish route_ref. Require an approved route source and pane unit before any proposal. |
| C088 | FL-054 → FL-236 | 1.1.0 → 1.1.0 | Key return time is not a schedule window. Reconcile receipts locally, retaining security details in FL-054. Requires a separately reviewed custody permission and minimal contract before exchange. Paired denial only. |
| C127 | FL-085 → FL-242 | 1.1.0 → 1.1.0 | Build approval does not attest one option version. Require an immutable approved option list. |
| C145 | FL-103 → FL-136 | 1.1.0 → 1.1.0 | Grazing herd movement is aggregated. Require an individual horse transfer and verified origin and destination. |
| C165 | FL-114 → FL-125 | 1.1.0 → 1.1.0 | A dispatch date cannot prove an individual sample seal. Require container-level seal event and sample manifest. |
| C168 | FL-117 → FL-119 | 1.1.0 → 1.1.0 | Requires a versioned event-level finance decision, contract and rule to allocate payable non-overlapping minutes, plus decision timestamp. Paired-pack denial only. |
| C176 | FL-125 → FL-129 | 1.1.0 → 1.1.0 | Receipt code lists and dates cannot prove a plot-level receipt instant. Require a scoped sample receipt without lab results. |
| C218 | FL-167 → FL-164 | 1.1.0 → 1.1.0 | Decision references alone cannot satisfy workforce scope. Obtain explicitly published eligibility with a limited period. |
| C220 | FL-169 → FL-164 | 1.1.0 → 1.1.0 | A certificate date lacks a precise issue instant. Require an explicit eligibility release. Never grant competence from a certificate alone. |
| C253 | FL-202 → FL-201 | 1.1.0 → 1.1.0 | FL-202 selections have no release_ref or print licence. Pixel dimensions cannot establish print_size. No authorized quantity or unit. |
| C260 | FL-208 → FL-201 | 1.1.0 → 1.1.0 | FL-208 deliveries describe chapter files. There is no approved print edition, proof-run authorization, quantity or unit. |
| C281 | FL-229 → FL-224 | 1.1.0 → 1.1.0 | A submission is not an award. Require verified award evidence and a contractual delivery date. Paired denial only. |
| C282 | FL-230 → FL-235 | 1.1.0 → 1.1.0 | A mentoring action is outside workforce scheduling scope. Keep induction tasks local pending separately reviewed permission. Paired denial only. |
| C285 | FL-233 → FL-236 | 1.1.0 → 1.1.0 | A uniform loan is neither availability nor eligibility. Reconcile unreturned quantities in FL-233. Requires a separately reviewed custody permission and minimal contract before exchange. Paired denial only. |
| C356 | FL-091 → FL-234 | 1.1.0 → 1.1.0 | Use a separately approved published schedule from C283 and ask an authorised person to enter actual time. Only C286 may convey approved labour cost. |
| C388 | FL-145 → FL-234 | 1.1.0 → 1.1.0 | The workforce field list has no approved day or window. Require a dated time release and explicit job mapping. |
| C389 | FL-146 → FL-234 | 1.1.0 → 1.1.0 | A workforce release needs an authorised day or window. Keep actual, billable and paid time separate. |
| C402 | FL-167 → FL-234 | 1.1.0 → 1.1.0 | The workforce contract omits the approved work date. Require the latest signed revision and a mapped job. |
| C434 | FL-215 → FL-236 | 1.1.0 → 1.1.0 | Issued accessory history is outside schedule permissions. Resolve remaining quantities in FL-215. Requires a separately reviewed custody permission and minimal contract before exchange. Paired denial only. |
| C440 | FL-228 → FL-250 | 1.1.0 → 1.1.0 | Physical receipt lacks an approved line expense. Require a reconciled supplier invoice. |
| C442 | FL-232 → FL-164 | 1.1.0 → 1.1.0 | FL-232 requests.role_title is optional free text. Neither a canonical skill nor a published role-to-skill relationship is available. C442 contains only role_ref and skill_ref, which cannot satisfy workforce scheduling restrictions. Requires a verified published source and an approved change to the design or policy. |
| C444 | FL-235 → FL-236 | 1.1.0 → 1.1.0 | A desk or asset confirmation lacks an unambiguous physical obligation and row version. Keep manual reconciliation in FL-235. Requires a separately reviewed custody permission and minimal contract before exchange. Paired denial only. |
| C447 | FL-240 → FL-232 | 1.1.0 → 1.1.0 | Team minimums cannot prove role, site or uncovered count. Require a published gap after reconciling roster capacity. |