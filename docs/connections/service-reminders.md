# Service reminders inside a renewals connection

C312 and C385 give the owner a dated follow-up in the receiving app’s **Manage connections** view. The reminder is visible while access and evidence remain current. It never contacts a customer.

FL-246 has notices for expiry, quote reminders, decision follow-up and non-renewal acknowledgements. Its native notice channels are email, portal, phone and letter. A service date does not establish any of those intentions. The connection records a review decision in FormLogic and reads the due date again when viewed. It does not create a guest notice, change a contract, schedule a visit or post a charge.

## Set up a reminder

1. Install the original 1.0.0 apps independently. The source company or business name and the receiving organisation name must match. Use one FormLogic business and confirm that the installations cover the same site.
2. From **Air Conditioning Service** choose **Propose next service** for a completed service and its unreplaced unit. From **Aquarium Maintenance** choose **Prepare service renewal** for the exact completed visit and tank reading. A visit to several tanks may have different intervals. Select the individual reading.
3. Select the active local agreement. Verify that its customer and asset match the selected source in both apps. The software cannot infer this relationship from names. Choose a site time zone and access expiry, then review the projected fields and approve the read-only link. To keep seeing the reminder as it comes due, allow access through the due date.
4. Enable commands separately and send the proposed date for review. In **Service Contract Renewals** open this connection, check the agreement and dates, then accept or decline. Acceptance shows a dated reminder with the number of local calendar days left or overdue. Close access by pausing or disconnecting.

## Evidence and limits

- C312 requires the latest unambiguous completed service to agree with the active unit’s last service date. The next date comes from that unit’s recorded due date. Replacements and future service completions are excluded.
- C385 verifies the reading belongs to the selected tank and visit at the same site. The measured date must match the visit date. The recorded next visit must equal the visit date plus that tank’s own interval. A newer or ambiguous reading invalidates the mapping.
- Both require an active, non-internal agreement and account. The last service and next due date must be within the current term. A scheduled or sent notice for the same day blocks the reminder. The unit or tank reference is scoped to the pair, purpose, business, site, grant revision and expiry. The other two fields are service_date and next_date.
- Only the owner can view and decide. Review requires the exact selected evidence and fresh decision token. A changed subject, stale agreement, conflicting notice, expired grant or revoked link stops access. The displayed decision is separate from the app’s notice queue. There is no background notification.

Run `tests/Integration/ServiceReminderTest.php` and `tests/Integration/RenewalTest.php` with the [disposable host runner](README.md), the original staged catalogue and `FORMLOGIC_SPECIALIST_PROJECTS=1`. The component cases in `ServiceDue.test.tsx` cover future, current and overdue dates without any send action.
