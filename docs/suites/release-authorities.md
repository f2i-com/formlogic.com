# Five owner evidence forms

The unified local candidate supports five owner actions in the source apps. Each records a decision about a specific version of an existing record. Creating evidence alone does not activate a connection. The owner must still review the proposed fields, choose the exact destination and a second authorised member, approve the preview and send the proposal. The receiver can acknowledge or decline. Neither outcome changes a warehouse order, field observation, print job or project milestone.

The examples below refer to synthetic data. The signatory is responsible for checking the underlying instruction, receipt, licence, proof or contract. A reference code and a ticked box cannot independently verify the document.

| Route | Select in the source | Supply and confirm | Match in the destination |
| --- | --- | --- | --- |
| C075 · FL-045 → FL-098 | A single reserved load whose item, job, vehicle, van, stock and rack capacity still qualify | A dispatch route reference and confirmation of the panes, item and service day. The later review also needs an open-period check. | An untouched open order line for that route, SKU, date and exact quantity in panes |
| C176 · FL-125 → FL-129 | A sample from a complete recorded receipt with every container accounted for | The plot code, measured UTC receipt instant, local offset in minutes and confirmation against the original receipt | A recorded observation for a completed visit to that active plot, on the local receipt date, with an active cohort |
| C253 · FL-202 → FL-201 | An approved extra selection in a locked or delivered gallery with no outstanding extras | Explicit permission for the selected image, licence period and 1–10,000 A4 prints | A draft job for the active client, with no proofs, the same print count, 210 × 297 mm and delivery covered for the full day |
| C260 · FL-208 → FL-201 | A delivered manuscript with a current proofread approval and independently supplied file checksum for each chapter | Distinct edition, proof and approval references, UTC approval time, 1–1,000,000 copies, and separate manifest, edition, proof, quantity and privacy confirmations | A draft job for an active client, with no proofs, the exact copy count and delivery covered for the full day |
| C281 · FL-229 → FL-224 | A reviewed external requirement in the latest submitted pack | Separate award and signed agreement references, UTC award and signing times, a future delivery date and all three explicit confirmations | A planned external milestone in an active project, with the same contractual date inside the project period |

## Scope and validity

- The owner supplies an evidence reference and a future expiry up to seven days away. References start with an ASCII letter or digit and allow letters, digits, dots, underscores, hyphens and slashes, up to 64 characters. Dispatch route codes omit dots and slashes. Plot codes use uppercase letters, digits, underscores and hyphens only, up to 32 characters.
- Times use `YYYY-MM-DDTHH:mm:ssZ` and cannot be in the future. Calendar dates use `YYYY-MM-DD`. Receipt offsets range from −720 through +840 minutes. The adjusted receipt date must equal the source receipt date. Manuscript approval cannot precede final delivery. Tender submission must precede or coincide with award, and award with signature.
- C176, C253 and C260 store the expiry on the source record. The connection must expire no later. For both print routes the proposed delivery date must be today or later and strictly before the UTC expiry date.
- C075 and C281 have no guest expiry field. When the owner records a decision through setup, the combined host limits review to the exact guest release, version, owner, destination and setup deadline. It rejects a later link expiry at preview or activation. It also rechecks the journal on existing links, including while a withdrawal is in progress. A decision made directly in the source app without a journal entry retains the usual link expiry and native evidence checks. C075 stores the dispatch reference in the guest and keeps the review evidence reference separate.
- Source withdrawal uses the exact persisted record and version. C075 withdraws the latest assignment on its load. C176 and C253 use the owner’s evidence reference to identify the withdrawn decision. Preserve the source key for withdrawal even if the record is no longer eligible to issue. Expired or stale evidence can still require explicit withdrawal before replacement.
- The current candidate requires `SUITES_OWNER_SETUP`, `SUITES_RELEASE_REVIEW`, `SUITES_REVIEW_INBOX`, `SUITES_PRIVATE_LOOKUPS`, `SUITES_EXTRA_LOOKUPS` and `SUITES_DELIVERY` for the full review path, together with the standard suite and workspace permissions. The test runner enables these only in an isolated test process. Public packs and existing customer data are unchanged.

## Service boundary

`FormLogic\Services\SuiteSetup\AuthorityForms` version 1 supplies up to 100 eligible source choices and a typed description per source. Only send the display labels, summary and required field specifications to the owner. Retain the endpoint, internal bindings, version snapshots and validity bounds on the server. In particular, the complete C176 receipt manifest is reconstructed from the guest. Owners never type or alter a container list. No manuscript contents, contract documents, contact fields or laboratory results are part of the proposal.

The host checks ownership, site, installed package pins, route, gates and current revision before using the source database. Recompute the description on submission and compare it to the owner’s reviewed snapshot. Pass its fields, typed answers, evidence reference and expiry to `body()`. Use the trusted native service with an idempotency key. A release ID from `result()` is an acknowledgement only. Re-read `suite_active_authorities` for the exact app, owner, release and version. Use the existing suite wizard for distinct reviewer consent and delivery. Use `withdrawal()` to build the guest request only after separate owner confirmation.

## Reproduce locally

Use PHP with SQLite and ZIP, the backend dependencies, the FormLogic native guest runtime, Python and a local MySQL distribution via `MYSQL_HOME`. Start from the approved public catalogue and the independent [legacy candidate catalogue](candidates.md). Use fresh output paths under `.git/workspace`.

```powershell
python -B scripts/suites/authorities/stage.py --catalogue .git/workspace/live7/catalogue --out .git/workspace/owner-guest-v3 --guest-only
python -B scripts/suites/release/build.py --catalogue .git/workspace/live7/catalogue --legacy .git/workspace/suite-combined-local/catalogue --out .git/workspace/owner-combined
php scripts/suites/release/authority-native.php --stage .git/workspace/owner-guest-v3 --candidate .git/workspace/owner-combined
python -B scripts/suites/release/authority-wizard.py --stage .git/workspace/owner-guest-v3 --candidate .git/workspace/owner-combined
python -B scripts/suites/release/qualify.py --stage .git/workspace/owner-guest-v3 --host .git/workspace/owner-combined --out .git/workspace/owner-qualification --only C075 --only C176 --only C253 --only C260 --only C281
```

The original v3 stage supplies synthetic prerequisites through the pinned source applications. Only business records are carried across. The installed test source starts with no authority. FL-125 uses schema 4 in the combined build so its receipt and handoff migrations coexist. FL-208 restores its circular delivery and pass references within a single transaction while keeping the guest triggers enabled. The wizard test creates the setup journal from `002_setup.sql` on its disposable database. It also simulates journal drift after a real reviewer decision to check restrictions on existing links.

The native run checks typed answers, explicit confirmation, owner issue, staff rejection, exact replay, active scope and withdrawal. The wizard run installs both guests and exercises both receiver decisions through the suite planner, worker, review and inbox services. It checks masked references, consent, stale versions, suspended or unrelated users, retries, changed grant revisions and target drift.

The final qualification uses the owner setup controller, then opens the existing wizard for the same installation and reviewer. The helper in `authority-chain.php` checks the advertised setup and release consent fields, rejects a link that exceeds the deadline, previews the permitted data, enables the connection, sends the proposal, records a separate member’s acknowledgement and verifies that withdrawing the source decision stops subsequent reads. Require one `Authority chain proof` and one `Owner setup proof` for each route. These are service tests with disposable data. They do not exercise browser controls or establish production readiness.
