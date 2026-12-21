# Time windows, membership and support reviews

These workflows run against existing installed apps in the same business and site. The operator must enable the local trial gates in [the inbox guide](inbox.md). The owner confirms the mapping, time zone, purpose and expiry. An evidence reference identifies the owner's decision. Keep personal information out of it. FormLogic cannot verify documents or consent held outside the connected apps.

## Scheduled requests

Use the review inbox gate. Confirm a dated, authorised time and check the receiving resource and any handling requirements. The service rejects invalid local times, ambiguous daylight-saving times and reversed windows. Each request is tied to one source record and one receiving match. The receiving operator can accept or decline. Acceptance never reserves a resource or changes its calendar.

| ID | Owner decision | What the host checks |
|---|---|---|
| C010 | Confirm a towing vehicle and the transfer time | Requested transfer, available trailer, two active depots, current origin and no conflicting active vehicle booking |
| C011 | Choose a trailer and pickup depot for a booked move | Move date, actual trailer type, active depot and schedule conflicts including open transfers |
| C079 | Authorise a berth lift time | Confirmed or checked-in stay, active berth and same registered vessel in the yard |
| C080 | Authorise a return time after the work | Approved work before the planned relaunch date, vessel ashore, no flagged occupancy conflict and the same registered marina vessel |
| C189 | Confirm the training room interval | Scheduled lesson within the cohort dates and no conflicting session or closure |
| C383 | Approve a van interval that covers the route | Same vehicle registration, stop travel, access delay, duration of all active booking lines, scheduled breaks and no conflicting vehicle booking |
| C406 | Confirm the clubhouse interval | Open competition on that day and no conflicting session or closure |

A vehicle's availability does not certify its towing capacity. The owner must check suitability and permissions. Boat and van registration matching uses a keyed digest. No registration number enters the receiving projection. C079 and C080 use a single approved instant. Review staff still arrange the actual movement.

## Read-only private references

Enable the extra lookup and private gates. Grant a single named receiving installation access to a selected projection. The receiving owner sees only the approved facts. Changed versions, withdrawn grants or missing prerequisites block reuse.

| ID | Receiving facts | Boundary |
|---|---|---|
| C091 | Listing alias and scheduled inspection time | Matched property campaign and time range. No address or attendee list. |
| C370 | Site and shift aliases and exact shift window | Matched camp swing. No crew or handover notes. |
| C386 | Device alias | Matched serial, valid unit, owner period check and separate ledger grant. No serial disclosure, loan or stock write. |
| C401 | Skill and role aliases | Active requirement and open course. No student record or eligibility decision. |
| C186 | Route alias, start and duration | Owner confirms travel, water and latest finish. A five-minute maximum applies to the lookup grant. |
| C208 | Start and duration | Cancelled appointment and matching service, clear day and at most five minutes of access. No voucher details. |

The vacancy checks release a short-lived observation. Nobody receives a hold, booking or offer. See [waitlist reviews](vacancies.md) for the separate approval paths.

## Private owner reviews

Enable the review, extra lookup and private gates together. Access is limited to 24 hours. Check the receiving account locally. The owner separately authorises sending. The recipient rechecks the matched references before deciding. The source sees the decision, including on replay. Source evidence, guest versions and grants must remain current. The tests cover both receipt outcomes.

| IDs | Scope | What remains in the originating or receiving app |
|---|---|---|
| C232, C310, C410, C411, C414 | Confirm current membership against one player, household, angler or garden member. C232 includes the season alias. | Active coverage, renewal, plan, dates and household relationship are checked in FL-181. Only aliases and an active flag are shared. |
| C090, C448 | Match a pending opt-in callback or an unsent renewal reminder to the receiving team | The owner must match the contact locally. No address, name, message or automatic contact. C090 omits a date that cannot establish the precise deadline. |
| C200 | Match a confirmed booking and its equipment to the receiving room and device | The AV app checks equipment faults, preparation lead time and conflicting events. No event is created. |
| C266, C272, C287 | Match a software seat to a device, an inbound thread to a helpdesk client, or an IT equipment task to a configured device type | Device, helpdesk classification and hardware type are local choices. Message bodies, personnel and assignee information are excluded. |
| C273, C275, C277 | Send a missing requirement, a current translation reference or an evidence request to an existing client project | The same project and client must remain active. C275 matches the confirmed language code and excludes the date-only deadline. No attachments, claims or translated text are sent. |
| C293 | Review the exact shared revision against the current submission | A changed revision or a decision already on the submission prevents the match. No approval is applied to the submission. |

## Verification

Run the [combined installed test command](inbox.md). For targeted checks, replace `--record` with `--group slots`, `--group lookups`, `--group members` or `--group support`. These tests use disposable guest records. See [browser evidence](ui.md) for workflows also tested through guest APIs and the owner interface. The production site exposes discovery only.
