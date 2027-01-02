# Native schema evidence

The [index](index.json) covers exactly FL-001 through FL-250. No actual customer installation or role assignment is inferred from it.

The probe booted all 250 original package backends, verified 2,868 persisted tables including system tables, and inspected 12,618 registered HTTP method and path pairs. It invoked the health endpoint only. It did not invoke every listed action or grant permission to use any of them.

## How to use a row

Read `apps["FL-111"]` for a summary and follow its repository-relative evidence path for details. Each detail provides the original business rule and table hints, deployed archive candidate and backend hashes, schema version, column types, primary keys, nonpartial unique column indexes, declared foreign-key columns, and simple SQL `CHECK … IN` vocabularies. Each operation points to its callable's file and line within the package. An empty vocabulary leaves domain-state validation to the repository or controller. Install role names are template metadata. Always validate the actual owner's membership and field permissions inside the host.

The probe compared every brief table list and business rule to the design by code. Six original table names have no exact match. FL-170 lacks `components`, FL-172 lacks `scores`, FL-178 lacks `games`, `players` and `results`, and FL-181 lacks `terms`. These affect C221, C232, C310, C410, C411 and C414. Verify the intended meaning independently before considering alternate tables. No aliases were inferred. Eight legacy manifests omit their ID. They have an exact pack and profile identity but still require separate runtime identity review.

## Reproduce

From the FormLogic repository root on a development machine with Python 3.10+, PHP 8.2+ and PDO SQLite, use explicitly reviewed source folders and a private staging copy. [Moving the pins](../../suites/MOVING-PINS.md) says how the source folder is laid out.

```powershell
python scripts/connections/probe-schemas.py --projects .git/workspace/projects --briefs E:/turnkey_apps/FormLogic-250/briefs/catalogue.json --staged catalogue/apps
python scripts/connections/probe-schemas.test.py
```

The command checks the [source and staged fingerprints](../../workspace/qualification/README.md), requires exact correspondence between archived files and editable bytes, and compares the private staging backend and database definitions. It uses the SHA-256 of sorted compact JSON mapping every archived source path to its SHA-256 as the source revision. The backend fingerprint follows the host's sorted JSON convention. The script runs a temporary backend copy in a local PHP process with restricted filesystem and network functions, then opens the resulting SQLite database read-only from Python. Use trusted checkouts only. The process restrictions do not make this a sandbox for untrusted code. A changed digest or missing pack blocks the row and returns a nonzero exit. Requalify a changed package before updating evidence.

Index rows are authoritative only for the digests shown. Ignore an older detail file if the current row has no evidence link. The staged check requires its argument. A successful probe qualifies the schema observation only.
