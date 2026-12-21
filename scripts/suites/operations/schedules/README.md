# Scheduling and training qualification

Use cloned, guarded test hosts inside `.git/workspace`. Keep the approved site-14 sources, application archives and customer installations unchanged. The commands below create a separate candidate for a fresh review. They never publish packages or connect to live services.

## Runtime correction

The stock native PHP engine generated the same record ID in five independent requests. A second distinct FL-234 time entry and a second FL-240 team member failed with HTTP 500. An isolated diagnostic copy confirmed a duplicate member primary key. Replaying idempotency keys or adjusting the visit date did not fix separate requests.

`guest_php.py` builds only the PHP engine from ZIPP v0.0.50 at the source revision recorded in FormLogic's native runtime. The patch routes WebAssembly PHP `random_bytes` to the host Web Crypto provider through the locked Rust `getrandom` dependency. A missing provider raises an error. The build keeps the safe sandbox, 16 MiB stack and 256 MiB linear memory ceiling. It updates both PHP engine files and records their old and new digests in the isolated native provenance. The official release binaries and core JS engine are unchanged.

Build on a machine with the ZIPP repository, Rust 1.92.0 including the wasm32-unknown-unknown target, wasm-bindgen CLI 0.2.126, Node 24.19.0, Python 3.11, PHP 8.4 and the original combined test host. The optional `--offline` switch requires a populated Cargo cache. The second command builds a separate FL-169 candidate on top of this runtime.

```powershell
$tests = 'scripts/suites/operations/schedules'
python -B "$tests/guest_php.py" --host .git/workspace/ops22/final --out .git/workspace/php-fixed --zipp E:/repos/zipp.org --offline
python -B "$tests/course_candidate.py" --host .git/workspace/php-fixed --out .git/workspace/course-fixed
node "$tests/engine-check.mjs" .git/workspace/course-fixed
```

## Course candidate

The site-14 FL-169 guest completes its sessions and course, then certifies enrolled participants whose actual attendance meets the threshold. Its public registration flow retains the enrolled state. The C220 adapter accepted only a registration marked completed. With real API-created records, the owner could select an issued certificate but preview failed.

`course_candidate.py` builds FL-169 1.0.3 and the matching host rule. Both accept enrolled or completed registrations only if certified. All existing checks for completed sessions, completed course, threshold, registration, live certificate, dates, withdrawal, reviewed requirement and separate reviewer remain in force. This keeps existing 1.0.2 records eligible without rewriting them. No schema changes are needed. The change includes the FL-169 guest manifest, install metadata, compatibility hashes, package pins, C220 handoff version, C401 lookup compatibility, a matching generated UI version hint and recompiled route manifest.

| Input or result | SHA-256 |
| --- | --- |
| Approved starting package pins | `36206798c08a661f4bc64b52864570b67ea5be55abc47bdaa86c3827e29e7794` |
| Separate course candidate pins | `3149ab46aec71c4ffb2f6104011c28aa394482702436cc7206d9e8d66b45285a` |
| FL-169 1.0.3 archive | `2625e32c753ad1e14013b47cd4ea20e1667e3e91e312b1cfb6813827aa9765dc` |
| FL-169 guest backend | `8cda6ea65f1d788bdfd71dc9fe3a7964045dd6e620179a8392b2dcc5db29da20` |
| PHP engine on Windows | `736dc83d641226fbeb329ba29e634a02e777d108fd491fd16a744f8fda4cc787` |
| PHP glue on Windows | `7fef00fbea2e95e4359832ec7fd2c940080e2084c2305e1f056aef72ca8d42b3` |

The approved release overlay and guard still require the site-14 pins. Treat the separate candidate as a pending release dependency. Requalify the candidate on the supported deployment platforms, review the updated SoftN/ZIPP provenance and release the engine through the authorised dependency channel. Build the frontend with the generated hint from the candidate, rerun browser and package checks and review the resulting release before adoption. Existing installed copies need an explicit compatible app upgrade with customer records backed up and validated, followed by fresh reviewed connection consent. Reverting the candidate means restoring the previous binary pair, provenance, application archive and corresponding versioned backend and UI together. Keep customer writes and the existing installation intact.
