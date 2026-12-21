# Private SoftN authority trials

Five designs need evidence the public guest schemas cannot supply. Each candidate adds one versioned owner action to the source app in a **disposable build**. The stock receiver keeps its original release and approval rules. The FormLogic test host compiles these bindings only for the private CLI test. The standard site, public wizard, catalogues and existing installations cannot use these versions.

| Design | Private source and unchanged receiver | What the installed review verifies |
|---|---|---|
| C075 | [FL-045 van assignment](../../scripts/suites/authorities/FL-045/README.md) → FL-098 | The signed-in owner supplies a separate route reference for a reserved load. Match the route to the order's external reference, the exact SKU, due date and outstanding pane count. No pick, delivery or inventory change. |
| C176 | [FL-125 sample receipt](../../scripts/suites/authorities/FL-125/README.md) → FL-129 | Check a complete receipt against the recorded sample and container manifest. Require an explicit instant and offset and compare the plot and local day with a completed visit and existing observation. Only scoped references and the receipt instant can cross. No lab data. |
| C253 | [FL-202 print release](../../scripts/suites/authorities/FL-202/README.md) → FL-201 | The owner must record usage rights for one approved selection. This trial covers A4 prints only. Match the unexpired release to an existing draft with the same dimensions, quantity and unit. Delivery must fit entirely within the licence period. |
| C260 | [FL-208 proof run](../../scripts/suites/authorities/FL-208/README.md) → FL-201 | Require a completed manuscript, final manifest and separate authorisation of the edition, proof and quantity. Match an existing draft with the same number of copies. |
| C281 | [FL-229 awarded obligation](../../scripts/suites/authorities/FL-229/README.md) → FL-224 | The owner supplies evidence of the award and contractual date for a submitted tender and approved requirement. Match an external planned milestone on the same approved date within the active project. Bid preparation dates stay local. |

The owner is responsible for verifying external evidence. The software verifies the actor, installation, revisions, required evidence and relationships in the installed records. It cannot authenticate a real-world award, licence, instrument reading or signature by reading a reference string. No approval is inferred from a date, document name or transaction status. A decision accepts or declines a review for follow-up. It does not book, post, print, dispatch or edit the recipient's business record.

## Reproduce

Use PHP 8.4, Composer dependencies, Python, local MySQL and the reviewed stage from [the public catalogue checks](../demo-workflows/README.md). From the repository root, choose a fresh output location inside `.git/workspace`.

```powershell
$run = Join-Path .git/workspace ('authority-' + [guid]::NewGuid())
python -B scripts/suites/authorities/stage.py --catalogue .git/workspace/live7/catalogue --out $run --record
python -B scripts/suites/authorities/stage.py --check
```

Use `--only 045`, `--only 125`, `--only 202`, `--only 208` or `--only 229` in place of `--record` for a focused check. Add `--guest-only` to test the migration and PHP guest handlers alone. Only a full passing matrix can replace the [recorded evidence](authority-trials.json). Use a fresh directory each time.

1. [The builder](../../scripts/suites/authorities/stage.py) checks the original archive and backend against the project schema inventory and applies an additive SQLite v3 migration to a copy of each v2 source. Each private archive has version 1.0.1. No original package or release pin is edited.
2. Guest acceptance uses local PHP and disposable SQLite. The CLI-only host has a private package manifest and verified backend digests. It registers [a small set of extra checks](../../scripts/suites/authorities/AcceptedAuthority.php) in a private copy of the release review family. It has no web front controller, production configuration or worker.
3. [The installed tests](../../scripts/suites/authorities/SuiteAuthorityTest.php) import the guests into FormLogic. The host boots each app. A trusted **test** owner calls the PHP guest handlers against the installed database in a local subprocess. The receiver uses synthetic rows. The suite planner reuses the actual pair. A different account reviews the proposal under a separate grant. Each pair exercises approval and decline, replay, invalid tokens, revoked access and a changed destination. Public versions are tested separately for refusal with all gates on.

## Still required before release

The private path uses PHP fixtures for the owner action. It has no customer-facing release editor and no supported production registration. Qualify the native guest interface and the hosted runtime, migrate populated installations through the product upgrade path, review external evidence and business permissions and verify the final release pins before offering these workflows to users. Never install the generated host or copy its pins to a public catalogue.
