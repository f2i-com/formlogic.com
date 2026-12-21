# Internal IT ticket handoff

An owner of two supported installations in the same FormLogic business can open one internal IT Support ticket from the selected record. The connection needs matching site names and explicit confirmation that they refer to the same site. The underlying setup fields are agency_name for FL-218, building_site for FL-219, organisation_name for FL-248 and provider_name for FL-211. Where those values differ the wizard refuses the link. Do not alter a real business name to force a match.

| Workflow | Eligible evidence | Shared fields |
| --- | --- | --- |
| C270 | A submitted maintenance request on an active site, still unreleased and unwithdrawn | Request, site and priority. Both native priority vocabularies match. |
| C271 | Open non-internal fault on a faulty device assigned to the selected active room | Device and room only. The generated fault number is not a fault classification. |
| C300 | Open equipment exception on a completed run with a failed answer and the exact item on a locked checklist version. The owner must verify the issue concerns IT hardware. | Branch and the explicitly approved IT_HARDWARE classification. No inferred device. |

## Use

1. From the source app choose **Manage connections** and the relevant workflow. Confirm the site. Pick the record and verify its organisation against the client code in IT Support. The support client must be active with a local primary contact. The host never displays or copies that contact to the source. Review the exact item key when connecting a branch checklist. Set an expiry and inspect the projection before connecting.
2. Enable commands separately and send the issue for review. From IT Support, check the generated subject and client code. Decline or approve, then create the approved ticket. C271 and C300 use normal priority and the hardware category. C270 uses helpdesk. The ticket is internal, open and unassigned. FL-211 resolves the requester from its own client. The operation adds no billing period, time entry or charge.
3. If acknowledgement is interrupted, verify the same installation and mapping and recover the existing receipt. The event, grant, approved subject, native idempotency receipt and live ticket must agree. A collision, ambiguous match, invalid source, changed client, missing grant or expired link blocks application. Check both records locally before changing a mapping. Approved work is held on disconnect. No customer-facing delivery runs automatically.

Only the receiver can approve and apply. Every decision rechecks host permissions and record versions. The adapter uses only POST /api/tickets, with a deterministic ticket code and a per-event idempotency key. Free text, URLs, names, serial numbers, investigation notes and prices do not enter the subject. The installed tests use synthetic source rows and the original 1.0.0 or 1.1.0 archives, including native client creation and the real ticket endpoint.

Run `tests/Integration/TicketDeliveryTest.php` with the original staged catalogue and `FORMLOGIC_SPECIALIST_PROJECTS=1` via [the isolated runner](README.md). The UI decision tests are in `TicketDecision.test.tsx`.
