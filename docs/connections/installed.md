# Installed connection workflows

The 21 December checkpoint covers all 450 designs. The [ledger](ledger.md) gives the exact operation, application pair and remaining checks. The [offline explorer](explorer.html) filters by installed workflow. A workflow can expose a narrower operation than the design. All grants start disabled.

| Installed workflow | Routes | Eligible subset | What the owner can verify locally |
| --- | ---: | ---: | --- |
| Lookup | 31 | 30 | Read one scoped reference or status in the receiving app. C041 is still limited to the project because FL-022 has no room key. |
| Review | 54 | 0 | Send and accept or reject a request. Review never performs a destination command. |
| Native | 14 | 14 | Revalidate an approved request and perform its single permitted action. |
| Return | 1 | 1 | Review recorded rebuild completion at the originating shift. |
| No installed workflow | 350 | 0 | Check the recorded reason before attempting a mapping. |

Of the 405 designs awaiting further work, 292 have installed pack evidence for a subset or a refusal and 113 have schema limitations. None of the 212 specialist wave designs is enabled. A successful refusal protects an application but does not constitute delivery.

## Try the workflows

Only use disposable apps on a test host with the [pilot gates](../workspace/mining.md) and required database tables in place. Both apps must be enrolled for the agreed owner and site. The wizard checks actual versions and backend fingerprints. Select the local record in each app, review the field preview, permissions and expiry and confirm that revision. A changed mapping, resource or permission needs a new review.

- For C053, select one record and send a previewed proposal. Check the [receiving view](survey-request.png), accept or reject it and inspect the decision at the source. The signed-in browser test exercises both installed app pages. The request picker catalogue contains 56 routes. Six of them also offer a separately authorised booking.
- C099 requires a confirmed passenger count and checks the selected sailing. It holds no seats. C314 requires whole units and confirmed room and product mappings. It places no order. [Service reminders](service-reminders.md) stay inside the live link.
- [Service and supply reviews](operations-wizard.md) compare an optional gardening service, the frozen portions and confirmed roll count on a current bakery order, or one physical cup return. The bakery and cup requests require separate checks against the selected product. They never post payments, stock or order changes.
- The [media guide](media.md) describes 12 additional request types. C254, C256, C261 and C428 require an approved time on the source due date. Print approvals do not provide a quantity and a recording request cannot infer its duration.
- [Hall sessions and AV preparation](hall-sessions.md) cover C102, C223, C333 and C239, C246, C250. The destination owner supplies local details. The guest text guard rejects unsupported titles before writing. After an interrupted response restore the existing receipt before attempting any new work.
- [Support tickets](tickets.md) cover C270, C271 and C300. [Equipment hire](hire.md) covers the private C004 reservation candidate. The [road request](road.md) requires the owner's chosen section, category, severity and chainage. See the [gate check](gate.md) for the complementary arrival lookup.
- C156 creates one assessment for a verified removed core. Only active fault codes configured by the receiving owner can be selected. C157 requires the matching original action, assessment receipt and actual recorded UTC completion. It never closes a safety action. Use the private FL-113 1.0.2 candidate.
- C161 and C162 require the paired mining builds. An issued 18 tonne dispatch reduces 100 tonnes to 82. Its authorised reversal returns the balance to 100. Check the [reconciliation guide](reconciliation.md) for interrupted delivery, original receipts and held work.

## Repeat the checks

Prepare the original test projects, the six mining builds and the private hire build using the [setup guide](README.md). Build the assessment candidate into a fresh private folder. No command here targets a running customer installation.

```powershell
python -B scripts/connections/stage-rebuild.py --projects E:/turnkey_apps/apps --staged .git/workspace/new-pilot/staged --out .git/workspace/private-rebuild
python -B scripts/connections/ledger.py --check --resume
python -B scripts/connections/ledger.test.py
php scripts/connections/workspace-manifests.php --check
python -B scripts/connections/recheck.py --all --run --projects .git/workspace/staged --pilot .git/workspace/new-pilot/staged --hire .git/workspace/private-hire/staged --rebuild .git/workspace/private-rebuild/staged
```

For C053, build the UI first. Set `FORMLOGIC_REQUEST_BROWSER=1` and `FORMLOGIC_REFERENCE_PROJECTS` to the absolute original test project directory. Run `python -B scripts/test-workspace.py --projects .git/workspace/new-pilot/staged --browser`. The fixture uses a temporary database and loopback server. Clear both variables after the run.

Keep the private variants out of public catalogues and customer installations. Deploying disabled host code does not confer consent or install a new guest version. The ordinary standalone archive operation must keep working before the connection tables exist. On a host with previous links, disabling reads must still suspend those links when an app is archived.
