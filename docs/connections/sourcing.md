# Sourcing proposals for FL-249

[Sourcing evidence](sourcing.json) covers 17 source pairs. `SourcingReader` reads a proposed quantity and checks it against one active, non-internal destination item. `PrivateSourcing` narrows the six private routes. Both run through the shared reviewed-package, policy and type checks. They have no HTTP registration, wizard action, supplier contact or posting authority. Every returned card carries `command = null`.

## Approval boundary

Only a trusted FormLogic host may construct the context. Approval fixtures demonstrate the required shape. A deployment needs a durable, authorised decision and current revocation check before each call. Do not pass user-submitted JSON as a context.

* Verify both installation identities, project and pack versions, owner-approved business and site, ledger grant, exact item and unit, open period, duplicate check, grant expiry and single-site scope.
* Bind the approval to the route, installations, business, site, primary record and version, exact unit, current target item and version, explicit positive whole-unit quantity, approval revision, outside purchase review and any required supporting record. A recommendation, eligible count or local default alone is insufficient.
* Require an active decision. Block if a draft or unresolved basket line, issued order or acknowledged order covers the same destination item. Reassess after actual receipt or cancellation. Preserve the previous order and all historical prices.
* Require the review actor to supply the preceding digest. Recompute current demand and all visible fields. Any changed quantity, source, allocation, seal, unit, mapping, approval or alias rejects the review.
* A future basket action requires a fresh supply recheck and a native transaction with a unique receipt. Any posted correction must retain its original approval and quantity in a separate compensating entry.

## Scope and units

Source quantities are exact decimal strings with an explicit unit. FL-249 orders whole units. The reader refuses fractional metres and checks litre tenths against the local threshold without floating-point arithmetic. Approved sheets, components and individual copies are compared in their native counting units. The selected unit must match the local item exactly. A forecast ingredient calculation is in grams and stays tied to a particular shift, pitch and recipe row.

Private grants require an active, justified, expiring purpose, field preview, restricted audit, separate release and review actors, and explicit aggregate release. Item, box, kit, product and variant references use revocable aliases bound to the purpose and both installations. Belts and school backorders require an approved minimum group size. The tests exercise a three-person group and a higher release threshold. No wearer, student, guardian, patient or worker details appear on a card.

## Isolated tests

From the repository root, using staged copies of the reviewed source packages, run

```powershell
$env:FORMLOGIC_SPECIALIST_PROJECTS='1'
python scripts/test-workspace.py --projects .git/workspace/staged tests/Integration/SourcingRoutesTest.php
```

The isolated run passed all 17 tests with 672 assertions. Each case installs and bootstraps a real source package and FL-249 in a disposable host. Synthetic records exercise proposal and reviewer reads, replay, cross-business and cross-site rejection, stale mappings, missing approvals, duplicate baskets and supplier orders, and a domain-specific change. Tests also verify that no second line was inserted. Source records, approvals and ledger state in these tests are synthetic.
