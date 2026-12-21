# Limited suite connections

The [installed-pair report](inbox.json) records the exact version pair, adapter revision, fields, workflow and extra consent for each local check. The [progress report](progress.json) keeps the original release restrictions alongside these results. These tests use isolated MySQL databases and separately installed SQLite apps. The reviewed catalogue stays unchanged.

The combined run passed 240 tests with 14,865 assertions across 177 route IDs. Tests recorded 233 successful workflows. Fifty-six routes exercised both decision outcomes in separate installations. The remaining tests cover related denials. Both C120 and C121 use the existing FL-080 event name for site membership, even if the organiser name differs.

## What a user can do

1. On a test host, set the ordinary installation, delivery and workspace gates described in [the operator notes](README.md). Enable `SUITES_REVIEW_INBOX=1` for 104 owner review workflows or `SUITES_EXTRA_LOOKUPS=1` for 15 additional lookups. Also enable `SUITES_PRIVATE_LOOKUPS=1` alongside the lookup gate for the six private read-only comparisons. With all three gates on, 52 additional owner reviews are available. Every route still needs explicit consent. All gates default to off.
2. Open the suite, choose the correct business and site, and review one connection. Match both existing apps and their records. Confirm the proposed scope, local time zone where required and an expiry. The owner must review the projected fields before granting the link. Each confirmation uses the exact preview digest.
3. For a request, separately enable the approved actions. Send from the source application and review in the receiving application's Connections panel. Check the decision back in the source app. An inbox acceptance records a decision only. There is no implied booking, payment, volunteer assignment, work order, collection or delivery. A lookup exposes its selected fields while authority is current.
4. Replacing a selected record, cancelling the shift, revoking a grant or disabling the gate blocks subsequent access. Reopen the wizard for a fresh preview when a mapping changes. Pausing preserves guest records and receipts. Completed inbox checks continue to count as partial on the suite home.

## Progress since the published discovery build

The local changes add 104 installed workflows across 110 apps in all 25 industries. There are 93 additional owner reviews and 11 additional lookups. The 228 outstanding C designs are listed in [the dependency report](remaining.md). None of these local checks enables production delivery. The five installed browser cases and the separate mocked approval checks are documented in [the UI report](ui.md).

## Business cases

| Scope | How the apps are matched | Limit |
| --- | --- | --- |
| 54 existing inbox recipes | The host retains each route's existing field selection and predicates. Cases include failed deliveries, checklists, completed services, a room check and a mapped courier stop. | Individual owner approval, no delegation. A route cannot acquire a native command through this gate. |
| C002 damaged hire unit | Only the newest non-demo single-unit inspection with a damaged return in maintenance can match a unique local machine by exact serial. The owner confirms the period. | Only an opaque unit reference, damage code and inspection instant reach review. Serial numbers stay out of picker results and receipts. |
| C303 issued hire line | An active booking with an outstanding line must match the courier's unique external reference and planned delivery on the booking start date. The courier supplies the actual offset-bearing appointment. | The receiver sees scoped references. No address, contact, appointment or customer is sent to the other app. |
| C224, C227, C230, C236, C237, C405 and C409 | The owner chooses an actual tee group, race wave, fishing event, committee action, garden duty, social round or scheduled climbing reset and confirms a specific local shift. Active site, role, applicable dates, clock times and mapping revisions are checked. | No personal details or staffing assumptions. A gun start, due date or event date alone cannot determine a shift. |
| C041 | The receiving owner confirms the existing project-only mapping. | No claim of room availability. |
| 34 [supply, trace and production requests](supply.md) | Select existing records with compatible quantities, units, dates and versions. | No stock movement, purchase order, accounting entry or release. |
| 24 [handoff requests](handoffs.md) | Match a visitor host, collection slot or courier run and verify recipient authority. | No sign-in, transfer or dispatch. |
| 13 [vacancy requests](vacancies.md) | Check calendar capacity, service length and explicit time-limited release. | No reservation, contact or offer. |
| Seven [scheduled requests](private-and-scheduled.md) | Match confirmed times to the source date and suitable local resource. | No calendar write. |
| Five membership and ten [support requests](private-and-scheduled.md) | Check eligibility, match the receiving record and authorise limited references for at most 24 hours. | No personal profile, communication or automatic status change. |
| Six [private comparisons](private-and-scheduled.md) | Confirm one eligible reference and reviewer scope. | No general access to source records. |
| Five decision-based and nine earlier [additional lookups](supplemental.md) | Each uses its reviewed source, local comparison and explicit mapping. | No record writes or unsupported time, label, venue or clearance claims. |

## Reproduce

Use the original reviewed staged packs, the complete released catalogue and the isolated hire candidate tree. Only C005 uses the hire test tree. The two inbox routes that reference the updated FL-052 package require its reviewed release version. No live configuration or customer data is needed.

```powershell
python -B scripts/suites/verify-inbox.py --projects .git/workspace/staged --catalogue .git/workspace/live7/catalogue --hire .git/workspace/hire-candidate-2/staged --jobs 3 --record
python -B scripts/suites/verify-inbox.py --check
python -B scripts/suites/progress.py
python -B scripts/suites/progress.py --check --resume
```

Use `--group requests`, `--group special`, `--group hire` `--group lookups`, `--group vacancies`, `--group support`, `--group members`, `--group handoffs`, `--group slots` or `--group supply` without `--record` for a narrower rerun. Each ID belongs to one group. The recorder requires two passing decisions per supply, schedule, membership or support ID and one success for each other ID. PHPUnit warnings and skips fail verification. On the same test host, use `--resume` with the same logs, inputs and command to reuse completed checkpoints after an interruption. Use a fresh log directory after changing a guest archive or runtime. It checks inputs before and after running and writes no raw records or session identifiers. The offline check validates the recorded inputs and coverage without reinstalling apps.

The installed tests use the actual host services and guest schemas. Some tests seed controlled business records directly in temporary databases. They establish what happens after an eligible record exists. The private PHP build was needed for guest machine creation in FL-097 and shift creation in FL-182. These browser checks succeeded on Windows x64 using that build. The distributed engine still fails on those two creation paths. [Browser coverage](ui.md) and [runtime limitations](candidates.md) are reported separately.
