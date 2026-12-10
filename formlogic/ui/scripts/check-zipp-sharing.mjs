// A production-bundle browser check, with no account or external API calls.
// Build the hosted runtime first: npm run build:hosted-runtime
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { createServer } from 'node:http';
import { existsSync } from 'node:fs';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { dirname, extname, join, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium, expect } from '@playwright/test';
import { build } from 'vite';
import react from '@vitejs/plugin-react';

const root = fileURLToPath(new URL('../', import.meta.url));
const fixture = join(root, 'e2e/fixtures/zipp-sharing.html');
const hostedRoot = join(root, 'public/hosted-runtime');
// Whether the frame runs the site's own ZIPP (Softn v0.0.36 on, built with another ZIPP than the
// site's): its glue and torch package are then the site's ZIPP folder's, which this check serves as a build publishes it.
// Only where the two differ: a runtime built with the site's ZIPP runs it on the glue it carries.
const runtimeManifest = JSON.parse(await readFile(join(hostedRoot, 'runtime-manifest.json'), 'utf8'));
const siteZipp = runtimeManifest.features?.includes('host-zipp/1') === true
  && runtimeManifest.zipp?.sha256 !== JSON.parse(await readFile(join(root, 'vendor/zipp/SOURCE.json'), 'utf8')).sha256;
await import('./check-hosted-runtime.mjs');
// The installed engine and, when the installed Softn release ships it, its JavaScript-only web
// variant (served as zipp-web). The variant-dependent order below runs only when it is there.
const primary = JSON.parse(await readFile(join(root, 'vendor/zipp/SOURCE.json'), 'utf8'));
const webVariant = primary.variants?.web ?? null;
const output = await mkdtemp(join(tmpdir(), 'formlogic-zipp-sharing-'));
const mime = { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.json': 'application/json', '.wasm': 'application/wasm' };
let browser;
let server;
try {
  await build({
    root, configFile: false, publicDir: false, plugins: [react()],
    build: { outDir: output, emptyOutDir: true, rolldownOptions: { input: fixture } },
  });
  server = createServer(async (request, response) => {
    const path = new URL(request.url, 'http://localhost').pathname;
    response.setHeader('Cache-Control', 'no-store');
    response.setHeader('Access-Control-Allow-Origin', '*');
    if (/^\/api\/app\/sharing-test-\d+\/actions\/echo$/.test(path) && request.method === 'POST') {
      let input = '';
      for await (const chunk of request) input += chunk;
      response.setHeader('Content-Type', 'application/json');
      // The server answers an action with the actor it ran it for; the frame drops the app
      // when that is not the actor it was admitted with. The fixture admits one actor per app,
      // and the request carries it, so it is named back as the server would name its session.
      const actor = JSON.parse(request.headers['x-formlogic-hosted-actor'] ?? 'null');
      response.end(JSON.stringify({ result: { message: JSON.parse(input).message }, actor }));
      return;
    }
    // The site's ZIPP folder, as a build publishes it (publish-zipp.mjs), from the installed ZIPP.
    const zippFile = /^\/zipp\/[0-9a-f]{12}\/(zipp_wasm\.js|zipp_torch\.wasm|SOURCE\.json)$/.exec(path)?.[1];
    if (zippFile) {
      const torchTree = join(root, 'vendor/zipp-torch/zipp_torch.wasm');
      const from = { 'zipp_wasm.js': join(root, 'vendor/zipp/zipp_wasm.js'), 'SOURCE.json': join(root, 'vendor/zipp/SOURCE.json'), 'zipp_torch.wasm': existsSync(torchTree) ? torchTree : join(hostedRoot, 'assets/core-runtime/zipp_torch.wasm') }[zippFile];
      response.setHeader('Content-Type', mime[extname(from)] || 'application/octet-stream');
      try { response.end(await readFile(from)); } catch { response.writeHead(404).end(); }
      return;
    }
    const isHosted = path.startsWith('/hosted-runtime/');
    const directory = isHosted ? hostedRoot : output;
    const relative = isHosted ? path.slice('/hosted-runtime/'.length) : path.slice(1);
    const file = resolve(directory, relative || 'e2e/fixtures/zipp-sharing.html');
    if (!file.startsWith(resolve(directory) + sep)) { response.writeHead(403).end(); return; }
    try {
      response.setHeader('Content-Type', mime[extname(file)] || 'application/octet-stream');
      response.end(await readFile(file));
    } catch { response.writeHead(404).end(); }
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const origin = `http://127.0.0.1:${server.address().port}`;
  browser = await chromium.launch();
  for (const order of ['expression-first', 'app-first', 'concurrent', 'without-webcrypto', 'download-retry', 'stale-host', 'self-navigation', 'frame-policy', 'host-js-frame', 'python-app', 'torch-app', 'web-variant-app']) {
    // Fresh context + fixture without PWA registration avoids cached engines.
    // Playwright's serviceWorkers:block init script itself throws when reading
    // navigator.serviceWorker inside this deliberately opaque sandboxed iframe.
    const context = await browser.newContext();
    if (order === 'without-webcrypto') {
      await context.addInitScript(() => {
        if (window === top) Object.defineProperty(globalThis.crypto, 'subtle', { value: undefined });
      });
    }
    const page = await context.newPage();
    const wasmRequests = [];
    const errors = [];
    let failedDownload = false;
    page.on('pageerror', error => errors.push(error.message));
    context.on('request', request => {
      if (/zipp[^/]*\.wasm(?:\?|$)/.test(request.url())) wasmRequests.push(request.url());
    });
    await context.route('**/*', async route => {
      const url = new URL(route.request().url());
      assert.equal(url.origin, origin, 'The fixture must not contact an external service');
      if (order === 'download-retry' && !failedDownload && /zipp[^/]*\.wasm$/.test(url.pathname)) {
        failedDownload = true;
        return route.fulfill({ status: 503, body: 'Temporary test failure' });
      }
      if (order === 'stale-host' && url.pathname === '/hosted-runtime/index.html') {
        return route.fulfill({ contentType: 'text/html', body: `<script>parent.postMessage({type:'formlogic:ready',zipp:{version:'0.0.1',sha256:'old'}},'*')</script>` });
      }
      // A frame that replaces its own document. sandbox=allow-scripts permits this and the parent
      // cannot prevent it, so the check is that the parent notices: no archive is involved.
      if (order === 'self-navigation' && url.pathname === '/hosted-runtime/index.html') {
        return route.fulfill({ contentType: 'text/html', body: `<script>if (!location.search) setTimeout(() => { location.search = '?elsewhere'; }, 50)</script>` });
      }
      return route.continue();
    });
    // What each runtime document actually WRITES over itself, read out of a real browser rather
    // than guessed at from a bundle. The two documents share one entry chunk, in which the
    // 'unsafe-eval' token is a conditional, so a grep over that chunk finds it for BOTH and proves
    // nothing; only the running document can say which policy it took. index.html's policy is the
    // one every hosted app has always run under, and host.html's must differ by exactly the one
    // token, in exactly the one directive, that makes host JavaScript possible at all.
    if (order === 'frame-policy') {
      const policyOf = async (document) => {
        await page.goto(`${origin}/hosted-runtime/${document}`);
        return page.evaluate(() => {
          const meta = document.querySelector('meta[http-equiv="Content-Security-Policy"]');
          if (!meta) throw new Error('the runtime document wrote no Content-Security-Policy');
          return meta.getAttribute('content');
        });
      };
      const index = await policyOf('index.html');
      const web = await policyOf('index.html?format=web');
      const host = await policyOf('host.html');
      assert.equal(web, index, 'web and classic containers must install the same policy at page load');
      assert.ok(!index.includes("'unsafe-eval'"), `index.html must never write 'unsafe-eval': ${index}`);
      // 'wasm-unsafe-eval' is a different token and index.html has always had it; the check above
      // must not be passing merely because the assertion is looking at the wrong string.
      assert.ok(index.includes("'wasm-unsafe-eval'"), `index.html must still write 'wasm-unsafe-eval': ${index}`);
      assert.equal([...host.matchAll(/(?<!-)'unsafe-eval'/g)].length, 1, `host.html must write 'unsafe-eval' exactly once: ${host}`);
      assert.equal(host.replace(" 'unsafe-eval'", ''), index, 'one token must be the whole difference between the two policies');
      const directives = Object.fromEntries(host.split('; ').map(directive => [directive.split(' ')[0], directive]));
      assert.ok(directives['script-src'].includes("'unsafe-eval'"), `'unsafe-eval' must be in script-src: ${host}`);
      for (const [name, directive] of Object.entries(directives)) {
        if (name !== 'script-src') assert.ok(!/(?<!-)'unsafe-eval'/.test(directive), `${name} must not carry 'unsafe-eval': ${directive}`);
      }
      // What the security model rests on for host JavaScript, asserted on the policy each document
      // actually wrote rather than left to a reader of the shell's source: nothing loads by default;
      // the shell may connect back to ONE source, its own runtime directory (the document's
      // directory, which holds its assets) — the pin that keeps an author's host JavaScript off
      // /api and off every other origin; and no form, frame or base can point anywhere at all. Both
      // documents, so the host document cannot be the one that quietly gains a source.
      // From SoftN v0.0.28 the shell may also name `data:`, so an app can fetch its own media (the
      // data: URLs it was handed): that is no network at all. From v0.0.36 it names the site's ZIPP
      // folder beside its own (`/zipp/`, this site's static ZIPP install, whose glue it imports and
      // whose torch package it fetches, each checked against its digest), and in script-src too.
      // From v0.0.41 it names `blob:` as well, no network either: an address the frame made from
      // bytes it holds, which an opaque origin alone can read (three.js reads a `.glb`'s pictures
      // that way). From SoftN v0.0.58 it also names the site's static ZIPP extensions folder
      // (`/extensions/`, opt-in runtime packs such as Flash/.NET/BI) in `connect-src` and
      // `script-src`. Nothing else may join them.
      const runtimeDirectory = `${origin}/hosted-runtime/`;
      const zippFolder = `${origin}/zipp/`;
      const extensionsFolder = `${origin}/extensions/`;
      for (const [document, policy] of [['index.html', index], ['host.html', host]]) {
        const sources = Object.fromEntries(policy.split(';').map(d => d.trim()).filter(Boolean).map(d => { const [name, ...rest] = d.split(/\s+/); return [name, rest]; }));
        assert.deepEqual(sources['default-src'], ["'none'"], `${document} must write default-src 'none': ${policy}`);
        assert.equal(sources['connect-src']?.[0], runtimeDirectory, `${document} must write connect-src as its runtime directory ${runtimeDirectory} first: ${policy}`);
        assert.ok([
          [runtimeDirectory],
          [runtimeDirectory, 'data:'],
          [runtimeDirectory, zippFolder, 'data:'],
          [runtimeDirectory, zippFolder, 'data:', 'blob:'],
          [runtimeDirectory, zippFolder, extensionsFolder, 'data:', 'blob:'],
        ].some(allowed => JSON.stringify(allowed) === JSON.stringify(sources['connect-src'])), `${document} must write connect-src as exactly its runtime directory ${runtimeDirectory}, the site's ZIPP/extensions folders, data: and blob: at most, with no other source: ${policy}`);
        // script-src likewise: the runtime directory, the ZIPP folder from v0.0.36, the extensions folder from v0.0.58, and the WebAssembly (and, in host.html, eval) tokens.
        assert.ok(sources['script-src']?.filter(source => !source.startsWith("'")).every(source => source === runtimeDirectory || source === zippFolder || source === extensionsFolder), `${document} must load scripts from its runtime directory and the site's ZIPP/extensions folders alone: ${policy}`);
        assert.deepEqual(sources['form-action'], ["'none'"], `${document} must write form-action 'none': ${policy}`);
        assert.deepEqual(sources['frame-src'], ["'none'"], `${document} must write frame-src 'none': ${policy}`);
        assert.deepEqual(sources['base-uri'], ["'none'"], `${document} must write base-uri 'none': ${policy}`);
      }
      assert.deepEqual(errors, [], 'The browser must not report uncaught exceptions');
      assert.equal(wasmRequests.length, 0, 'Loading a runtime document must not fetch an engine');
      console.log(`PASS ${order}: web and classic containers share a policy at page load, host.html differs by exactly one script-src token, and all pin default-src/connect-src/form-action/frame-src/base-uri`);
      await context.close();
      continue;
    }
    // A verified owner's app, end to end on the real production runtime: the frame mounts the
    // host document, the author's logic runs as that document's own JavaScript, and no WASM is
    // fetched at all because there is no VM to load.
    if (order === 'host-js-frame') {
      await page.goto(`${origin}/e2e/fixtures/zipp-sharing.html?engine=host-js`);
      await page.getByRole('button', { name: 'Open app', exact: true }).click();
      await expect(page.locator('iframe')).toHaveAttribute('src', '/hosted-runtime/host.html');
      const frame = page.getByTestId('app-0').frameLocator('iframe');
      await expect(frame.getByTestId('count')).toHaveText('0', { timeout: 60_000 });
      await frame.getByRole('button', { name: 'Add one' }).click();
      await expect(frame.getByTestId('count')).toHaveText('1');
      await frame.getByRole('button', { name: 'Check backend' }).click();
      await expect(frame.getByTestId('backend')).toHaveText('Connected');
      // The containment is unchanged, and nothing was downloaded to provide the engine.
      await expect(page.locator('iframe').first()).toHaveAttribute('sandbox', 'allow-scripts');
      await expect(page.locator('iframe').first()).toHaveAttribute('referrerpolicy', 'no-referrer');
      assert.equal(wasmRequests.length, 0, `Host JavaScript must fetch no engine: ${wasmRequests.join(', ')}`);
      assert.deepEqual(errors, [], 'The browser must not report uncaught exceptions');
      console.log(`PASS ${order}: host.html ran the app with 0 WASM requests, sandbox=allow-scripts`);
      await context.close();
      continue;
    }
    // An app whose logic is Python, on the engine the server would have clamped it onto. One
    // client file name apart from every other order here: the bundle's `.py` file is what makes
    // it a Python app, the shell derives that from the name and holds the engine to it, and this
    // is the only check that the author's Python actually RUNS in a real browser frame.
    if (order === 'python-app') {
      await page.goto(`${origin}/e2e/fixtures/zipp-sharing.html?logic=python`);
      await page.getByRole('button', { name: 'Open app', exact: true }).click();
      await expect(page.locator('iframe')).toHaveAttribute('src', '/hosted-runtime/index.html');
      const frame = page.getByTestId('app-0').frameLocator('iframe');
      await expect(frame.getByTestId('count')).toHaveText('0', { timeout: 60_000 });
      await frame.getByRole('button', { name: 'Add one' }).click();
      await expect(frame.getByTestId('count')).toHaveText('1');
      assert.equal(wasmRequests.length, 1, `Python needs the one ZIPP engine, once: ${wasmRequests.join(', ')}`);
      assert.deepEqual(errors, [], 'The browser must not report uncaught exceptions');
      console.log(`PASS ${order}: a .py bundle ran on index.html, state mirrored and a handler called`);
      await context.close();
      continue;
    }
    // A Python app that declares torch: the frame takes the engine from the parent as every app
    // does, and fetches ZIPP's torch package itself, once, from the copy FormLogic serves beside
    // the hosted runtime's core chunk — under the frame's own connect-src, which pins it to the
    // runtime's assets. The bytes it received are the package the installed release records.
    // Runs only when the installed Softn release ships the package; otherwise says so.
    if (order === 'torch-app') {
      const torch = primary.packages?.torch ?? null;
      if (!torch) {
        console.log(`skipped: installed Softn release has no torch package (${order})`);
        await context.close();
        continue;
      }
      const digests = new Map();
      context.on('response', response => {
        if (!/zipp[^/]*\.wasm(?:\?|$)/.test(response.url())) return;
        digests.set(response.url(), response.body().then(body => createHash('sha256').update(body).digest('hex')));
      });
      await page.goto(`${origin}/e2e/fixtures/zipp-sharing.html?logic=torch`);
      await page.getByRole('button', { name: 'Open app', exact: true }).click();
      await expect(page.locator('iframe')).toHaveAttribute('src', '/hosted-runtime/index.html');
      const frame = page.getByTestId('app-0').frameLocator('iframe');
      await expect(frame.getByTestId('total')).toHaveText('6.5', { timeout: 60_000 });
      const torchRequests = wasmRequests.filter(url => /zipp_torch[^/]*\.wasm/.test(url));
      const engineRequests = wasmRequests.filter(url => !torchRequests.includes(url));
      assert.equal(engineRequests.length, 1, `The app needs the one ZIPP engine, once: ${engineRequests.join(', ')}`);
      assert(engineRequests.every(url => !url.includes('/hosted-runtime/')), 'Hosted apps must reuse parent bytes for the engine');
      // A runtime that runs the site's own ZIPP (host-zipp/1) is given the torch package of that
      // ZIPP, in the site's ZIPP folder; one from before fetches the copy beside its core chunk.
      const torchAt = siteZipp ? `/zipp/${primary.sha256.slice(0, 12)}/zipp_torch.wasm` : '/hosted-runtime/assets/core-runtime/zipp_torch.wasm';
      assert.deepEqual(torchRequests.map(url => new URL(url).pathname), [torchAt], `torch is fetched once, from ${torchAt}: ${torchRequests.join(', ')}`);
      assert.equal(await digests.get(torchRequests[0]), torch.sha256, `the frame received the torch package the release records (${torch.sha256.slice(0, 12)})`);
      await expect(page.locator('iframe').first()).toHaveAttribute('sandbox', 'allow-scripts');
      assert.deepEqual(errors, [], 'The browser must not report uncaught exceptions');
      console.log(`PASS ${order}: a .py bundle declaring torch ran on index.html with the served torch package ${torch.sha256.slice(0, 12)}, fetched once from ${torchAt}`);
      await context.close();
      continue;
    }
    // An app whose owner chose the JavaScript-only build, on a shell that announces it: the frame
    // is handed the WEB VARIANT's bytes, while the page's own expression Worker keeps the primary.
    // Two engines, two downloads, two digests — read from the actual response bodies, never from
    // file names (both assets are called zipp_wasm_bg-<hash>.wasm). Runs only when the installed
    // Softn release ships the variant; otherwise says so, so a silent skip cannot pass for a run.
    if (order === 'web-variant-app') {
      if (!webVariant) {
        console.log(`skipped: installed Softn release has no zipp-web (${order})`);
        await context.close();
        continue;
      }
      const digests = new Map();
      context.on('response', response => {
        if (!/zipp[^/]*\.wasm(?:\?|$)/.test(response.url())) return;
        digests.set(response.url(), response.body().then(body => createHash('sha256').update(body).digest('hex')));
      });
      await page.goto(`${origin}/e2e/fixtures/zipp-sharing.html?engine=zipp-web`);
      await page.getByRole('button', { name: 'Open app', exact: true }).click();
      await expect(page.locator('iframe')).toHaveAttribute('src', '/hosted-runtime/index.html');
      const frame = page.getByTestId('app-0').frameLocator('iframe');
      await expect(frame.getByTestId('count')).toHaveText('0', { timeout: 60_000 });
      await frame.getByRole('button', { name: 'Add one' }).click();
      await expect(frame.getByTestId('count')).toHaveText('1');
      await frame.getByRole('button', { name: 'Check backend' }).click();
      await expect(frame.getByTestId('backend')).toHaveText('Connected');
      assert.equal(wasmRequests.length, 1, `The app alone needs one engine, the variant: ${wasmRequests.join(', ')}`);
      const [frameDigest] = await Promise.all([...digests.values()]);
      assert.equal(frameDigest, webVariant.sha256, 'the frame received the web variant');
      // The page's expression Worker is not on the variant: it fetches the primary, a second URL.
      await page.getByRole('button', { name: 'Evaluate expression' }).click();
      await expect(page.getByTestId('answer')).toHaveText('42', { timeout: 60_000 });
      assert.equal(wasmRequests.length, 2, `Two engines, two downloads: ${wasmRequests.join(', ')}`);
      assert.notEqual(wasmRequests[0], wasmRequests[1], 'two engines are two assets');
      const all = await Promise.all([...digests.values()]);
      assert.deepEqual(all.sort(), [primary.sha256, webVariant.sha256].sort(), `the Worker keeps the primary ${primary.sha256.slice(0, 12)} while the frame runs ${webVariant.sha256.slice(0, 12)}`);
      assert(wasmRequests.every(url => !url.includes('/hosted-runtime/')), 'Hosted apps must reuse parent bytes');
      await expect(page.locator('iframe').first()).toHaveAttribute('sandbox', 'allow-scripts');
      assert.deepEqual(errors, [], 'The browser must not report uncaught exceptions');
      // The negative, in the same shell: a .py bundle asked to run on zipp-web is refused by the
      // shell before configuration (the server would have clamped it; the fixture has no server).
      await page.goto(`${origin}/e2e/fixtures/zipp-sharing.html?engine=zipp-web&logic=python`);
      await page.getByRole('button', { name: 'Open app', exact: true }).click();
      await expect(page.getByRole('alert')).toContainText('could not load', { timeout: 60_000 });
      console.log(`PASS ${order}: the frame ran on the web variant ${webVariant.sha256.slice(0, 12)} while the expression Worker kept ${primary.sha256.slice(0, 12)}; a .py bundle on zipp-web was refused by the shell`);
      await context.close();
      continue;
    }
    await page.goto(`${origin}/e2e/fixtures/zipp-sharing.html`);
    await page.getByRole('button', { name: 'Open app', exact: true }).waitFor();
    assert.equal(wasmRequests.length, 0, 'Ordinary pages must not preload the engine');
    const evaluate = async () => {
      await page.getByRole('button', { name: 'Evaluate expression' }).click();
      await expect(page.getByTestId('answer')).toHaveText('42', { timeout: 60_000 });
    };
    const checkApp = async (id = 0) => {
      const frame = page.getByTestId(`app-${id}`).frameLocator('iframe');
      await expect(frame.getByTestId('count')).toHaveText('0', { timeout: 60_000 });
      await frame.getByRole('button', { name: 'Add one' }).click();
      await expect(frame.getByTestId('count')).toHaveText('1');
      return frame;
    };
    const openApp = async (id = 0) => {
      await page.getByRole('button', { name: 'Open app', exact: true }).click();
      return checkApp(id);
    };
    if (order === 'stale-host') {
      await page.getByRole('button', { name: 'Open app', exact: true }).click();
      await expect(page.getByRole('alert')).toContainText('out of date');
      assert.equal(wasmRequests.length, 0, 'An incompatible shell must not receive engine bytes');
    } else if (order === 'self-navigation') {
      await page.getByRole('button', { name: 'Open app', exact: true }).click();
      await expect(page.getByRole('alert')).toContainText('tried to navigate away');
      await expect(page.locator('iframe')).toHaveCount(0);
      assert.equal(wasmRequests.length, 0, 'A frame that left its runtime must not receive engine bytes');
    } else {
      if (order === 'download-retry') {
        await page.getByRole('button', { name: 'Evaluate expression' }).click();
        await expect(page.getByTestId('answer')).toContainText('Failed:');
        assert.equal(wasmRequests.length, 1);
      }
      let first;
      if (order === 'app-first') { first = await openApp(); await evaluate(); }
      else if (order === 'concurrent') {
        await page.getByRole('button', { name: 'Open and evaluate together' }).click();
        first = await checkApp();
        await expect(page.getByTestId('answer')).toHaveText('42', { timeout: 60_000 });
      }
      else { await evaluate(); first = await openApp(); }
      await first.getByRole('button', { name: 'Check backend' }).click();
      await expect(first.getByTestId('backend')).toHaveText('Connected');
      const second = await openApp(1);
      await second.getByRole('button', { name: 'Add one' }).click();
      await expect(second.getByTestId('count')).toHaveText('2');
      await expect(first.getByTestId('count')).toHaveText('1');
      await expect(page.locator('iframe').first()).toHaveAttribute('sandbox', 'allow-scripts');
      await page.getByRole('button', { name: 'Close apps' }).click();
      await expect(page.locator('iframe')).toHaveCount(0);
      await openApp();
      await evaluate();
      await page.getByRole('button', { name: 'Replace app source' }).click();
      const updated = page.getByTestId('app-0').frameLocator('iframe');
      await expect(updated.getByTestId('count')).toHaveText('10', { timeout: 60_000 });
      await updated.getByRole('button', { name: 'Add one' }).click();
      await expect(updated.getByTestId('count')).toHaveText('11');
      await updated.getByRole('button', { name: 'Check backend' }).click();
      await expect(updated.getByTestId('backend')).toHaveText('Connected');
      assert.equal(wasmRequests.length, order === 'download-retry' ? 2 : 1, `Unexpected WASM downloads: ${wasmRequests.join(', ')}`);
      assert(wasmRequests.every(url => !url.includes('/hosted-runtime/')), 'Hosted apps must reuse parent bytes');
    }
    assert.deepEqual(errors, [], 'The browser must not report uncaught exceptions');
    console.log(`PASS ${order}: ${wasmRequests.length} WASM request(s), isolated app state, real production runtime`);
    await context.close();
  }
} finally {
  await browser?.close();
  if (server) await new Promise(resolve => server.close(resolve));
  // output is the exact directory created by mkdtemp above, never a project dist.
  assert.equal(dirname(output), tmpdir());
  await rm(output, { recursive: true, force: true });
}
