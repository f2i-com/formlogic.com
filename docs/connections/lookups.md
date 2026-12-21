# Recipient lookups

`ScopedLookupReader` checks the official design, active grants, agreed field set, both installation identities and backend revisions. It performs one read-only snapshot per guest. The receiver alone can request the view. Each successful response contains scoped source values and a digest that can detect changes on a subsequent read. There is no guest command. Cross-database reads do not create a transaction across both guests.

The trusted host must resolve the record binding, recipient, single-site scope, current local business date, 32-byte or stronger secret, and all private aliases and release decisions. The reader has no public controller or wizard registration. Never take this context from guest or request data. A live deployment would also need a reviewed source for the owner calendar approval on C167, C305 and C413. Those applications provide dates without sufficient clocks. The fixture supplies an explicit decision bound to both installations, both versions, site, mapping revision, zone and expiry. Ambiguous local clocks fail closed.

The per-route evidence in [lookups.json](lookups.json) describes 13 positive paired projections and one refusal-only pair. C121 withholds opening time. C386 releases only an alias and uses the exact serial privately to match an existing asset. C442 cannot release a role or skill from a free-text staffing title. Its test boots and seeds both applications, then expects refusal, even with the scoped grants.

Run against the reviewed disposable projects from the repository root.

```powershell
$env:FORMLOGIC_SPECIALIST_PROJECTS='1'
python scripts/test-workspace.py --projects .git/workspace/staged tests/Integration/ScopedLookupTest.php
```

The suite verifies installed archive hashes, uses synthetic records and compares all receiver table contents before and after each scenario. The owner decisions, dates, aliases and approvals are test inputs. It does not exercise customer accounts, a live host route or a browser.
