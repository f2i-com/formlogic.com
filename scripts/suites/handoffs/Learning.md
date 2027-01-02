# Learning evidence for FL-164

These private rules correlate a signed work decision or course certificate with an existing, independent competency assessment. They grant no role, qualification, permission or assignment. The receiving key is `evidence.id` in FL-164.

## Owner input

The supplement must include the source person ID in `sourcePerson`, the source category or course ID in `sourceSubject`, exact FL-164 identifiers `staffId`, `skillId`, `roleId` and `reviewId`, positive integer `reviewVersion`, date fields `validFrom` and `validUntil` and an exact `verificationRef`. Set `confirmAssessment` to boolean `true` only after checking the native assessment and the person and subject mapping. The host separately requires the owner, receiver, evidence, expiry and independent review. These checks cannot establish the authenticity of an external record.

### C218 apprentice sign-off

Supply the FL-167 `decisions.id` and decision code as `verificationRef`. The entry must link back to the current approval and agree on apprentice, supervisor, root, work date, duration, activity, site and category. The rule checks the signed copy using FL-167's field order and digest format, the active supporting evidence count and the applicable supervisor licence. A successor decision, another approved entry on the same root, or an equal or later revision blocks release. The source decision instant provides `verified_at`. The root entry is the single-use claim. [C402](Time.md) uses the same validation starting with the signed entry ID.

FL-164 must have a reviewed workplace observation on the work date, the same category qualification unit on the skill and the exact decision code on the assessment. The assessment must be dated on or after sign-off.

### C220 course certificate

Supply the FL-169 `certificates.id` and certificate number as `verificationRef`. The supplement additionally requires the actual `issuedAt` in UTC with seconds, the integer `utcOffsetMinutes` at issuance (−720 through +840) and explicit boolean `confirmIssueInstant`. The supplied instant must have occurred and its local day must match `issued_date`. An issue day alone is insufficient.

Require an active participant, completed course and an enrolled or completed, certified registration with a current, issued, threshold-based certificate. Recalculate attendance from completed sessions and marks using the native makeup cap and integer basis points. Reconcile registration and certificate snapshots and reject withdrawn registrations, exceptions, revocation, incomplete sessions or a changed threshold. The registration is the single-use claim.

FL-164 must have a reviewed certificate upload dated on the issue day with the same certificate number on the evidence and assessment. A skill that requires practical assessment cannot use this route.

## Current assessment

The exact staff member, role, skill and role requirement must all be active. Require the latest unambiguous review for that person and skill to be `competent`, backed by the selected evidence and carrying the supplied version, verification reference and validity window. The review date and validity end are inclusive UTC calendar days. Reject attendance alone, future or expired reviews, superseded or voided evidence, same-day conflicting reviews and any newer assessment evidence awaiting resolution.

## Local proof

Run `php scripts/suites/handoffs/check.php C218 C220` on the pinned catalogue. The synthetic in-memory fixtures exercise 21 explicit invalid inputs plus unknown fields and source and target changes. This verifies rule behavior in PHP. An installed guest and host run is a separate check.
