# Community Hall Bookings

C102 (retreat session), C223 (court booking) and C333 (coworking booking) can request a single space in FL-188 Community Hall Bookings 1.1.0. This option uses the existing standalone app. It starts off. Existing review-only links keep their policy digest and handling.

## Book a session

1. Open Connections in the source app as the owner of both installations. Choose the business and the matching site. Map a live source record and an active hall space, confirm the local IANA time zone, select the required fields and set an expiry.
2. Select **Allow the hall owner to book one session** to include the extra receiver permission. Check the proposed time and mapped space in the preview. Activating starts read access. Enable commands separately, then send the proposal.
3. In Community Hall Bookings, review the request. Declining ends the request. **Accept for follow-up** records the decision and enables the optional next step. There is no reservation yet.
4. Enter an active regular group code and a title appropriate for that group. **Prepare session for confirmation** saves and locks the selected details. Verify the group, local time, space and title before choosing **Book one session**. The hall checks availability again. Use the resulting session code for any subsequent changes or cancellation in Community Hall Bookings.

The owner can book one future session ending by 23:59 on the same local day. The hall applies its own group access rules. The group code, title and booking ID stay out of the sending view. Pricing, recurring bookings, caretaker notes, payments and automatic cancellation are outside this command. The hosted SQLite bridge in this test environment changed non-ASCII text during storage, even with correctly escaped JSON. The connection refuses affected titles before saving. Use 1–160 printable ASCII characters.

## Duplicate and recovery checks

The host locks the connection, checks the original accepted event, owner, mapping, expiry, revision and separate hall grant, then validates the fresh source schedule and group version. Each command has its own durable event linked to the original review. The receiver stores the stable idempotency key and HTTP 201 receipt in the same transaction as the session. An existing booking will occupy the requested time, so the host checks the receipt before it asks for availability again.

If the response is interrupted, refresh the receiving view. **Restore booking receipt** only verifies the existing session against the command hash, stored native response, staff audit entry and live record. It cannot submit a new booking. Missing or inconsistent evidence blocks replay. If the receipt or session has changed, reconcile it in Community Hall Bookings. Pausing or revoking holds unsent preparations and blocks replay or redirection. Accepted history survives. Review the hall calendar manually after a pause or expired grant.

## Optional AV preparation

C239 maps a scheduled hall session with AV facilities to an operational FL-219 room. C246 requires a published, non-break conference session with an active room and track and no conflicting session. C250 maps a scheduled or on-sale screening. Its end time excludes the cleaning buffer. All three use the venue's preparation lead time and reject conflicting room use. Select **Allow the AV owner to confirm one event** at setup. The source owner sends a proposal and the AV owner accepts it before preparing the local action.

Enter the verified local title, organiser, attendee count and conferencing platform in the AV app. No organiser, attendance or platform defaults are used. Attendance must fit the room. Review the local prep start and the room checklist, or the site's checklist if the room has none. Approve one event with 1–15 distinct pending checks. Text uses printable ASCII for the same runtime reason. The host stores approved details for the AV owner and never returns these values to the source view. The existing AV API assigns devices using its own room configuration. Check completion, charges and cancellation remain local. The same receipt rules apply. Changed or conflicting records require manual reconciliation in the receiving app.

## Local verification

The following commands use disposable installations and the staged release archives. Production data and guest app source are untouched.

```powershell
$env:FORMLOGIC_SPECIALIST_PROJECTS='1'
python scripts/test-workspace.py --projects .git/workspace/staged tests/Integration/HallSessionTest.php tests/Integration/AvSessionTest.php
python scripts/test-workspace.py --projects .git/workspace/staged -- --filter 'C102|C223|C333' tests/Integration/SessionEvidenceTest.php
```

The installed tests cover successful native writes on all six pairs, receipt recovery, duplicate submission, receiver-only access, wrong group, stale time and group, closures, interrupted grants, disabled events, review-only mode, rejection and altered receipts. The wizard tests are in `formlogic/ui/src/components/apps/HallSessionReview.test.tsx`.
