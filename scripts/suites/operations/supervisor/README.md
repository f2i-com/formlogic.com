# S12 critical fault closure trial

**Record of an experiment of December 2026.** It builds on the packages of that time (`site-14`) and does not run against the present release, which has FL-111 in a newer version. Port the decision to the present FL-111 before continuing with it.

The reviewed FL-111 1.0.1 package accepts ordinary action resolution and does not establish independent supervisor authority. A role display name or a guest-supplied actor cannot prove that authority. The separate FL-111 1.0.2 schema 3 trial exercises the hosted decision against the real guest. It is excluded from all active suite catalogues. No site-14 installation or operational count should use this result.

## Reproduce

Start at the repository root with a guarded combined test host on the remapped PHP engine, project test dependencies and a disposable local MySQL server configured for scripts/test-workspace.py. Use an unused sibling output path. The builder checks the input pins, original archive and backend, runtime and rebuilt trial archive. It writes a separate controller and package to that output only.

```powershell
$tests = (Resolve-Path scripts/suites/operations/supervisor).Path
$env:FORMLOGIC_SPECIALIST_PROJECTS = '1'
python -B "$tests/candidate.py" --host .git/workspace/ops22/rc --out .git/workspace/supervisor-trial
if ($LASTEXITCODE) { throw 'Trial build failed' }
Push-Location .git/workspace/supervisor-trial
try {
    python -B scripts/test-workspace.py --projects catalogue "$tests/SupervisorTest.php" -- --fail-on-skipped --fail-on-warning --log-junit results.xml
    if ($LASTEXITCODE) { throw 'Trial validation failed' }
} finally { Pop-Location }
```

## Authority and recovery

The trial uses POST `/api/supervision/{actionId}` on the member-only hosted project. The admitted FormLogic account and current app membership establish authority. The guest reads the host binding from the server context. Client-supplied assertions of account, role or ownership have no authority.

1. The owner checks the supervisor's qualification and independence outside the app. The owner uses `grant` with reviewerId, version, confirmIndependent set to true and a unique evidenceRef. The selected active member must have app-wide viewing and editing rights. The owner, recorded creator and tracked owner accounts cannot act as supervisor.
2. The nominated member uses `preview`, checks the fault and performs the required physical verification. The member explicitly submits `resolve` with grantId, version, the returned confirm value, verified set to true and resolutionNotes. A single guest transaction records the decision, status, shift, history and audit. A matching retry returns the same receipt during the grant window.
3. The owner uses `status` to recover a pending grant and `revoke` with grantId and confirmRevoke set to true to withdraw it. Revoke a stale or expired grant before nominating again with new evidence. Grants last 15 minutes. Changes to the reviewed snapshot require another preview or a fresh grant if the action version changed.

## Evidence and remaining gates

The isolated Linux PHP 8.3.6 and PHPUnit 10.5.63 run passed 2 tests and 122 assertions. The fixture uses synthetic authenticated request attributes at the native controller and real guest storage. It covers shift carry, owner and member denials, shortcut prevention, changes to membership and permissions, stale review, revocation, one audited resolution, replay, reopening, ordinary resolution and populated 1.0.1 migration. Each build emits supervisor-trial.json. This is controller and package evidence only.

Keep this trial out of production. Pre-upgrade actions lack a trustworthy full assignment history. Their critical resolution is held pending a reviewed reconciliation procedure. Standalone and offline users also cannot complete this hosted decision. Free-text assignments cannot prove identity and the owner must verify the qualification behind the evidence reference. Before release, agree site eligibility rules, bind assignments to verified people, define permission-change invalidation including restoration during a grant and address concurrent host membership changes during guest requests. Verify expiry with a controlled clock, add an authenticated desktop and mobile review flow, exercise rollback with active grants, approve new package and catalogue pins and requalify all dependent mappings and suite paths.
