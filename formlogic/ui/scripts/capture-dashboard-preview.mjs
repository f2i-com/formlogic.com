// Run npm run capture:dashboard-preview against a running UI. The browser only
// loads static assets from that origin. Every API request uses our sample workspace.
import { chromium } from '@playwright/test';
import assert from 'node:assert/strict';
import { mkdir, copyFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { fixture, forms, now, user } from './capture-fixtures/studio.mjs';

const origin = new URL(process.env.PREVIEW_ORIGIN || 'http://127.0.0.1:5173').origin;
const dashboard = new URL('../public/images/dashboard-demo/', import.meta.url);
const website = new URL('../public/images/docs/', import.meta.url);
const docs = new URL('../../../docs/images/', import.meta.url);
const screenshots = new URL('../public/screenshots/', import.meta.url);
for (const dir of [dashboard, website, docs, screenshots]) await mkdir(dir, { recursive: true });

const browser = await chromium.launch();

async function capture(path, { theme = 'dark', width = 1440, height = 900, signedIn = true } = {}, render) {
  const context = await browser.newContext({
    viewport: { width, height }, deviceScaleFactor: 2, reducedMotion: 'reduce', serviceWorkers: 'block',
    locale: 'en-US', timezoneId: 'UTC', colorScheme: theme,
  });
  try {
    const errors = [];
    await context.addInitScript(({ theme, userId, sidebarCollapsed }) => {
      localStorage.setItem('formlogic_storage_mode', 'api');
      localStorage.setItem('formlogic-forms', JSON.stringify({ state: { forms: [], storageMode: 'api', pendingDeletions: [] }, version: 0 }));
      localStorage.setItem(`formlogic_onboarding_dismissed:${userId}`, '1');
      localStorage.setItem('formlogic-ui-storage', JSON.stringify({ state: { theme, sidebarCollapsed }, version: 0 }));
    }, { theme, userId: user.id, sidebarCollapsed: path.startsWith('/flows') });
    await context.route('**/*', async route => {
      const url = new URL(route.request().url());
      if (url.origin !== origin) return route.abort();
      if (route.request().method() !== 'GET') {
        errors.push('Unexpected mutation: ' + url.pathname);
        return route.abort();
      }
      if (!url.pathname.startsWith('/api/')) return route.continue();
      if (!signedIn && url.pathname === '/api/auth/me') return route.fulfill({ status: 401, json: { message: 'Sign in' } });
      return route.fulfill({ json: fixture(url) });
    });
    const page = await context.newPage();
    page.on('pageerror', error => errors.push(error.message));
    await page.clock.setFixedTime(new Date(now));
    await page.goto(origin + path);
    const shot = async (dir, file, scale = 'device') => {
      await page.waitForLoadState('networkidle');
      await page.evaluate(() => document.fonts.ready);
      assert.deepEqual(errors, [], path);
      assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), path);
      await page.screenshot({
        path: fileURLToPath(new URL(file, dir)), scale, animations: 'disabled', caret: 'hide',
        ...(file.endsWith('.jpg') ? { type: 'jpeg', quality: 90 } : { type: 'png' }),
      });
    };
    await render(page, shot);
    console.log('Captured', path, theme, width + '×' + height);
  } finally {
    await context.close();
  }
}

const formId = forms[0].id;
try {
  for (const theme of ['light', 'dark']) {
    for (const [device, width] of [['desktop', 1440], ['mobile', 390]]) {
      await capture('/dashboard', { theme, width, height: 1000 }, async (page, shot) => {
        await page.getByRole('heading', { name: 'Home', exact: true }).waitFor();
        await page.getByText(/2 tables across your apps/).waitFor();
        // On a phone the other sections stay mounted behind their tabs.
        await page.locator('[aria-label="Response period"]').waitFor({ state: 'attached' });
        await page.getByText(forms[0].responseCount + ' total responses', { exact: true }).waitFor({ state: 'attached' });
        await page.getByRole('heading', { name: 'Build your way', exact: true }).waitFor();
        await page.getByText('Pottery classes', { exact: true }).first().waitFor();
        const name = `${device}-${theme}.jpg`;
        await shot(dashboard, name);
        if (theme === 'dark') {
          await copyFile(new URL(name, dashboard), new URL(`dashboard-${device}.jpg`, docs));
          if (device === 'desktop') await shot(screenshots, 'dashboard.png', 'css');
        }
      });
    }
  }
  await capture('/connect-ai', { height: 1000 }, async (page, shot) => {
    await page.getByRole('heading', { name: 'Your AI, ready in three steps' }).waitFor();
    await page.getByRole('heading', { name: 'How would you like to connect?' }).waitFor();
    await shot(website, 'connect-ai.jpg');
    await copyFile(new URL('connect-ai.jpg', website), new URL('connect-ai-desktop.jpg', docs));
  });
  await capture('/packs', { signedIn: false }, async (page, shot) => {
    await page.getByRole('heading', { name: 'SoftN Apps, Plugins & Templates' }).waitFor();
    await page.getByRole('link', { name: 'Event Management', exact: true }).first().waitFor();
    await shot(website, 'starter-apps.jpg');
    await copyFile(new URL('starter-apps.jpg', website), new URL('marketplace-catalog.jpg', docs));
    await shot(screenshots, 'marketplace.png', 'css');
  });
  // Keep full resolution for the repository and lighter copies for the website.
  const tour = [
    ['builder.png', '/builder/' + formId, page => page.getByRole('textbox', { name: 'Label', exact: true })],
    ['public-form.png', '/form/' + formId, page => page.getByRole('button', { name: 'Next', exact: true })],
    ['responses.jpg', '/responses/' + formId, page => page.getByRole('textbox', { name: 'Search responses' })],
    ['analytics.jpg', '/analytics/' + formId, page => page.getByRole('group', { name: 'Chart range' })],
    ['flows.jpg', '/flows?flow=enquiry-routing', page => page.locator('.react-flow__node').first()],
  ];
  for (const [file, path, ready] of tour) {
    const visitor = file === 'public-form.png';
    await capture(path, { signedIn: !visitor, theme: visitor ? 'light' : 'dark' }, async (page, shot) => {
      await ready(page).waitFor();
      if (file === 'flows.jpg') {
        await page.locator('.react-flow__node').nth(4).waitFor();
        await page.locator('.react-flow__edge').nth(4).waitFor();
        await page.getByText('form.submitted', { exact: true }).first().waitFor();
      }
      if (file === 'analytics.jpg') await page.getByText('Project type', { exact: true }).first().waitFor();
      if (file === 'responses.jpg') await page.getByText('Juniper Studio', { exact: true }).first().waitFor();
      await shot(docs, file);
      await shot(website, file, 'css');
      const png = visitor ? 'form-fill.png' : file.replace('.jpg', '.png');
      if (file.endsWith('.png')) await copyFile(new URL(file, website), new URL(png, screenshots));
      else await shot(screenshots, png, 'css');
    });
  }
} finally {
  await browser.close();
}
