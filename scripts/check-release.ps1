# One local release bar for the FormLogic repo (audit XR-01).
#
# Runs every gate a release must pass, in order, propagating the first failure.
# Cheap gates always run; expensive/hardware-adjacent gates are opt-in flags so
# they can never silently self-skip — you either asked for them or you can see
# in the output that they did not run.
#
#   powershell -File scripts/check-release.ps1                 # standard gates
#   powershell -File scripts/check-release.ps1 -Playwright     # + E2E projects
#   powershell -File scripts/check-release.ps1 -NativeRuntime  # + native-runtime clippy/check/build
#   powershell -File scripts/check-release.ps1 -DistSmoke      # + package + boot the zip (FL-30)
#   powershell -File scripts/check-release.ps1 -Fmt            # + cargo fmt --check, both Rust roots (FL-31)
#   powershell -File scripts/check-release.ps1 -RustAudit      # + audit native runtime, backup plugin and sandbox host
#   powershell -File scripts/check-release.ps1 -Msrv           # + compile with the native runtime's minimum Rust version (FL-31)
#   powershell -File scripts/check-release.ps1 -Android        # + native-runtime Android target check (FL-31)
#
# Requires: PHP + composer deps installed (backend/vendor), Node deps
# (ui/node_modules), the Rust toolchain for -NativeRuntime, and a
# reachable test MySQL for phpunit (suites self-skip without one — that is a
# TEST-environment miss, and this script fails loudly when phpunit reports
# skipped-only runs).

param(
    [switch]$Playwright,
    [switch]$NativeRuntime,
    [switch]$DistSmoke,
    [switch]$Fmt,
    [switch]$RustAudit,
    [switch]$Msrv,
    [switch]$Android
)

$ErrorActionPreference = 'Stop'
$repo = Split-Path -Parent $PSScriptRoot
$failed = $false

function Invoke-Gate {
    param([string]$Name, [string]$WorkDir, [scriptblock]$Body)
    Write-Host "`n=== $Name ===" -ForegroundColor Cyan
    Push-Location $WorkDir
    try {
        $global:LASTEXITCODE = 0
        & $Body
        if ($LASTEXITCODE -ne 0) { throw "$Name exited $LASTEXITCODE" }
        Write-Host "=== $Name OK ===" -ForegroundColor Green
    } catch {
        Write-Host "=== $Name FAILED: $_ ===" -ForegroundColor Red
        $script:failed = $true
    } finally {
        Pop-Location
    }
}

# ── Backend ──
# --fail-on-skipped: the sandbox suites (SandboxScriptModeTest, ScriptStoreOptOutTest,
# FormLogicExpressionParityTest) skip themselves when the launcher is unavailable. On
# a developer box that is a courtesy; on the release bar it is the ONE signal that
# the runtime is missing (scripts/build-runtime.sh all builds it) or not executable,
# and a skip must read as red.
Invoke-Gate 'backend: phpunit (skips are failures here)' (Join-Path $repo 'formlogic/backend') {
    & vendor/bin/phpunit --fail-on-skipped
}
Invoke-Gate 'backend: phpstan' (Join-Path $repo 'formlogic/backend') {
    & vendor/bin/phpstan analyse --memory-limit=1G
}

# ── UI ──
Invoke-Gate 'ui: vitest' (Join-Path $repo 'formlogic/ui') {
    npx vitest run
}
Invoke-Gate 'ui: eslint' (Join-Path $repo 'formlogic/ui') {
    npx eslint .
}
Invoke-Gate 'ui: typecheck tests (audit FL-28)' (Join-Path $repo 'formlogic/ui') {
    npm run typecheck:test
}
Invoke-Gate 'ui: pack screens' (Join-Path $repo 'formlogic/ui') {
    node scripts/check-pack-screens.mjs
}
Invoke-Gate 'ui: security invariants' (Join-Path $repo 'formlogic/ui') {
    node scripts/check-security-invariants.mjs
}
Invoke-Gate 'ui: build (tsc -b + vite)' (Join-Path $repo 'formlogic/ui') {
    npm run build
}

# ── Cross-repo contract digest (audit FL-34) — cheap, always on; fails loudly
# when the aokie checkout is missing (set AOKIE_REPO to point at it) ──
Invoke-Gate 'contracts: cross-repo digest (FL-34)' $repo {
    node scripts/check-contracts.mjs
}

# ── Cross-runtime expression parity. Compares the artifacts the backend and
# browser parity suites wrote in the gates above. Without it, the 13
# engine-defined corpus cases are recorded and never checked. ──
Invoke-Gate 'contracts: expression parity across runtimes' $repo {
    node scripts/check-expression-parity.mjs
}

# ── Native runtime — opt-in ──
if ($NativeRuntime) {
    Invoke-Gate 'native-runtime: cargo clippy (audit FL-31)' (Join-Path $repo 'formlogic/native-runtime/src-tauri') {
        cargo clippy
    }
    Invoke-Gate 'native-runtime: cargo check' (Join-Path $repo 'formlogic/native-runtime/src-tauri') {
        cargo check
    }
    Invoke-Gate 'native-runtime: frontend build' (Join-Path $repo 'formlogic/native-runtime') {
        npm run build
    }
} else {
    Write-Host "(skipped: native-runtime — pass -NativeRuntime to include)" -ForegroundColor Yellow
}

# ── Rust hygiene gates (audit FL-31) — opt-in, each fails loudly when its
# tool/toolchain is missing rather than self-skipping ──
if ($Fmt) {
    Invoke-Gate 'native-runtime: cargo fmt --check' (Join-Path $repo 'formlogic/native-runtime/src-tauri') {
        cargo fmt --check
    }
    Invoke-Gate 'oaiy-plugin: cargo fmt --check' (Join-Path $repo 'formlogic/oaiy-plugin') {
        cargo fmt --check
    }
    Invoke-Gate 'sandbox host: cargo fmt --check' (Join-Path $repo 'formlogic/runtime/host') {
        cargo fmt --check
    }
    Invoke-Gate 'sandbox guest: cargo fmt --check' (Join-Path $repo 'formlogic/runtime/guest') {
        cargo fmt --check
    }
} else {
    Write-Host "(skipped: cargo fmt --check — pass -Fmt to include; NOTE the tree carries pre-audit fmt drift)" -ForegroundColor Yellow
}
if ($RustAudit) {
    Invoke-Gate 'native-runtime: cargo audit (RustSec)' (Join-Path $repo 'formlogic/native-runtime/src-tauri') {
        cargo audit
    }
    Invoke-Gate 'oaiy-plugin: cargo audit (RustSec)' (Join-Path $repo 'formlogic/oaiy-plugin') {
        cargo audit
    }
    Invoke-Gate 'sandbox host: cargo audit (RustSec)' (Join-Path $repo 'formlogic/runtime/host') {
        cargo audit
    }
} else {
    Write-Host "(skipped: cargo audit — pass -RustAudit to include; requires cargo-audit installed)" -ForegroundColor Yellow
}
if ($Msrv) {
    # Check the minimum declared in Cargo.toml, even if the developer uses a newer toolchain.
    Invoke-Gate 'native-runtime: MSRV check' (Join-Path $repo 'formlogic/native-runtime/src-tauri') {
        $manifest = Get-Content -LiteralPath Cargo.toml -Raw
        if ($manifest -notmatch '(?m)^rust-version\s*=\s*"(\d+\.\d+(?:\.\d+)?)"') {
            throw 'Missing native-runtime rust-version in Cargo.toml'
        }
        $minimum = $Matches[1]
        if ($minimum.Split('.').Count -eq 2) { $minimum += '.0' }
        cargo "+$minimum" check --locked
    }
} else {
    Write-Host "(skipped: MSRV compile — pass -Msrv to include)" -ForegroundColor Yellow
}
if ($Android) {
    Invoke-Gate 'native-runtime: Android target check' (Join-Path $repo 'formlogic/native-runtime/src-tauri') {
        cargo check --target aarch64-linux-android
    }
} else {
    Write-Host "(skipped: Android target compile — pass -Android to include; requires the NDK + 'rustup target add aarch64-linux-android')" -ForegroundColor Yellow
}

# ── Distributable smoke (audit FL-30) — opt-in: packages the zip, then boots
# and exercises the EXTRACTED artifact against a clean throwaway database ──
if ($DistSmoke) {
    Invoke-Gate 'dist: package zip' $repo {
        node scripts/package-dist.mjs --skip-ui-build
    }
    Invoke-Gate 'dist: smoke the artifact (FL-30)' $repo {
        node scripts/smoke-dist.mjs
    }
} else {
    Write-Host "(skipped: dist packaging + artifact smoke — pass -DistSmoke to include)" -ForegroundColor Yellow
}

# ── Playwright — opt-in: needs the served app ──
if ($Playwright) {
    Invoke-Gate 'ui: playwright' (Join-Path $repo 'formlogic/ui') {
        npm run test:e2e
    }
} else {
    Write-Host "(skipped: Playwright E2E — pass -Playwright to include)" -ForegroundColor Yellow
}

if ($failed) {
    Write-Host "`ncheck-release: FAILED (see gates above)" -ForegroundColor Red
    exit 1
}
Write-Host "`ncheck-release: all requested gates passed" -ForegroundColor Green
