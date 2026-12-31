import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';

test.use({ serviceWorkers: 'block', reducedMotion: 'reduce' });

const slug = 'fl-112-quarry-weighbridge-dockets';
const pack = {
  ...JSON.parse(readFileSync(new URL('../src/data/starter-catalog.json', import.meta.url), 'utf8'))[0],
  slug, id: 'softn-pack-' + slug, itemType: 'softn_app', bundledSoftnPack: true, demoEnabled: true,
  name: 'Quarry weighbridge and customer dockets for the NSW sample quarry',
  description: 'Verify active and voided dockets.', tags: ['quarry'], appCount: 2, formCount: 1,
  sourceVisibility: 'open', installation: { runtime: 'php', modes: ['bundle', 'softn_only', 'link_forms'], revision: 'v1' },
};

for (const width of [360, 390, 768, 1440]) {
  test(`Sample task and slow sandbox reset at ${width}px`, async ({ page }, testInfo) => {
    const theme = width === 390 || width === 1440 ? 'dark' : 'light';
    await page.setViewportSize({ width, height: 870 });
    await page.addInitScript(value => {
      if (window.top !== window) return;
      localStorage.setItem('formlogic-ui-storage', JSON.stringify({ state: { theme: value }, version: 0 }));
    }, theme);
    let starts = 0;
    let resets = 0;
    let proceed!: () => void;
    const paused = new Promise<void>(resolve => { proceed = resolve; });
    const demo = '/packs/catalog/' + slug + '/demo';
    await page.route('**/api/**', async route => {
      const path = new URL(route.request().url()).pathname.replace(/^.*\/api/, '');
      if (path === '/auth/me') return route.fulfill({ status: 401, json: { message: 'Sign in' } });
      if (path === '/packs/catalog/' + slug) return route.fulfill({ json: { pack } });
      if (path === demo + '/session') {
        const token = 'fixture-' + ++starts;
        await paused;
        return route.fulfill({ json: {
          slug, token, expiresAt: new Date(Date.now() + 1_800_000).toISOString(), seedStatus: 'ready',
          renderMode: 'sandbox_web', hasBackend: true, backendRuntime: 'php',
          framePath: '/api' + demo + '/frame/' + token + '/',
        } });
      }
      if (path === demo + '/reset') {
        resets++;
        return route.fulfill({ status: 410, json: { message: 'Expired' } });
      }
      if (path.startsWith(demo + '/frame/')) {
        return route.fulfill({ contentType: 'text/html', body: '<main style="height:1200px">Sample only · 100 t<button style="display:block;margin-top:900px">Review</button></main>' });
      }
      return route.fulfill({ json: { apps: [], forms: [], ratings: [], notices: [], installations: [], packs: [] } });
    });
    await page.goto('/packs/' + slug);
    const sandbox = page.getByRole('region', { name: 'Interactive live sandbox' });
    const launch = sandbox.getByRole('button', { name: 'Launch Live Sandbox' });
    await expect(launch).toBeVisible();
    expect(starts).toBe(0);
    await expect(sandbox.locator('iframe')).toHaveCount(0);
    await launch.focus();
    await page.keyboard.press('Enter');
    await expect(sandbox.getByRole('button', { name: 'Starting Sandbox…' })).toBeDisabled();
    proceed();
    const reset = sandbox.getByRole('button', { name: 'Reset sandbox' });
    const options = sandbox.getByRole('button', { name: 'Preview options', exact: true });
    const frame = sandbox.locator('iframe');
    await expect.poll(() => frame.boundingBox()).toEqual({ x: 0, y: 0, width, height: 870 });
    await options.click();
    await expect(reset).toBeVisible();
    const task = sandbox.getByRole('button', { name: /Try a task/ });
    await task.focus();
    await page.keyboard.press('Space');
    await expect(sandbox.getByRole('status')).toContainText('100 t active');
    await expect(sandbox.getByRole('link', { name: 'Install your own copy' })).toHaveAttribute('href', '#install-app');
    await expect(page.locator('#install-app')).toHaveCount(1);
    await expect(sandbox.frameLocator('iframe').getByText('Sample only', { exact: false })).toBeVisible();
    await expect.poll(() => sandbox.evaluate(node => node.scrollWidth <= node.clientWidth + 1)).toBe(true);
    await sandbox.scrollIntoViewIfNeeded();
    await sandbox.screenshot({ path: testInfo.outputPath(`sandbox-${width}.png`) });
    await sandbox.getByRole('button', { name: 'Dismiss task' }).press('Enter');
    await expect(reset).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(sandbox.locator('iframe')).toHaveAttribute('src', /fixture-2/);
    await options.click();
    await expect(reset).toBeEnabled();
    await page.keyboard.press('Escape');
    await expect(options).toBeFocused();
    expect([starts, resets]).toEqual([2, 1]);
    const inner = sandbox.frameLocator('iframe').getByRole('button', { name: 'Review' });
    await inner.focus();
    await expect(inner).toBeFocused();
    await expect.poll(() => inner.evaluate(el => el.ownerDocument.defaultView!.scrollY)).toBeGreaterThan(0);
    const content = sandbox.frameLocator('iframe').locator('body');
    await content.evaluate(body => { body.dataset.draft = 'still here'; });
    await sandbox.getByRole('button', { name: 'Exit full screen' }).click();
    await expect(content).toHaveAttribute('data-draft', 'still here');
    await sandbox.getByRole('button', { name: 'Full screen', exact: true }).click();
    await expect.poll(() => frame.boundingBox()).toEqual({ x: 0, y: 0, width, height: 870 });
    await expect(content).toHaveAttribute('data-draft', 'still here');
    expect([starts, resets]).toEqual([2, 1]);
    await page.evaluate(() => { document.documentElement.style.fontSize = '200%'; });
    await expect.poll(() => sandbox.evaluate(node => node.scrollWidth <= node.clientWidth + 1)).toBe(true);
    expect(await page.pageErrors()).toEqual([]);
  });
}

test('an app that ships as TypeScript runs in the preview', async ({ page }) => {
  // The page as MarketplaceSandboxService serves it (testAnAppShippedAsTypeScriptIsServedWithWhatRunsIt), under
  // the frame's own policy, with the script the site's build wrote.
  const script = readFileSync(new URL('../../backend/resources/source-app-preview.js', import.meta.url), 'utf8');
  const source = JSON.stringify({ entries: ['app/main.tsx'], files: {
    'app/main.tsx': `import React from 'react';\nimport { createRoot } from 'react-dom/client';\nimport { Counter } from './Counter';\ncreateRoot(document.getElementById('root')!).render(<React.StrictMode><Counter start={2} /></React.StrictMode>);`,
    'app/Counter.tsx': `import { useState } from 'react';\nimport type { Props } from './types';\nimport './look.css';\nexport function Counter<T extends Props>({ start }: T) { const [n, setN] = useState<number>(start); return <button onClick={() => setN(v => v + 1)}>{"Loads: " + n}</button>; }`,
    'app/types.ts': 'export interface Props { start: number }',
  } }).replaceAll('<', '\\u003C');
  const demo = '/packs/catalog/' + slug + '/demo';
  const framePath = '/api' + demo + '/frame/source/';
  await page.route('**/api/**', async route => {
    const url = new URL(route.request().url());
    const path = url.pathname.replace(/^.*\/api/, '');
    if (path === '/auth/me') return route.fulfill({ status: 401, json: { message: 'Sign in' } });
    if (path === '/packs/catalog/' + slug) return route.fulfill({ json: { pack } });
    if (path === demo + '/session') return route.fulfill({ json: {
      slug, token: 'source', frameSignal: 1, expiresAt: new Date(Date.now() + 1_800_000).toISOString(), seedStatus: 'ready',
      renderMode: 'sandbox_web', hasBackend: true, backendRuntime: 'php', framePath,
    } });
    if (path.endsWith('/__fl_source_app.js')) return route.fulfill({ contentType: 'text/javascript', body: script });
    if (path.endsWith('/app/look.css')) return route.fulfill({ contentType: 'text/css', body: 'button { letter-spacing: 3px }' });
    if (path.startsWith(demo + '/frame/')) {
      const own = url.origin + framePath;
      return route.fulfill({
        contentType: 'text/html',
        headers: { 'Content-Security-Policy': `sandbox allow-scripts allow-forms; default-src 'none'; script-src ${own} 'unsafe-inline'; style-src ${own} 'unsafe-inline'; base-uri ${own}` },
        body: `<!doctype html><html><head><base href="${framePath}"></head><body><div id="root"></div><script type="application/json" id="fl-source-app">${source}</script><script defer src="__fl_source_app.js"></script></body></html>`,
      });
    }
    return route.fulfill({ json: { apps: [], forms: [], ratings: [], notices: [], installations: [], packs: [] } });
  });
  await page.goto('/packs/' + slug);
  await page.getByRole('button', { name: 'Launch Live Sandbox' }).click();
  const button = page.frameLocator('iframe').getByRole('button', { name: /^Loads:/ });
  await expect(button).toHaveText('Loads: 2');
  await button.click();
  await expect(button).toHaveText('Loads: 3');
  await expect(button).toHaveCSS('letter-spacing', '3px');
  expect(await page.pageErrors()).toEqual([]);
});
