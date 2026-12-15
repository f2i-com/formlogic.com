# FormLogic Release Runbook

The single "before you push the button" page. This is the checklist; **[DEPLOYMENT.md](../DEPLOYMENT.md)**
has the detailed procedures (secrets, HTTPS, backups, webhook worker, PayPal, restore) and
**[LAUNCH_CHECKLIST.md](../LAUNCH_CHECKLIST.md)** tracks the open launch items. Do these in order.
Anything unchecked is a launch blocker.

## 0. Gate — complete the manual release checks

Automatic push/PR and scheduled checks are paused. Run checks locally or explicitly dispatch
the retained workflows; record results for the exact release commit. Manual packaging still
requires its release verification jobs.

- [ ] PHP tests, TypeScript, ESLint and production build pass on the release commit (local checks or a manually dispatched `CI` workflow).
- [ ] **`E2E (Playwright) — release gate` workflow green** on the release commit/tag (run it from the
      Actions tab; manual packaging also invokes it). What it **automates today**: auth login/logout;
      build → publish → submit-public → view; required validation; hidden-field authority; field-aware
      upload rejection; `onSubmit` reject/computed write. RBAC/CSP/file-RBAC boundaries are covered by
      unit/integration tests (`AppRbacTest`, `AppMemberFilterTest`, `FileAccessRbacTest`,
      `check-security-invariants.mjs`) in the manually available `CI` workflow.
- [ ] **Manual smoke** the product-differentiator flows that are NOT yet automated (see §4 and the
      "Golden-path coverage" list in LAUNCH_CHECKLIST.md): pack install → dashboard, submit → dashboard
      updates, export/import, live-demo isolation, billing-disabled/self-host, MCP token flow. These are
      tracked follow-up specs — until they land, they are a **manual** gate, not an automated one.
- [ ] Dependency audits clean: `cd formlogic/backend && composer audit` and
      `cd formlogic/ui && npm audit --audit-level=high`. Triage anything flagged.

For native app changes, also run `e2e/native-source-record-editor.spec.ts` and
`e2e/native-notes-hosting.spec.ts` against the isolated local review setup. These cover source
publication, desktop/mobile CRUD, full-value editing, and record-trigger delivery. They are
local review checks, not proof that a production deployment has been validated.

## 1. Environment & secrets

- [ ] `APP_ENV=production` in `backend/.env` (a missing/typo'd value defaults to production behaviour).
- [ ] `JWT_SECRET` ≥ 32 random chars; `AUDIT_HMAC_KEY` set; no default DB password. (Weak values
      fail hard on boot in production — that's expected.)
- [ ] `DATA_ENCRYPTION_KEY` set, and a copy kept away from this server: without it, what it
      encrypted can never be read.
- [ ] HTTPS terminated (direct TLS or reverse proxy); port 80 → 443 redirect in place. Cookies are
      `Secure` in production and won't survive plain HTTP.
- [ ] On a [packaged site](PUBLIC_FOLDER.md), serve `public/` and route API requests to
      `api/public/index.php`. On a source build use `ui/dist` and `backend/public/index.php`.
      Confirm the wizard is gone and storage, logs and `.env` are inaccessible over HTTP.
- [ ] Check the layout under Admin → Updates. Review the [Apache include](PUBLIC_FOLDER.md#refresh-server-managed-routes)
      if the release changes routes or headers. Verify the package job installs the actual ZIP before signing.
- [ ] `CORS_ORIGIN` matches the production frontend origin.
- [ ] AI: `AI_ENABLED` / `AI_BASE_URL` set intentionally (or intentionally disabled).
- [ ] Billing: `PAYPAL_ENV`/creds set for live if the optional paid plan is on. Plan limits are off in
      this release whatever `.env` says: `CLOUD_PLAN_ENFORCED` is not read (an open product decision).

## 2. Data & services

- [ ] Marketplace + demo seeded/refreshed:
      `cd formlogic/ui && node scripts/emit-marketplace.mjs` →
      `cd formlogic/backend && php bin/provision-demo.php`.
- [ ] `GET /api/health/deep` returns healthy (DB, SQLite storage, writable dirs, migrations).
- [ ] Webhook retry worker cron is scheduled and its last-run heartbeat is recent (see DEPLOYMENT.md).
- [ ] Email verified: Doctor → **Email** check is green (or explicitly acknowledged as link-only).
      Send a test invite / password reset to yourself and confirm delivery. A mail that could not be
      sent shows there too. The release includes `symfony/mailer`; if a source checkout lacks it, the
      check flags it, and `composer install` puts it back.

## 3. Backups & rollback

- [ ] A fresh **backup** taken (MySQL dump + `backend/storage` per-form SQLite DBs + uploads).
- [ ] **Restore tested on staging** from that backup — don't assume; run it.
- [ ] Rollback path known: previous release tag/artifact identified; DB migrations are additive, but
      confirm you can redeploy the prior build and (if needed) restore the DB snapshot.
- [ ] FormLogic Backups plugin: `e2e/backup-plugin.spec.ts` run by hand against a server with
      `PRIVATE_FORMS` and `DATA_NODES` on (CI skips it; docs/FORMLOGIC_BACKUPS.md says how), and
      the zip for each system installed once in a real OAIY. Package attaches the Windows zip;
      run **OAIY plugin for macOS (manual)** from the same tag to add the Mac one.

## 4. Smoke the launch-critical states (manually, in prod or a prod-like staging)

- [ ] Sign up → log in → log out. (There is no email-verification step: registration creates the
      account and signs in immediately. Email delivery is exercised via password-reset / invite in §2.)
- [ ] Install a marketplace pack → open the app → dashboard renders populated widgets.
- [ ] Submit a record → dashboard/list/report updates.
- [ ] Public **Live Demo** starts, is read-only server-side, and browser-local changes don't pollute
      the shared demo.
- [ ] AI disabled/misconfigured state renders safely (no crash, clear "bring your own AI" path).
- [ ] Billing disabled/self-host state renders safely.
- [ ] **Dashboard perf**: run `node formlogic/ui/scripts/perf-demo-dashboards.mjs` against
      staging/prod (set `APP_BASE`/`API_BASE`) and **paste the output** (first-chart paint per demo
      app) into the release issue. Investigate anything over the threshold.

## 5. Post-launch monitoring

- [ ] Watch `backend/logs` (or your log sink) for 5xx / auth / webhook failures for the first hours.
- [ ] `GET /api/health/deep` on a schedule / uptime monitor.
- [ ] Webhook worker heartbeat monitored.
- [ ] A visible feedback channel is live (this is a beta — invite reports).

---

Launch posture: ship with a **beta** label, backups + this runbook ready, demo polished, and a very
visible feedback channel — not "quietly ship and pray."
