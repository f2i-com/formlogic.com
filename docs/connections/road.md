# Shift actions and haul road requests

## Owner walkthrough

1. Use separate pilot 1.0.1 installations of FL-111 and FL-116. Finish setup with the same site in both. Start from **Mine Shift Handover → Manage connections → Haul road issues**.
2. Choose a live shift action and manually check its area against the road section. This mapping covers open, blocked and in-progress actions in that area. Choose **Allow the owner to queue open requests** if the receiving app should create a native defect request. Existing review links stay review-only. Changing this choice requires pausing the link and approving a fresh preview.
3. Check the section, chainage limits, site, delegate and shared fields. Connect read-only, then separately enable commands. Propose a single shift action. The owner may dismiss it, finish review without sending, or prepare a road request. The owner supplies a local category, road severity and exact chainage in whole metres. A shift action priority does not establish road severity.
4. Approve the chosen version to queue the request. **Send approved road request** and the existing delivery worker both use the same grant and receipt checks. Open the resulting request in Haul Road Maintenance. Local staff decide whether to review, schedule, inspect, resolve or cancel it there. Only the shift supervisor can close the original action. Neither connection certifies safety.
5. For C160, start a separate **Road inspections** read-only connection from FL-116. Manually pair the active section with an entry in the receiving shift app. Open that link from FL-111 to see up to 50 recorded outcomes for this section. The list can cover multiple requests. It does not imply that a particular shift action was resolved. A voided inspection is excluded on the next read.

## Authority and recovery

C159 uses the fixed three-field projection in ShiftAssessment. Only the action reference and original shift reference reach the guest. The destination supplies the section reference. FL-116 assigns the UTC report date and request number. The guest receives a fixed inspection prompt. Titles, operator notes, costs, owner details and safety assessments stay in their original app.

The opt-in, active road, section bounds and local revisions are part of the approved policy. The owner alone receives the issue_road grant. Approval requires the exact event ID and review token. Delivery checks current access, the original sender, primary databases, site and mapping, the reviewed action and all feature flags. A source SQLite writer reservation protects the last check through the native POST /api/requests. The native requests.create handler commits its idempotency receipt together with the new open request. No host SQL writes to a guest database are required.

Retries use the same event ID and check the native request hash, response and matching live row before posting. A lost acknowledgement shows as pending until the host recovers the receipt. A manual reference collision or inconsistent receipt stops delivery. Pausing holds pending work. After reconnecting, proposing the same action recovers any previously committed receipt or requests a new review. Troubleshoot changed source and mapping conflicts before retrying. Do not delete receipts to force delivery.

C160 grants only a lookup. It reads recorded inspections against matching live requests and work orders with an active section and a non-void entry. Results contain scoped section and inspection references plus pass or rework_required. The business date lacks a time, so inspected_at is omitted. The inspection note, photo and inspector stay local.

## Local verification

With two private pilot packs staged as described in [the staging guide](../workspace/mining.md), run the following from the repository root.

```powershell
$env:FORMLOGIC_SPECIALIST_PROJECTS='1'
python scripts/test-workspace.py --projects .git/workspace/mining3/staged tests/Integration/RoadRequestTest.php
Remove-Item Env:FORMLOGIC_SPECIALIST_PROJECTS
```

Run the workspace and RoadRequestReview Vitest suites in formlogic/ui. The installed tests exercise both native apps, old-link consent, bounds, field injection, owner and site grants, lost acknowledgement, held review, stale source, receipt tampering and the independently approved inspection lookup.
