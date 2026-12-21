# Internal pilot checklist

This is a planning sheet. It authorises no customer contact, production rollout or analytics activation. Keep identifiers, operational data and any approvals outside version control.

## Before a business participates

1. Confirm the authorised owner, site and installation IDs with the business. Agree which equipment register, work areas, product and physical stockpile are authoritative. Check whether an outbound holding pile is appropriate.
2. In a restored isolated copy run the [qualification](implementation.md) and [walkthrough](walkthrough.md). Check all custom fields and screens, read-only companion forms, staff roles, offline procedures and existing automations with their owner. Record any unknowns. Test a second business and a same-code machine at a different site.
3. Review backup completeness and recovery with a fresh epoch. Demonstrate archive, disconnect, held delivery and receipt replay. Resolve any manual movements before considering a transfer. Never give the receptionist inventory authority.
4. Obtain separate approval for each read-only mapping, each named proposal role and any write or delivery gate. Explain which copied records survive revocation. Verify that revoked users lose API access. Confirm a named supervisor for safety checks.
5. Stop if a balance differs, duplicate appears, an unauthorised field is visible, a period cannot be reconciled or a receipt cannot be verified. Preserve trace IDs in a restricted support record. Follow [rollback](mining.md).

Keep ten rows in the operator's restricted checklist. A dash means no assessment has been made.

| Slot | Ownership and scope | Read-only and privacy | Restore and replay | Write decision | Reconciled and signed off |
| --- | --- | --- | --- | --- | --- |
| 01 | — | — | — | — | — |
| 02 | — | — | — | — | — |
| 03 | — | — | — | — | — |
| 04 | — | — | — | — | — |
| 05 | — | — | — | — | — |
| 06 | — | — | — | — | — |
| 07 | — | — | — | — | — |
| 08 | — | — | — | — | — |
| 09 | — | — | — | — | — |
| 10 | — | — | — | — | — |

## Optional measurements

Counters ship disabled. A local build requires both `VITE_PILOT_METRICS=1` and the site's `PILOT_METRICS=1` before any count is stored. Respect browser Do Not Track, Global Privacy Control, demo exclusions and operator preferences. A POST accepts only one enumerated event. MySQL stores event name, UTC date and count. Client deduplication keys remain in browser memory. Do not join logs to identify visitors.

| Question | Numerator | Denominator |
| --- | --- | --- |
| Discovery interest | listing views | industry views |
| Preview reliability | successful sandbox-ready events | use a separate opt-in attempt count before quoting a start success rate |
| Task engagement | first sample interactions | ready previews |
| Installation | completed installations | started installations |
| Connection uptake | links enabled | completed installations eligible for a recipe, from the separately approved pilot checklist |
| Workflow use | first linked task | links enabled |

These are aggregate event volumes. Deduplication covers a single loaded page and key, including immediate retries. A reload or another device may count again. Direct listing visits, several links per installation and later-day completions can cross populations. Do not interpret the ratios as unique people, attributable sales or longitudinal conversion rates. Raw counters provide no business-level segmentation. Verify the checklist independently.
