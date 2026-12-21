# Return and custody reviews

These private rules compare an existing record with an existing FL-236 departure. Each match requires an offboarding worker, an open departure, the exact asset tag and item code, the item version, the same unit and matching quantities. The rules leave the item, inventory, departure, fees and receipts untouched.

## Owner release

Provide `workerCode`, `assetTag`, `obligationCode` and the positive integer `obligationVersion`. The worker and asset codes must agree exactly in both systems. Confirm the person's identity with `confirmedWorker` and the physical mapping, units, quantity and outstanding balance with `confirmedCustody`. Both must be boolean `true`. The guest release separately requires owner authority, a supporting evidence reference, the destination installation, expiration and certification.

| Route | Source record and additional evidence | FL-236 receiver |
| --- | --- | --- |
| C088 | FL-054 `returns.id`. A single intact key checked out to an active agent, returned against the original loan and still in the cabinet. Include `receiptCode` and integer `receiptVersion`. | `receipts.id` for the sole recorded return of that Access Keys item. The receipt date must match the key return in the cabinet's configured time zone. |
| C285 | FL-233 `issues.id`. Require the employee and exact variant SKU. Subtract completed returns and size exchanges, checking both totals against the issue. | An outstanding Tools & PPE or Uniforms `items.id`. |
| C434 | FL-215 `accessories.id`. Require the actual worker, device, handover and accessory serial or SKU. Only still-issued items and outstanding missing quantities after return of the device qualify. | An outstanding Laptops & Devices or Mobile Phones `items.id`. |
| C444 | FL-235 `confirmations.id`. Require a started employee, completed hardware task, latest confirmation, matching completed assignment and physical tag. Supply the integer `taskVersion` and attest `confirmedPhysicalAsset` as boolean `true`. | One outstanding Laptops & Devices `items.id`. A desk or workspace confirmation cannot qualify. |

For outstanding items, recorded partial receipts reduce the local obligation. The resulting balance must equal the source balance and be positive. A claim binds the native source ID, or for C444 the starter and physical tag together. The owner checks supporting documents outside these apps. The rule cannot independently verify physical possession. The guest and host must keep matching fields, including worker codes and raw tags, private and scope references before display.

## Local validation

Run `php scripts/suites/handoffs/check.php C088 C285 C434 C444`. The pinned in-memory schemas cover 33 invalid input or receiving cases plus extra fields and stale records. The fixtures exercise a local-day rollover in Sydney, partial returns in both systems, unrelated workers, a void receipt, excess quantities and a desk confirmation. The suite installation and independent recipient tests run separately.
