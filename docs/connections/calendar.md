# Receiver-initiated calendar and service lookups

[Eight mappings](calendar.json) add read-only workflows to the owner wizard. The owner chooses the business, primary installations, exact local references, fields and access period. Both apps must be set up and have the same configured site. Some guests store an organisation or shop label instead of a site code. Only a single-site deployment with explicitly confirmed matching labels can use those pairs. Company names alone cannot authorise a link.

The grant is limited to the owner of both installations. There is no delegation, background sync, guest mutation, historical import or reservation. The receiving app asks for one current view. An installation change or revised mapping requires a fresh review. The source app cannot initiate the lookup or enable commands.

## How the mapping works

[CalendarLookup](../../formlogic/backend/src/Services/Workspace/CalendarLookup.php) checks the corresponding official row and both guest packages. Static host queries use parameter values only. Each preview and read checks exact source and target codes and revisions. The approved mapping stores local locators and a keyed evidence digest. Current reference data is read again from the independent databases when the owner opens the destination view. Outgoing identifiers are scoped to the installation pair and link revision.

Clock-based lookups require an explicit IANA site zone. The adapter refuses ambiguous local times, daylight saving gaps, duration mismatches, malformed clocks and inconsistent minute columns. It returns UTC plus the site zone. A date-only value remains a calendar date.

| Recipe | Required evidence | What makes the lookup unavailable |
|---|---|---|
| C028 | Next scheduled routine FL-014 visit. Its site carries the active FL-246 agreement code. | A competing earlier or same-day visit, expired agreement or mismatched account |
| C078 | FL-046 completed handover with one non-substituted fitted part. Exact SKU, serial and expiry agree with one delivered FL-247 line. | Missing serial, duplicate, return, expiry or substitution. There is no independent warranty ID, so omit `warranty_ref`. |
| C098 | Confirmed unsplit FL-063 tour and scheduled departure match the supplier reference, date and start of the selected FL-064 activity. | Waitlist, cancellation, inactive tour or changed itinerary |
| C101 | FL-066 same-day charter matches the selected FL-064 cruise. Arrival means return to the marina. | Weather advisory or hold, inactive vessel, invalid seat limit, overnight trip or changed itinerary |
| C184 | Assigned FL-133 lesson matches one active FL-136 horse by code. | Competing assignment, reallocation, inactive horse or cancelled lesson |
| C202 | Completed FL-151 session lies wholly inside a booked or completed FL-158 styling-chair block. | Different day, different chair, partial overlap, open session or conflicting enabled phone zone |
| C209 | FL-158 released future block matches one available FL-151 chair. An explicit access expiry must fall at or before the start. | Rebooking, competing rental, active session or overlapping scheduled appointment, including an unassigned appointment |
| C415 | Active FL-188 space closure matches an active FL-195 conference room within the event dates. | Lifted, venue-wide, past or out-of-conference closure |

No customer details, individual names, serial numbers, financial amounts, release reasons, access codes or contact fields are returned by the policy projection. These views convey the source's recorded facts only. A warranty determination, horse assignment, chair booking or itinerary change still belongs to its original application.

## Verification

Use the private pack staging directory from the [schema inventory](schemas/README.md). From the repository root run the same disposable fixture as [the AV and proof cards](cards.md).

```powershell
$env:FORMLOGIC_SPECIALIST_PROJECTS = '1'
python scripts/test-workspace.py --projects .git/workspace/staged tests/Integration/RouteCardsTest.php
```

The [tests](../../formlogic/backend/tests/Integration/RouteCardsTest.php) install and bootstrap each application, seed synthetic records, enrol and activate a real workspace link, inspect from both sides, verify writes stay disabled, and check the relevant stale or conflicting state. These are local service and guest integration tests. They do not assert a production rollout.
