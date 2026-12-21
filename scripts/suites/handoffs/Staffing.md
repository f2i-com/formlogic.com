# Induction, role requirements and roster capacity

The following private rules use the versioned owner release. They never assign a worker, publish a shift, grant a qualification, send an offer or edit an induction task. A supplemental declaration represents the owner's review of external evidence. The code cannot independently authenticate an external roster or publication.

## C282 induction follow-up

Select the FL-230 `actions.id` of an open or ongoing induction task assigned to the matched mentee in an active cohort. The due date must still be current and fall inside the cohort. Select an existing FL-235 `tasks.id` for the induction buddy with the same due date and a named current assignment. The mentee and starter must have the same nonempty user identifier across all related rows.

Supply `starterCode`, `taskCode`, integer `taskVersion`, `assignmentCode` and integer `assignmentVersion`. Confirm the exact follow-up with `confirmedInduction` and the named recipient with `confirmedRecipient`. Both must be boolean `true`. The shared fields are the scoped starter and action references and the due date. The claim is per action.

## C442 protected lookup

The owner explicitly publishes a role and skill pair for one current version of a future FL-232 staffing request. Select `requests.id` and the exact active mandatory or role-specific FL-164 `requirements.id`. The role and skill must both be active.

Supply `publicationCode`, integer `publicationRevision`, UTC `publishedAt`, integer `requestVersion`, `roleCode`, integer `roleVersion`, `skillCode`, integer `skillVersion` and integer `requirementVersion`. Certify the published mapping with `confirmedPublication` and agree to the protected read with `confirmedLookupOnly`, both boolean `true`. The request's free-text title is never parsed. Only role and skill references are in scope. The claim identifies the request and pair. The host must use the protected lookup path without an inbox action.

## C447 roster gap

Select one active FL-240 `minimums.id` in a published leave period. The minimum must be mandatory, unambiguous and outside any blackout. Select one exact unfilled FL-232 `requests.id` at the current site with no live offers, committed placements or overlapping active requests at that site.

* Supply `rosterRef`, positive integer `rosterRevision`, UTC `publishedAt`, `roleCode`, `siteCode`, UTC `startAt`, UTC `endAt`, IANA `zone`, `requestCode` and integer `requestVersion`. UTC instants use `YYYY-MM-DDTHH:MM:SSZ`. The roster must have been published after or at the leave publication and no later than now.
* Confirm `confirmedSingleRole` only after verifying the whole minimum and the exact receiving request cover the same role, site and interval. Confirm `confirmedRoster`, `confirmedAbsences` and `confirmedNoDuplicate` after reconciling committed assignments, absences and duplicate supply. These four fields must be boolean `true`.
* Provide `assignedMemberCodes` as a sorted unique list of rostered team member codes. Membership alone establishes no coverage. Each listed member must be active and free of approved or unresolved leave that day. The list stays local. Its length plus the positive integer `shortageCount` must equal the published minimum.
* The full shift must be in the future, timed to whole minutes within one local day and at least 24 hours clear of a time-zone transition. The shift's local day, start, end, duration and shortfall must match the request. The claim is limited to one release per minimum and local day.

The shared fields are the scoped role and site references, UTC interval and shortage. An approval requests review of an existing vacancy. It creates no additional capacity.

## Local validation

Run `php scripts/suites/handoffs/check.php C282 C442 C447`. The pinned in-memory schemas cover 44 invalid inputs or receiving cases, unknown fields and stale records. Installed app and recipient checks are separate.
