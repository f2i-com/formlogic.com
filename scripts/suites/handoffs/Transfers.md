# Restricted transfer reviews

These candidates match a single real movement or transfer to a corresponding receiving record. The shared guest release binds the app pair, owner, expiry and an evidence reference. The owner must have the individual transfer or original sealing record and verify it before release. External registries and laboratory providers are outside these checks. The rules do not move animals, accept delivery, change custody or copy laboratory results.

## C145 horse arrival

Use a live FL-103 departure from an individual horse's recorded paddock. The supported history is exactly one arrival of one horse followed by one departure, with a departed herd and zero remaining head. The signed transfer identifies the keeper, horse, 15-digit chip, origin paddock, corresponding origin stall, destination stall and arrival move. Verify identity that day and explicitly limit the purpose to arrival review.

FL-136 must contain the same named keeper code and unique chip. The target is the first move of the active agreement, on the agreement start date, from the private paddock whose code matches the origin to the selected available stall within capacity. A herd balance alone cannot establish an identity. Multiple animals, a duplicate chip, subsequent moves or another active agreement are outside this scope.

Only animal, origin and destination references and the move date are eligible for review. The chip stays in source evidence and is compared by digest against the recipient's local record.

## C165 sealed sample

Use one dispatched FL-114 whole-core sample in a single-sample manifest. The logged interval must unambiguously classify its full extent as soil or sediment. Require the original seal record, container code, seal code, confirmed manifest, consignment number and actual sealing instant. The current dispatch record must have been updated no earlier than that instant.

FL-125 must have one live corresponding site, sample and unpreserved soil jar of up to 250 ml on the selected in-transit trip. Verify exact matrix, sample code, lab, courier, container and seal. Only the initial intact field-to-courier transfer qualifies. Its native creation must coincide with the jar's transition from collected to in transit. Changed or reused seals, additional transfers, receipt, missing flags, resolution activity or later revisions prevent the match.

Both manually recorded clock times must refer to UTC on the same day. Collection must precede or coincide with sealing, which must precede handover. The handover clock cannot supply the sealing time. Only dispatch, sample, container references and the original sealing instant are eligible for review.

## Reproduction

See the [example input objects](fixtures/Transfers.php). Run `php scripts/suites/handoffs/check.php C145 C165` against the pinned local catalogue. Both pairs passed 37 targeted negative cases, including 14 valid-source but mismatched receiver cases. The checker also tested unexpected fields, changed herd counts, duplicate chip identities, incompatible lithology and broken seals. These are isolated synthetic records on the actual guest schemas.
