# Contributing

## Repository layout

- `formlogic/backend` — PHP (Slim) API. PHP **8.2+**, `composer install`.
- `formlogic/ui` — React + TypeScript + Vite web app.
- `docs/` — architecture decisions, plugin SDK, cross-repo contract fixtures.

The Aokie phone-bridge plugin lives in its own repository
(`f2i-com/aokie.com`) behind a versioned stdio contract — see
`docs/AOKIE_PLUGIN_CONTRACT.md` and the shared fixtures in `docs/contracts/`
(byte-identical copies exist in both repos; changing a contract is a
coordinated two-repo PR set, enforced by tests on each side).

## Prepare a source checkout

Follow the [developer setup](formlogic/README.md#prerequisites) for PHP, MySQL and the server sandbox. Use Node **24.19.0** from [`.node-version`](.node-version). From the repository root, install the dependencies and generated assets before testing.

```bash
(cd formlogic/backend && composer install)
(cd formlogic/ui && npm ci)
SOFTN_RELEASE=v0.0.71 node scripts/fetch-softn-release.mjs
node scripts/fetch-softn-release.mjs --check
node scripts/fetch-bot-release.mjs
node scripts/fetch-bot-release.mjs --check
```

That SoftN release supplies ZIPP **v0.0.58**. Omit `SOFTN_RELEASE` to test the latest published version. The [SoftN release guide](docs/ecosystem/SOFTN_RELEASE.md) explains how CI freezes one release for a run. The optional guide's [bot.computer v1.7.0 and TTS v1.8.0 assets](formlogic/ui/src/lib/botRelease.json) are verified automatically by `npm run dev` and `npm run build`. Both fetchers support offline verification with `--check`.

## Checks before pushing

[CI](.github/workflows/ci.yml) runs on manual dispatch. Run the relevant checks locally before pushing.

### Backend

Run these checks in `formlogic/backend/`. Use a disposable MySQL database for integration tests. Install the [server sandbox](formlogic/runtime/README.md#building) and set `FORMLOGIC_NODE_BIN` to the absolute path of Node for native runtime coverage.

```bash
composer test
composer analyse     # PHPStan level 3
composer audit
```

### Frontend

Run these checks in `formlogic/ui/`. Check the committed script profile before the build regenerates it.

```bash
npm run lint
npm test
npm run typecheck:test
npm run test:script-profile
npm run build
npx playwright install chromium
npm run test:zipp-sharing
npm run test:ui
node scripts/check-bundle-budget.mjs
node scripts/check-pack-screens.mjs
node scripts/check-security-invariants.mjs
npm audit --audit-level=high
```

The web UI and native client lockfiles pin the reviewed
`@ryotsu/picomatch@4.0.7-a` parser fix for their Vite toolchains. Update both
manifests when upstream publishes a patched version.
[Upstream advisory](https://github.com/advisories/GHSA-fc5q-39xc-vjpf) ·
[Pinned patch](https://github.com/ryotsu-kankichi/secured-picomatch/commit/3ab5a7627d480259e3d9ca67fbc14c125d374f0e)

Workbox Build uses an override for `glob@15.0.14` to pick up the cancellation
and ignore-pattern fixes. Remove the override once Workbox accepts the patched
major itself.
[Cancellation advisory](https://github.com/advisories/GHSA-3g3m-2fjr-6pw4) ·
[Ignore advisory](https://github.com/advisories/GHSA-ph72-6qx5-m2gq)

The responsive checks start an isolated production preview at `http://127.0.0.1:4173`. They cover desktop and mobile navigation, App Studio, forms, automations, account and admin pages, public docs, the marketplace and the voice guide.

The [full Playwright suite](formlogic/README.md#end-to-end-playwright) uses a running local stack and system Chrome. Run `npm run test:e2e` in `formlogic/ui/` with `E2E_BASE_URL` and `E2E_API_URL` set to the test deployment. The [package workflow](.github/workflows/package.yml) verifies the selected commit before producing a release.

## Ground rules

- Never weaken an integrity, permission, privacy, or durability check to make
  a test pass.
- Contract-visible changes (events, commands, settings) update the fixture in
  `docs/contracts/` and its twin in the aokie repo in the same change set.
- One task per PR; include rollback notes for migrations and persisted-format
  changes.
