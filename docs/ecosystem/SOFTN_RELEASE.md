# The Softn runtime comes from Softn's release

FormLogic embeds four things Softn ships: the ZIPP browser engine
(`formlogic/ui/vendor/zipp-wasm/`), the hosted app runtime
(`formlogic/ui/public/hosted-runtime/`), the two embedded editors
(`formlogic/ui/public/app-editors/`) and the native backend runtime
(`formlogic/backend/resources/softn-native/`), plus the source of the vendored
FormLogic adapter (`formlogic/ui/src/lib/softn/project.ts`). Since 15 September
2026 these come from Softn's GitHub release, not from a Softn source build; the
browser engine does too from Softn v0.0.15, and none of the four is in git.

The engine follows releases, ZIPP to Softn to FormLogic: Softn takes it from a
ZIPP release (its JavaScript and Python engine without torch: the `web-python-base`
bundle from Softn v0.0.16 and ZIPP v0.0.21, the `javascript-python-base` module
from Softn v0.0.23 and ZIPP v0.0.26; 7.39 MB at ZIPP v0.0.45, 7.38 MB at v0.0.42, 7.41 MB at v0.0.41, 6.28 MB at v0.0.35, 6.58 MB at v0.0.33, 7.34 MB at v0.0.32, 6.57 MB at v0.0.29,
6.41 MB at v0.0.27, 6.52 MB at v0.0.22, 7.46 MB at v0.0.21; `web-python` before — checked against ZIPP's top-level
`SHA256SUMS`, and a bundle against its own as well) and ships it in the
archive as `zipp/`, with the ZIPP
release it came from recorded in `softn-release.json` `zipp`. FormLogic names no
ZIPP release anywhere: a Softn release built with a new ZIPP installs with no
FormLogic commit. The server sandbox follows the same record: it is built, by
CI every run or by `scripts/build-runtime.sh`, from the source of the ZIPP
release that record names (`formlogic/runtime/README.md`), so the server and the
browser run one ZIPP release. `scripts/engine-provenance-guard.mjs` (CI) fails if
an engine or launcher binary, anything under `formlogic/ui/vendor/` or a
`zipp_wasm*` file is ever tracked again, if a `Cargo.toml` pins a zipp.org source,
or if anything under `.github/` but the sandbox action fetches ZIPP.

## How it works

Every Softn release (tag `v*`) publishes `softn-formlogic-runtime-<tag>.zip`
and its `.sha256`, built once by Softn's release workflow and verified there.
`scripts/fetch-softn-release.mjs`:

1. Looks up the latest release through the GitHub API (`SOFTN_RELEASE=<tag>`
   names one instead; `GITHUB_TOKEN` authenticates the calls, which CI sets),
   and the commit the release's tag points at (the annotated tag's target,
   not the release page's `target_commitish`, which may be a branch name).
2. Downloads the archive and its sidecar to `.runtime-source/softn-release/<tag>/`
   (ignored by Git, reused while its digest matches).
3. Verifies: the sidecar SHA-256 of the archive; the archive reads back as a
   sound zip; in Softn releases after v0.0.52 (`softn-release.json` `formatVersion` 2) the
   files the archive stores once are filled in at every other place its
   `copies` names, before anything else is read, so each tree is checked and
   installed whole; every file's digest in the archive's own `softn-release.json`;
   the archive was built from the commit the tag points at; the engine (below);
   the release's protocol versions equal `formlogic/ui/src/lib/softn/protocol.json`;
   the adapter the release ships is the one this tree has vendored; the native
   runtime can load (every relative import in `native-runtime/*.mjs` names a
   file the archive ships, since its runner starts the worker and exits with no
   output when one is missing; `checkNativeRuntime` holds the installed tree to
   the same rule, and to the digest of every module `provenance.json` records;
   Softn v0.0.16, whose native runtime imports a `sql.mjs` it does not ship, is
   refused here, and v0.0.17 ships it).
4. Installs the trees as one generation (below): four, or five when the
   release ships ZIPP's JavaScript-only web build as a variant (`zipp-web/`,
   installed as `formlogic/ui/vendor/zipp-wasm-web/` and served to apps as the
   `zipp-web` engine). The torch package (`zipp-torch/`, below) is verified,
   not installed as a tree of its own: the hosted runtime and the editors
   carry the copy they serve.
5. Records what it installed, with a complete file inventory, in
   `.runtime-source/softn-release/current.json`, which
   `scripts/ecosystem-manifest.mjs` reads.

`node scripts/fetch-softn-release.mjs --check` verifies an existing install
without the network. `--sync-adapter` rewrites the vendored adapter from the
release when it changed; that is a FormLogic change to review and commit.

**What an AI is told about SoftN** comes with the release too. After an install
the fetcher reads SoftN's own AI reference (every component, the published
guides) out of the installed Studio and writes it for the MCP and chat tools
(`scripts/softn-knowledge.mjs` → `formlogic/backend/resources/softn-knowledge.json`,
generated, not in Git, shipped in the package); `--check` holds it to the
installed Studio. One part is not in a release and is a committed copy:
SoftN Studio's agent guide, "How to build a SoftN app"
(`formlogic/backend/resources/softn-guide.json`). When adopting a release,
regenerate it from a checkout of softn.com at that release and commit it:
`SOFTN_REPO=/path/to/softn.com node scripts/softn-guide.mjs` (`--check`
compares). It stops, naming the sentence, when SoftN has rewritten one of the
few sentences about Studio's own tools that FormLogic replaces with its own.
See [MCP.md](../MCP.md#softn-apps-over-mcp).

## The engine

The expected identity is derived from the release, never from this tree:

- `softn-release.json` `zipp` must be a ZIPP release record
  (`zippReleaseIdentity` in `formlogic/ui/scripts/hosted-runtime-artifact.mjs`):
  `release` a `vX.Y.Z` tag equal to `version`, a 40-hex `revision`, `build`
  `release`, and the digests of the bundle, of ZIPP's `SHA256SUMS` and of the
  glue. An archive without it, or without `zipp/`, is refused as needing Softn
  v0.0.15 or later (v0.0.13 and v0.0.14 recorded a local build).
- `zipp/` must be that release, internally consistent (`checkZippTree`): the
  glue, `zipp_wasm.d.ts` (tsc needs it), the wasm, `LICENSE-APACHE` (the zip
  ships it), `SOURCE.json`, the bundle's `SHA256SUMS`, `BUILD-INFO.txt` and
  `RELEASE-SHA256SUMS` are present; every shipped file ZIPP built matches the
  bundle's `SHA256SUMS` (which also lists `gpu-lab/`, `host-sdk/`, `docs/` and
  a README Softn does not ship, so the check runs from shipped file to sums,
  never the reverse; Softn's `SOURCE.json`, `RELEASE-SHA256SUMS` and curated
  notices are exempt, and the notices `SOURCE.json` names may not be one of
  those files or a file the bundle's sums list); `BUILD-INFO.txt` names the
  recorded commit, version, variant, languages and stack size;
  `RELEASE-SHA256SUMS` is the recorded ZIPP sums and lists the recorded
  bundle; the wasm, glue and notices match `SOURCE.json`, which carries every
  field of `softn-release.json` `zipp` unchanged.
- The native runtime shares it: `native-runtime/wasm/zipp_wasm_bg.wasm` and its
  `SOURCE.json` name the same engine, and `zipp_wasm.mjs` is `zipp/zipp_wasm.js`.
- Every engine copy in the archive, found by its exports (`zippProfile`,
  `zipp_start`, `engine_evalInContext`) rather than its file name, has the
  recorded digest, and every copy Softn's packager places is found: `zipp/` and
  `native-runtime/wasm/`. A copy in `hosted-runtime/` or an editor is held to
  the digest where it is present. Specialized engines have separate release
  checksums and installation paths (see below). The page downloads `zipp/`'s
  engine once (the build's `assets/zipp_wasm_bg-*.wasm`, sent as its brotli twin
  where the browser asks for one) and gives it to the app frame when it starts
  and, from Softn v0.0.35, to Builder and Studio when it connects to them
  (`AppEditorDialog`'s `engine` capability), so a release from then on carries
  no copy of the primary engine there; releases through v0.0.34 carry one in each, and through v0.0.27
  a second at `assets/core-runtime/zipp_wasm_bg.wasm`. A Softn page posts the
  engine it compiled to every worker it starts, so no worker reads a copy.

This proves consistency, not authenticity: checking the bytes against ZIPP's
published `SHA256SUMS` is Softn's job (at install, and again online when it
releases). FormLogic never fetches ZIPP's release assets. The one thing it takes
from ZIPP directly is source: the server sandbox is compiled from ZIPP's
repository at the commit this record names (the commit the verified bundle's
`BUILD-INFO.txt` names), which `scripts/zipp-source.mjs` proves the checkout is,
at the release's workspace version, before anything builds from it.

### ZIPP 0.0.26 on: plain modules

ZIPP stopped publishing zip bundles with 0.0.26. Each engine is now one `.wasm`
file carrying its wasm-bindgen bindings in a `zipp.glue` custom section and a
`zipp.meta` record (format, variant, version, commit, languages, the bindings'
digest); the torch package is a `.wasm` with a record and no bindings; and the
declarations and licence come in an embed kit. A Softn release built on such a
ZIPP (Softn v0.0.23 on) installs the modules as published, so its record's
`bundle` names the `.wasm` file (`isZippModuleRecord`), whose digest is both
`bundleSha256` and `sha256`; the record gains `kit` (the kit's file name and
digest, and the digest of each file Softn took from it) and has no `rustc` or
`wasmBindgen`. For such a record:

- `checkZippTree` holds `zipp/` to exactly the seven files Softn installs: the
  module, `zipp_wasm.js`, `zipp_wasm.d.ts`, `LICENSE-APACHE`,
  `RELEASE-SHA256SUMS`, the notices and `SOURCE.json`. `RELEASE-SHA256SUMS` is
  the recorded sums and lists the module and the kit with their recorded
  digests. The module has its recorded digest, one `zipp.meta` naming the
  recorded release, commit, variant, languages and bindings, and the recorded
  stack (its first global, Rust's stack pointer). `zipp_wasm.js` is the
  module's own `zipp.glue` section, and the kit's two files have the digests
  Softn recorded.
- The variant and torch trees are held the same way (below).
- A record and a tree of different formats are refused, and so is a variant
  or package of another format than its engine.
- The sandbox's toolchain is the `RUSTUP_TOOLCHAIN` ZIPP's release workflow
  (`.github/workflows/release-build.yml`) pins, since the release no longer
  names its rustc. `scripts/runtime-provenance.mjs toolchain` reads it from
  the source `scripts/zipp-source.mjs` proved to be the recorded commit, and
  `prepare-sandbox-runtime` asks for the toolchain only after that source is
  checked out and verified.

A release built on a zip-bundle ZIPP (Softn v0.0.22 and before) is checked as
it always was.

`zipp/` installs as `formlogic/ui/vendor/zipp-wasm/`, the path
`zipp-host.ts` and `zipp-bytes.ts` import, so no source names a generated
location. `check-hosted-runtime.mjs` and `check-app-editors.mjs` both run
`checkZippTree` over it at prebuild; `check-hosted-runtime.mjs` also runs
before `npm test` and `npm run typecheck:test`, so a fresh clone is told to
fetch instead of failing on a missing module. `scripts/package-dist.mjs`
checks it against `current.json` `zipp`, requires every engine the UI
build emitted to be that release's, holds the server sandbox (both launchers
and `backend/bin/runtime/SOURCE.json`) to the same record
(`scripts/runtime-provenance.mjs check`; with `--release`, as `package.yml` runs
it, only a sandbox one CI run built), and writes `zipp-licenses.txt` (the
notices, then ZIPP's `LICENSE-APACHE`) and `engine-identity.json` (`zipp`, the
Softn release tag and archive digest, and `serverSandbox`: the sandbox's ZIPP
release, guest and launcher digests, and who built it) at the zip root. So
packaging needs an installed Softn release: the sandbox check reads
`current.json`, even where the browser engine came from a Softn checkout.

In the browser, form expressions, calculated fields, validation and app logic
run in a dedicated worker; each evaluation gets a fresh `Engine`, the canonical
FormLogic prelude and a JSON data context, with no host bridge. The page's byte
broker (`formlogic/ui/src/lib/formlogic/zipp-bytes.ts`) downloads the wasm
lazily, checks its SHA-256 against `SOURCE.json` and hands cloned bytes to the
form worker and to any hosted Softn app; on an HTTP LAN development address
without WebCrypto the check uses FormLogic's bundled libsodium instead of
requiring HTTPS or skipping it. A page that neither evaluates a form nor
starts a hosted app never fetches the binary. Each worker and hosted frame
keeps its own WebAssembly instance, memory and capabilities: a worker restart
or a second app reuses the page's bytes, not its VM state or sandbox
authority. The hosted shell announces its engine version and hash first and
is refused on a mismatch, so new engine bytes are never paired with an old
shell's glue. Serve the wasm as `application/wasm` with compression
(FormLogic's `.htaccess` sets both); its content-hashed URL lets a new engine
coexist with a cached older one. Useful checks from `formlogic/ui`:

```sh
npx vitest run src/lib/formlogic/corpusParity.test.ts src/lib/formlogic/zipp-bytes.test.ts src/lib/formlogic/engine.test.ts src/components/studio/HostedAppFrame.test.tsx
npm run test:hosted-runtime
npm run test:zipp-sharing
```

### The web variant

A Softn release may also ship ZIPP's JavaScript-only web build, as a
top-level `zipp-web/` tree of five files (`zipp_wasm_bg.wasm`, `BUILD-INFO.txt`,
`PROFILE.json`, the web bundle's own `SHA256SUMS`, `SOURCE.json`) and no glue:
it runs under the primary's `zipp_wasm.js`. `softn-release.json` `zipp`
gains `variants.web` (bundle, bundle digest, engine and glue digests, variant
`javascript`, languages `["javascript"]`, stack size, commit), which the
primary's `zipp/SOURCE.json` carries too. The fetcher then installs it as a
fifth tree, `formlogic/ui/vendor/zipp-wasm-web/`, and:

- holds it to `checkZippVariantTree`: exactly the five files, each the one the
  web bundle's `SHA256SUMS` lists; `SOURCE.json` carrying the record's every
  key, naming the primary it is a variant of, and the same release (version,
  tag, revision, release sums, build, toolchain); `BUILD-INFO` agreeing; the
  variant built from the release's own commit; the web bundle listed in the
  primary tree's `RELEASE-SHA256SUMS`; the engine bytes the recorded digest,
  a ZIPP engine module, and NOT the primary's bytes (a variant is the same
  source built again, never the same bytes named twice);
- makes the engine-copy content scan a per-path rule: the variant's digest is
  allowed at `zipp-web/zipp_wasm_bg.wasm` and nowhere else, required there
  when the release records the variant, and refused as a second engine (the
  rule that has always held) when it does not;
- stamps `zipp-web` into the native runtime's `hostedRuntime.engines` only
  when the tree is installed — the runtime manifest lists it unconditionally,
  and the server reads the stamp as "installed".

On ZIPP 0.0.26 or later the tree is two files, the javascript module as ZIPP
published it and `SOURCE.json`. The module is held to its record (variant
`javascript`, the release's commit, the bindings recorded for it), to the 1 MiB
stack the record says, and to its line in the primary tree's
`RELEASE-SHA256SUMS`.

A release without the variant installs the four trees exactly as before, and
retires a web tree an earlier generation left (below). The UI build picks the
variant up through a glob (`src/lib/formlogic/zipp-bytes.ts`) that emits
nothing when the tree is absent, so a build works either way; the frame hands
`zipp-web` the variant's bytes from a second byte broker, and falls back to
`zipp-web-python` when the build holds none.

### Hosted JavaScript-lite and TypeScript engines

SoftN v0.0.48 includes two additional modules for web apps. The release
inventory records each file under `hosted-runtime/assets/container-runtime/<id>/engines/`.
The installer and packager check `zipp-javascript-lite.wasm` against the ZIPP
release's `javascript-lite` checksum and `zipp-typescript.wasm` against its
`javascript-typescript` checksum. The final UI must contain both at the exact
paths recorded by that installation. Older releases without these modules
continue to use their own inventory. The site's primary engine and web variant
keep their separate checks.

### The torch package

Since Softn v0.0.16 (ZIPP v0.0.21) a release also ships ZIPP's `web-torch`
package: a Python package the runtime adds to the engine, once per page, only
for an app that declares `"config": { "python": { "packages": ["torch"] } }`.
`softn-release.json` `zipp` gains `packages.torch` (bundle, bundle digest,
module and loader digests, variant `torch`, the engine bundle it `pairsWith`,
commit, `engineAbi`), which `zipp/SOURCE.json` carries too. The archive holds
it twice over: a top-level `zipp-torch/` tree (`zipp_torch.wasm`, ZIPP's
`zipp_torch.js` loader, `BUILD-INFO.txt`, the torch bundle's `SHA256SUMS`,
Softn's generated `zipp_torch.d.ts` and `SOURCE.json`), and a copy at
`assets/core-runtime/zipp_torch.wasm` in `hosted-runtime/` and each editor,
which is what the runtime fetches (from beside its core chunk, within the
frame's `connect-src`). So FormLogic serves the package from the trees it
already installs, and the fetcher:

- holds `zipp-torch/` to `checkZippTorchTree`: the record built from the
  release's own commit and pairing with exactly the engine bundle; every
  shipped file the one the torch bundle's `SHA256SUMS` lists (Softn's
  `SOURCE.json` and declarations exempt, the declarations at their recorded
  digest); `SOURCE.json` carrying the record's every key, naming the engine it
  pairs with, and the same release (version, tag, revision, release sums,
  build, toolchain); `BUILD-INFO` agreeing; the torch bundle listed in the
  primary tree's `RELEASE-SHA256SUMS`; the module the recorded digest and a
  torch module by its exports (`zipp_package_ptr`, `zipp_package_len`,
  `zipp_kernel`), and the loader the recorded digest;
- on ZIPP 0.0.26 or later, where ZIPP publishes no loader, holds `zipp-torch/`
  to exactly the module as published, Softn's generated `zipp_torch.js` (the
  record's `loaderSource` is `softn-generated`), its declarations and
  `SOURCE.json`. The record's variant is `torch-package`, and the module's own
  record names the release's commit and no bindings;
- scans every file by content for a torch module: each must carry the recorded
  digest, at `zipp-torch/zipp_torch.wasm` or a runtime's
  `assets/core-runtime/zipp_torch.wasm` and nowhere else, and all four are
  required; a release without the record may carry neither a `zipp-torch/`
  tree nor a torch module anywhere;
- checks the same of the installed hosted runtime and editors at staging,
  after promotion and at `--check`, and `scripts/package-dist.mjs` of the
  built `dist/`. `npm run test:zipp-sharing` runs a Python app that declares
  torch in the real frame and checks the bytes it fetched.

Whether the package runs with this engine (`engineAbi`) is Softn's check: it
adds the package to the engine at install and runs `import torch`. The
workbox precache ignores `hosted-runtime/**`, so the package is never in the
PWA's startup precache either.

### The site's ZIPP (Softn v0.0.38 on)

The site's ZIPP, `formlogic/ui/vendor/zipp` (with `zipp-web` and `zipp-torch`), is what the page and
its form-logic worker run, what the server sandbox is built from and what the expression corpus is
held to (`scripts/site-zipp.mjs`, run by every fetch). It is a copy of the Softn release's ZIPP
(`vendor/zipp-wasm`, which stays exactly as the release shipped it, for the checks of the runtime,
the editors and the native runtime) unless `zipp-release.json` pins another release and the sha256
of its SHA256SUMS. A pinned release is installed by the installer the Softn release carries
(`zipp-tools/scripts/fetch-zipp-release.mjs`, taken from the kept archive and held to the digest
current.json records), with every check Softn makes of a ZIPP release, and only where the Softn
runtime and editors declare `host-zipp/1` and the pinned glue exports every name in their
`zippGlueExports`. `.runtime-source/site-zipp.json` records which it is; `--check` holds the
install to the pin, or to the Softn release's ZIPP without one.

### The site's ZIPP folder (Softn v0.0.36 on)

The build publishes the site's ZIPP's glue (`zipp_wasm.js`), torch package
and `SOURCE.json` in `dist/zipp/<the first 12 hex of the engine's sha256>/`
(`ui/scripts/publish-zipp.mjs`, each file held to the digest `SOURCE.json`
records). A Softn runtime with the `host-zipp/1` feature, and Builder and
Studio announcing the bridge's `glue: 1`, can run a ZIPP other than the one
they were built with: when the ZIPP this site installs differs from theirs,
the page sends its engine bytes with the address and digest of that ZIPP's
glue and torch package in the folder (`HostedAppFrame`, `AppEditorDialog`),
and they check each file before importing or running it. When the two agree,
nothing is sent and the folder is not asked for, so a server that does not yet
answer it keeps working. The folder is answered to the frame's opaque origin
(`ui/public/zipp/.htaccess`: `Access-Control-Allow-Origin: *`, nosniff, kept
for good, JavaScript typed as such; a missing file is a 404, never the app
shell); on nginx, the README's `location ^~ /zipp/` block does the same. Only
the browser: an app's backend runs on the native runtime's own ZIPP.

## One release per run

A CI run prepares the runtime in several jobs. "Latest" is a moving target:
a Softn release published while a run is in flight would let a later job
install a different release from the one the earlier jobs tested. So a run
resolves the release **once** and freezes it:

```sh
node scripts/fetch-softn-release.mjs --resolve-only --frozen softn-frozen.json
```

writes a small record: the tag, the commit the annotated tag points at, the
asset's id and name, and the archive's SHA-256 from the release's sidecar.
Every job then installs with that record:

```sh
node scripts/fetch-softn-release.mjs --frozen softn-frozen.json     # or SOFTN_FROZEN=softn-frozen.json
```

which never asks for "latest": it fetches the frozen tag, requires the frozen
asset, checks the downloaded bytes against the frozen digest, and checks the
archive's own manifest names the frozen tag and commit. A tag that moved, an
asset that was replaced or renamed, a different tag named by
`SOFTN_RELEASE`, or replacement bytes fail with both values in the message.
A rerun of one job installs the frozen release again, from the cache.

`node scripts/ecosystem-manifest.mjs --check --exact` then asserts the
installed release **is** the frozen one (tag, commit, digest), on top of the
compatibility invariants. In the workflows (`package.yml`, `ci.yml`, and
`e2e.yml` when called), a first `resolve` job (the reusable
`resolve-softn-release.yml`) freezes the release and every other job passes
the record it outputs to the `prepare-hosted-runtime` action's
`frozen-release-json` input; the action writes it to a file of its own, and
its manifest step runs in `--exact` mode. (Its `frozen-release` input takes
the path of a record already on disk instead, never together with the JSON.)
A job given no record fails there unless its caller sets `allow-latest`
(only `e2e.yml` dispatched on its own does), so a record lost between jobs
cannot become "latest". The `softn-release` dispatch input still pins a tag
for the whole run; without a frozen record (plain development use) the
scripts install the latest release and the check stays compatibility-only.

### Checking scripts against the OAIY CLI

The CI workflow also accepts `oaiy-cli-release`. The script parity job
installs that CLI and runs the JavaScript and Python test cases against it.
Choose a SoftN release and an OAIY CLI built with the same ZIPP release.
For example, SoftN `v0.0.54` and OAIY `v0.1.22` both use ZIPP `v0.0.42`.
Leaving either input blank selects that project's latest published release.
When the projects adopt a new engine at different times, the job reports
the two engine versions so you can choose a matching pair.

For a local check, install the SoftN release, set `OAIY_CLI` to the absolute
path of the packaged `oaiy.mjs`, and run
`npx vitest run src/lib/formlogic/oaiyScriptParity.test.ts` from
`formlogic/ui`. Keep the package's `oaiy-cli.json` beside the executable.
Results are written to `test-results/parity/` at the repository root.
GitHub Actions publishes them in the `oaiy-parity` artifact. The CLI is
only needed for this check. FormLogic serves hosted apps with its SoftN runtime.

## One generation per install

The trees are staged beside their destinations and verified there
(the engine tree's release check, the web variant tree's variant check,
`runtime-manifest.json` per tree, per-editor manifests, the native runtime's
`provenance.json` plus `release: {tag, commit}`) before any destination
changes. They are then promoted together: a journal
(`.runtime-source/softn-release/promotion.json`) records the step, each old
tree is set aside as `<tree>.previous`, the new tree moves in, and only after
all of them are in place is `current.json` written and the previous trees
dropped. A release WITHOUT the web variant retires a web tree a previous
generation left, through the same journal (a rollback puts it back), and
`--check` refuses to certify while an unrecorded one is present: the UI build
globs that directory, so a stale variant would otherwise be embedded under an
identity the installed release never recorded. A run that dies mid-swap is resolved by the next run before it does
anything else: if every tree had been promoted, the generation is completed
by recording it; otherwise every tree is put back from its `.previous` copy
(or removed, on a first install), so the result is all-old or all-new, never
a mixture. `--check` refuses to certify while a journal exists.

`current.json` carries the inventory of the generation: every file of every
tree with its digest, and the one transformation the install makes
(`provenance.json` gains `release`, recorded with the archive's content
digest). `--check` holds every installed file to that inventory: a missing,
extra or modified file, or one tree from another release with the same
engine and protocols, fails naming the tree and the paths, where the trees'
own manifests, each self-consistent, would have passed.

## What "latest, automatically" means for compatibility

The release installed, and the ZIPP release it ships, are recorded, not pinned:
`docs/ecosystem/compatibility-manifest.json` carries the release, its commit, its
archive digest, the frozen record and the ZIPP identity (release, revision,
digests) as informational fields that the plain `--check` ignores, because they
move with every Softn release without a FormLogic commit. What the check enforces
are the invariants: identical ZIPP bytes in the browser engine and the native
runtime, the engine tree carrying the release's ZIPP record, equal protocol versions, the
vendored adapter being the one the release ships, and this tree's own
data-format constants. A Softn release that breaks one of those fails the
fetch itself, before anything is installed, with a message naming both sides
and the way out:

- an engine copy that is not the recorded ZIPP release, or no `zipp/` tree (Softn
  before v0.0.15): `SOFTN_RELEASE=<tag>` of a release that ships one (a new ZIPP
  release on its own needs nothing: it installs);
- a new protocol version: a FormLogic that speaks it, or `SOFTN_RELEASE=<older tag>`;
- a changed adapter: `--sync-adapter`, review, commit;
- a release without the archive (older than 15 September 2026): `SOFTN_RELEASE=<tag>`
  of one that has it, or wait for the next release.

The archive's contract (layout and `softn-release.json`) is
`softn.com/scripts/package-formlogic-runtime.mjs`; `scripts/fetch-softn-release.test.mjs`
exercises this side against a fixture built to it, including the frozen
record's refusals and the interrupted-promotion recoveries. CI runs it with the
other engine sourcing tests (the guard, the manifest, source-mode sync,
`scripts/release-runtime.test.mjs`, and the server sandbox's ZIPP source,
generated lock, provenance and parity comparator) in `ci.yml`'s frontend job and
`package.yml`'s verify job.

## Developing against a Softn checkout

Set `SOFTN_REPO` to the checkout, run `npm run fetch:zipp` there (its
`wasm-zipp/` is generated from the ZIPP release its Cargo tag names), and use the
source builders: `node scripts/sync-zipp-from-softn.mjs` (runs the checkout's
`fetch-zipp-release.mjs --check`, then installs its whole ZIPP release as
`formlogic/ui/vendor/zipp-wasm` and checks it like a release's `zipp/`; when that
install records `variants.web`, its `wasm-zipp-web/` goes to
`formlogic/ui/vendor/zipp-wasm-web` under the same variant check as a release's
`zipp-web/`, and when it does not, a web tree left there is retired as a release
without the variant retires it),
`node scripts/prepare-native-runtime.mjs`, and `npm run build:hosted-runtime` and
`npm run build:app-editors` (from `formlogic/ui`); `formlogic/ui/scripts/sync-softn.mjs`
refreshes the adapter from that checkout. `SOFTN_REPO=... node scripts/ecosystem-manifest.mjs`
then describes the checkout instead of a release; with `--check` it holds the checkout
to the committed (release-mode) manifest, setting aside only the `pinnedBy` texts that
name the mode. Nothing in CI uses this path.
A local archive (`SOFTN_RELEASE_ARCHIVE=<zip>`) installs through the same
generation path and, given `--frozen`, is held to the record like a download.
