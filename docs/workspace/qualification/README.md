# SoftN qualification, 21 December 2026

The expected slug sets come from the reviewed local catalogue snapshot and the bundled projects. They are versioned evidence for this checkout. Another installation may have a different inventory. The checker compares origins separately and rejects duplicates, unexpected slugs, missing required files and profile drift.

| Population | Structure | Business fixture | Three install modes and cleanup |
| --- | --- | --- | --- |
| [Development projects](source/matrix.md) | 252 passed | 252 PHP acceptance suites passed | 252 passed |
| Bundled projects | 29 passed | [29 separate lifecycle fixtures](../bundled.json) | 29 passed |
| [Read-only staged catalogue including bundled](staged/matrix.md) | 281 passed | skipped | skipped |
| Rebuilt 1.0.1 mining candidates | 6 compiled and checked | 6 domain suites plus [cross-app tests](../mining.md) | tested independently on the pilot paths, outside the baseline |

The staged tree has a different archive digest from the editable tree. A source result is never credited to a staged archive. The matrices include SHA-256 archive and install hashes, version, mode, profile, category, operation, duration, outcome and evidence. Durations for external MySQL installations are per batch, including shared setup, and must not be summed as per-app timings. [Source JSON](source/matrix.json) · [Staged JSON](staged/matrix.json) · [Domain case index](../domain-fixtures.csv).

No slug additions, omissions or duplicates were found. The difference between 250 numbered profiles and 252 development projects is exactly **dog-walking** and **food-orders**, which have separate definitions. Eight previous manifests lack an ID. The checker recognises only the recorded exceptions in [expected.json](../expected.json). The installer requires matching source metadata and accepts only its own synthetic runtime ID.

## Reproduce

After new app versions follow [moving the pins](../../suites/MOVING-PINS.md). It repeats these checks and replaces `source`, `staged` and `bundled.json`. The table and the history above it are those of December 2026.

Use a trusted offline checkout, PHP with SQLite and ZIP, Python 3.10+, MySQL 8.4 and the existing local project test tools. Do not execute external code from an unreviewed folder. Choose fresh report directories. The staged command only reads metadata, manifests, archive entries and previews and never executes guest code.

```sh
node scripts/catalogue-inventory.mjs
python scripts/qualify-softn.py --out .git/workspace/ci
python scripts/qualify-softn.py --staged catalogue/apps --out .git/workspace/published-audit
python scripts/qualify-softn.py --projects .git/workspace/projects --out .git/workspace/source-check --domain --imports --workers 3 --bundled docs/workspace/bundled.json
```

Run the [bundled checks](../sandbox.md) again after any source change before using their evidence. Without a project root the CI command verifies only bundled packs and marks all expected external names unavailable. With an explicit root any missing external project fails. Use `--require-external` to enforce this even when the root argument might be omitted. The CI workflow runs the offline check without contacting the published site.

The six connected pilots and FL-243 are first, followed by stable project order in batches of ten. Pass `--shard 0` through `--shard 25` for one development batch. Use one output folder per process. `--resume` reuses a matching revision and rechecks domain fixture hashes. `--resume --imports --pending-batches` groups outstanding installations in new batches of ten. `--evidence PATH/TO/matrix.json` merges an earlier result for the same revision. Supply inputs oldest first. Passed imports are checked against each original result and digest. Never trust reports supplied by an unknown party.

The [redacted retry history](retries.json) preserves all 23 initial failures, including a target variable overwritten during installation, MySQL deadlocks and rejection of the legacy runtime IDs. The original deadlocks supplied no engine traces. The installer now avoids a separately reproduced permission gap lock. The final result covers 843 successful mode installs and corresponding uninstalls. It combines successful batches and focused reruns across fixes. It does not certify every business workflow, permission, runner or live upgrade on the final tree.

The [private pilot matrix](pilot/matrix.md) is the record of the six rebuilt 1.0.1 projects of December 2026, which are part of the reviewed release since January 2027. Rebuild with `python scripts/stage-mining.py --projects E:/turnkey_apps/apps --out .git/workspace/fresh-pilot`. The command writes a new qualification folder under the requested private output. Compare the resulting archive digests before reusing evidence. The [external storage checks](../domain-fixtures.md) and [bundled results](../bundled.json) exercise business records and CSV separately.

The inventory and browser screenshot files are separate. Passing archive inspection does not guarantee the app rendered. A link test requires a matching approved project and an isolated test database.
