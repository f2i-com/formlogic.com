# Waitlist vacancy reviews

An owner can send one verified vacancy to the review inbox of their installed appointment waitlist (FL-245). The receiving owner acknowledges or declines the information. The review creates no opening, offer, hold, reservation or message. The two read-only checks C186 and C208 follow the separate private lookup path.

## Scope and controls

The local host needs `SUITES_PRIVATE_LOOKUPS`, `SUITES_EXTRA_LOOKUPS`, `SUITES_REVIEW_INBOX` and `SUITES_DELIVERY` all set to `1`. Workspace read, write and events are required for a full review. Leave these trials disabled on customer installations. No grant is created during installation.

1. Install the relevant suite or module and finish setup for both applications at the same site. The actor must own both installations within the same business.
2. In the suite, choose a released source record and a matching active waitlist service. The source picker shows date, time, duration when known, and a short fingerprint to distinguish otherwise identical resources. The receiving service code stays local.
3. Confirm the site and supply a non-personal evidence reference, the local date, time, time zone, duration and available places. One place is allowed except for swimming classes, where the count must match the current remaining capacity. Confirm the release, the open calendar window, privacy and review-only scope. A clinic review requires confirmation of the clinic's release.
4. Select an expiry within five minutes and before the vacancy. Preview the selected facts and approve that exact preview. Changes to the decision or mapping require a fresh preview. Direct workspace approval, attaching an earlier grant and delegating to another user are disallowed.
5. Enable sending, submit once in the source app, then inspect and acknowledge or decline in the destination inbox before expiry. The same owner may perform the separate actions. These thirteen designs have private and vacancy permissions and require no independent second approver.

The host records the owner's decision against the installation pair, site, grant revision, record and version, evidence reference, service, window, available count and expiry. The evidence reference points to the owner's local evidence. FormLogic does not independently authenticate that external evidence. It rechecks both scopes, the approved mapping and actual live calendars before submitting or responding. A matching service must remain active, have the selected duration and have no overlapping open, offered or booked opening. Calendar windows must remain on a single local day without a time zone offset change. Only scoped aliases, the start and either duration or capacity cross to the receiving review. The receiver does not receive source names, notes, contact details, evidence reference or raw guest identifiers.

## Calendar checks

| Trial | Selection | Source | Additional conditions |
|---|---|---|---|
| C183 | S14 | FL-132 | The cancelled appointment covers both the bath and grooming intervals. Shared stations and overlapping grooming must remain clear. |
| C192 | S15-M01 | FL-141 | One open clinic slot on its listed weekday with no pending or accepted offer. |
| C205 | S16-M02 | FL-154 | A cancelled artist session. The artist is active with no overlapping scheduled session. |
| C206 | S16-M03 | FL-155 | A voided fitting with a void timestamp and no other scheduled fitting that day. Owner supplies the duration. |
| C225 | S18-M04 | FL-174 | A cancelled booking for that exact class date, within term, subject to class and lane limits. |
| C307 | S01-M04 | FL-004 | A cancelled costume fitting with a known end time and no overlapping scheduled fitting. |
| C350 | S09-M01 | FL-081 | A cancelled fitting with no other scheduled fitting that day. Owner supplies the duration. |
| C384 | S14-M04 | FL-138 | A scheduled class within an active cohort with a withdrawal and space below the enrolment cap. Owner supplies the duration. |
| C391 | S15-M04 | FL-149 | A released series occurrence with no allocated equipment. Room availability, turnaround buffer and practice time zone must match. |
| C392 | S16 | FL-151 | A cancelled barber appointment with an active barber, available chair and clear day for the queue, sessions and bookings. |
| C399 | S17-M02 | FL-162 | A cancelled lesson with an active vehicle. Travel buffers are checked across the timetable. |
| C407 | S18-M04 | FL-174 | A completed transfer to another class on the same weekday with a moved booking. Recount the original class on that date. |
| C412 | S19-M01 | FL-183 | A cancelled collection in an approved window and weekday with no competing appointment or active parcel. |

## Local verification

Run from the repository root with a reviewed local catalogue and isolated test database.

```powershell
$env:FORMLOGIC_SPECIALIST_PROJECTS = '1'
python -B scripts/test-workspace.py --projects .git/workspace/live7/catalogue tests/Integration/SuiteVacancyTest.php -- --fail-on-skipped --fail-on-warning
```

[SuiteVacancyTest](../../formlogic/backend/tests/Integration/SuiteVacancyTest.php) installs each pair via the suite planner, queue and worker. It uses disposable settings and representative source records, creates the clinic slot through FL-141, and creates every service and subsequent conflicting opening through FL-245 guest APIs. It exercises host choices, preview, approval, send, inspection, duplicate acknowledgement, disabled access and denial after a conflicting opening. Each proof also checks that an altered private or vacancy grant blocks acknowledgement and that the review creates no openings or offers.

This test verifies the host service and guest API paths. It does not exercise every source app's cancellation UI, perform live customer actions or prove that a future opening can be atomically reserved across two applications. Such reservations need fresh source authority and app-level race protection before any offers could be enabled.
