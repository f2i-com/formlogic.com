# Limited suite connections

The [installed-pair report](inbox.json) records the exact version pair, adapter revision, fields, workflow and extra consent for each local check. The [progress report](progress.json) keeps the original release restrictions alongside these results. These tests use isolated MySQL databases and separately installed SQLite apps. The reviewed catalogue stays unchanged.

The combined run passed 80 tests with 5,785 assertions. The 73 route IDs each produced one success marker. Additional denial cases share the same test selectors. Both C120 and C121 use the existing FL-080 event name for site membership, even if the organiser name differs.

## What a user can do

1. On a test host, set the ordinary installation, delivery and workspace gates described in [the operator notes](README.md). Enable `SUITES_REVIEW_INBOX=1` for the 63 owner review workflows or `SUITES_EXTRA_LOOKUPS=1` for ten additional lookups. All are off by default.
2. Open the suite, choose the correct business and site, and review one connection. Match both existing apps and their records. Confirm the proposed scope, local time zone where required and an expiry. The owner must review the projected fields before granting the link. Each confirmation uses the exact preview digest.
3. For a request, separately enable the approved actions. Send from the source application and review in the receiving application's Connections panel. Check the decision back in the source app. An inbox acceptance records a decision only. There is no implied booking, payment, volunteer assignment, work order, collection or delivery. A lookup exposes its selected fields while authority is current.
4. Replacing a selected record, cancelling the shift, revoking a grant or disabling the gate blocks subsequent access. Reopen the wizard for a fresh preview when a mapping changes. Pausing preserves guest records and receipts. Completed inbox checks continue to count as partial on the suite home.

## Business cases

| Scope | How the apps are matched | Limit |
| --- | --- | --- |
| 54 existing inbox recipes | The host retains each route's existing field selection and predicates. Cases include failed deliveries, checklists, completed services, a room check and a mapped courier stop. | Individual owner approval, no delegation. A route cannot acquire a native command through this gate. |
| C002 damaged hire unit | Only the newest non-demo single-unit inspection with a damaged return in maintenance can match a unique local machine by exact serial. The owner confirms the period. | Only an opaque unit reference, damage code and inspection instant reach review. Serial numbers stay out of picker results and receipts. |
| C303 issued hire line | An active booking with an outstanding line must match the courier's unique external reference and planned delivery on the booking start date. The courier supplies the actual offset-bearing appointment. | The receiver sees scoped references. No address, contact, appointment or customer is sent to the other app. |
| C224, C227, C230, C236, C237, C405 and C409 | The owner chooses an actual tee group, race wave, fishing event, committee action, garden duty, social round or scheduled climbing reset and confirms a specific local shift. Active site, role, applicable dates, clock times and mapping revisions are checked. | No personal details or staffing assumptions. A gun start, due date or event date alone cannot determine a shift. |
| C041 | The receiving owner confirms the existing project-only mapping. | No claim of room availability. |
| Nine [additional lookups](supplemental.md) | Each uses its reviewed source, local comparison and explicit mapping. | No record writes or unsupported time, label, venue or clearance claims. |

## Reproduce

Use the original reviewed staged packs, the complete released catalogue and the isolated hire candidate tree. Only C005 uses the hire test tree. The two inbox routes that reference the updated FL-052 package require its reviewed release version. No live configuration or customer data is needed.

```powershell
python -B scripts/suites/verify-inbox.py --projects .git/workspace/staged --catalogue .git/workspace/live7/catalogue --hire .git/workspace/hire-candidate-2/staged --jobs 3 --record
python -B scripts/suites/verify-inbox.py --check
python -B scripts/suites/progress.py
python -B scripts/suites/progress.py --check --resume
```

Use `--group requests`, `--group special`, `--group hire` or `--group lookups` without `--record` for a narrower rerun. The full recorder requires every expected ID exactly once, a successful PHPUnit exit and no skipped tests. It checks inputs before and after running and writes no raw records or session identifiers. The offline check validates the recorded inputs and coverage without reinstalling apps.

The installed tests use the actual host services and guest schemas. Some tests seed controlled business records directly in temporary databases. They establish what happens after an eligible record exists. The private PHP build was needed for guest machine creation in FL-097 and shift creation in FL-182. These browser checks succeeded on Windows x64 using that build. The distributed engine still fails on those two creation paths. [Browser coverage](ui.md) and [runtime limitations](candidates.md) are reported separately.
