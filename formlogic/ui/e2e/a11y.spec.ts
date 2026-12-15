// Audit FL-29 — automated accessibility smoke over the golden-path surfaces.
//
// Axe (via @axe-core/playwright) scans each page for WCAG A/AA violations of
// the serious/critical impact tiers; any hit FAILS the run with the offending
// nodes named. Moderate/minor findings are reported to the console without
// failing (burn-down visibility, no blind churn). Runs with the normal E2E
// stack (live app + seeded test account) on every configured browser project.
import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Page } from '@playwright/test';

const API = process.env.E2E_API_URL || 'http://api.formlogic.local';
const EMAIL = process.env.E2E_EMAIL || 'test@example.com';
const PASSWORD = process.env.E2E_PASSWORD || 'password123';

// The app's service worker registers with autoUpdate: on a first visit it installs, takes control
// and reloads the page, a second or two after sign-in. A page.evaluate running then loses its
// execution context ("Execution context was destroyed"). These scans are of the pages, not of
// offline caching, so the worker is kept out of them.
test.use({ serviceWorkers: 'block' });

// The app's theme is the persisted uiStore value (default 'dark'); nothing derives it from
// prefers-color-scheme. Seed the store so a surface can be scanned under BOTH palettes —
// a dark-only scan let gray-400-on-white copy through for weeks.
async function setTheme(page: Page, theme: 'light' | 'dark') {
  const seed = (t: 'light' | 'dark') => {
    const key = 'formlogic-ui-storage';
    const raw = localStorage.getItem(key);
    const parsed = raw ? JSON.parse(raw) : { state: {}, version: 0 };
    parsed.state = { ...(parsed.state ?? {}), theme: t };
    localStorage.setItem(key, JSON.stringify(parsed));
  };
  // A pending store update on the current page can overwrite localStorage before
  // navigation. Seed again before the next document hydrates, then assert its palette.
  await page.addInitScript(seed, theme);
  await page.evaluate(seed, theme);
}

// Give the dashboard its forms and activity sections even on a fresh CI account.
async function ensureOwnsAForm(page: Page) {
  await page.evaluate(async ({ API }) => {
    const m = document.cookie.match(/(?:^|;\s*)formlogic_csrf=([^;]*)/);
    const token = m ? decodeURIComponent(m[1]) : '';
    const headers = { 'Content-Type': 'application/json', 'X-CSRF-Token': token };
    const list = await fetch(API + '/api/forms?limit=1', { credentials: 'include', headers })
      .then((r) => r.json())
      .catch(() => null);
    const forms = Array.isArray(list?.forms) ? list.forms : Array.isArray(list) ? list : [];
    if (forms.length > 0) return;
    const res = await fetch(API + '/api/forms', {
      method: 'POST',
      credentials: 'include',
      headers,
      body: JSON.stringify({
        title: 'a11y fixture form',
        status: 'draft',
        fields: [{ id: 'note', type: 'short_text', label: 'Note', required: false, properties: {}, order: 0 }],
      }),
    });
    if (!res.ok) throw new Error(`could not create the a11y fixture form: HTTP ${res.status}`);
  }, { API });
}

async function login(page: Page) {
  await page.goto('/login');
  await page.locator('input[type="email"]').fill(EMAIL);
  await page.locator('input[type="password"]').fill(PASSWORD);
  await page.getByRole('button', { name: /sign ?in|log ?in/i }).click();
  await page.waitForURL((url) => !url.pathname.startsWith('/login'), { timeout: 20_000 });
}

async function expectNoSeriousViolations(page: Page, surface: string, scope?: string) {
  // `scope` limits the scan to one region. A modal opens ON TOP of a page, so an unscoped
  // scan attributes that page's pre-existing findings to the modal — which both blames the
  // wrong surface and lets a real modal defect hide in the noise.
  // Measure the AT-REST page. Buttons and cards carry `transition-all`, the theme class is
  // applied after first paint, and lists fade in — axe sampling mid-transition reads an
  // intermediate colour and reports a contrast failure that does not exist at rest (a
  // one-in-N flake on the forms list, reliably on a slow CI runner). Freeze CSS transitions
  // and animations, then let two frames settle. framer-motion animates inline styles, so
  // the opacity wait below still covers modal fade-ins.
  await page.addStyleTag({
    content: '*, *::before, *::after { transition: none !important; animation: none !important; }',
  });
  await page.evaluate(() => new Promise<void>((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => resolve()))));
  let builder = new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']);
  if (scope) {
    builder = builder.include(scope);
    // Modals fade in (Modal.tsx: opacity 0 → 1 over 150 ms). A scan that starts mid-fade
    // measures text blended with the backdrop and reports colour-contrast failures that do
    // not exist at rest — seen on a slow CI runner, never locally. Wait until the scoped
    // region and every ancestor are fully opaque before measuring.
    await page.waitForFunction(
      (selector) => {
        let el = document.querySelector(selector) as HTMLElement | null;
        if (!el) return false;
        for (; el; el = el.parentElement) {
          if (getComputedStyle(el).opacity !== '1') return false;
        }
        return true;
      },
      scope,
      { timeout: 10_000 }
    );
  }
  const results = await builder.analyze();
  const blocking = results.violations.filter(
    (violation) => violation.impact === 'serious' || violation.impact === 'critical'
  );
  const advisory = results.violations.filter(
    (violation) => violation.impact !== 'serious' && violation.impact !== 'critical'
  );
  for (const violation of advisory) {
    console.log(
      `[a11y advisory] ${surface}: ${violation.id} (${violation.impact}) × ${violation.nodes.length}`
    );
  }
  expect(
    blocking.map((violation) => ({
      id: violation.id,
      impact: violation.impact,
      help: violation.help,
      // failureSummary names the measured colours and ratio — without it a contrast
      // finding costs a CI round-trip per node to understand.
      nodes: violation.nodes.slice(0, 3).map((node) => ({ target: node.target, why: node.failureSummary })),
    })),
    `${surface} must have no serious/critical WCAG A/AA violations`
  ).toEqual([]);
}

test.describe('accessibility smoke (axe)', () => {
  test('login page', async ({ page }) => {
    await page.goto('/login');
    await page.locator('input[type="email"]').waitFor();
    await expectNoSeriousViolations(page, 'login');
  });

  test('dashboard', async ({ page }) => {
    await login(page);
    await ensureOwnsAForm(page);
    await page.goto('/');
    await page.getByRole('main').waitFor();
    const sections = page.getByRole('group', { name: 'Home sections', exact: true });
    const forms = page.getByRole('heading', { name: 'My forms', exact: true });
    await forms.or(sections).first().waitFor();
    await page.waitForLoadState('networkidle');
    if (await sections.isVisible()) {
      // Narrow dashboards expose only one section at a time to assistive technology.
      for (const [label, region] of [['Apps', 'Your apps'], ['Forms', 'My forms'], ['Activity', 'Recent activity']]) {
        const button = sections.getByRole('button', { name: label, exact: true });
        if (label === 'Apps' && !(await button.count())) continue;
        await button.click();
        await expect(button).toHaveAttribute('aria-pressed', 'true');
        await expect(page.getByRole('region', { name: region, exact: true })).toBeVisible();
        await expectNoSeriousViolations(page, `dashboard (${label})`);
      }
    } else {
      await expect(forms).toBeVisible();
      await expectNoSeriousViolations(page, 'dashboard');
    }
  });

  for (const theme of ['dark', 'light'] as const) {
    test(`first-run welcome (${theme})`, async ({ page }) => {
      // Other specs share this account and create forms. Keep the empty-account
      // presentation deterministic without deleting anyone's data. Scan the welcome
      // separately so a late first-run fade cannot race the dashboard scan.
      await page.route(/\/api\/forms(?:\?[^#]*)?$/, route => route.fulfill({
        json: { forms: [], count: 0 },
      }));
      // The welcome is for an account with neither a form nor an app: an owner who hosts apps
      // and has no forms is no newcomer. The shared account's apps are held back the same way.
      await page.route(/\/api\/apps(?:\?[^#]*)?$/, route => route.request().method() === 'GET'
        ? route.fulfill({ json: { apps: [], count: 0 } })
        : route.continue());
      await login(page);
      await page.waitForLoadState('networkidle');
      await setTheme(page, theme);
      await page.goto('/');
      await page.getByRole('dialog', { name: 'Welcome to FormLogic 👋' }).waitFor();
      await expect(page.locator('html')).toHaveClass(theme === 'dark' ? /\bdark\b/ : /^(?!.*\bdark\b)/);
      await expectNoSeriousViolations(page, `first-run welcome (${theme})`, '[role="dialog"]');
      await page.getByRole('button', { name: "I'll explore on my own" }).click();
      await expect(page.getByRole('dialog')).toBeHidden();
    });
  }

  test('settings (switches, modals, AI card)', async ({ page }) => {
    test.setTimeout(90_000);
    await login(page);
    await page.goto('/settings');
    await page.getByRole('main').waitFor();
    await expectNoSeriousViolations(page, 'settings');
  });

  test('forms list', async ({ page }) => {
    await login(page);
    await page.goto('/forms');
    await page.getByRole('main').waitFor();
    await expectNoSeriousViolations(page, 'forms');
  });

  test('flows workspace', async ({ page }) => {
    await login(page);
    await page.goto('/flows');
    await page.getByRole('main').waitFor();
    await expectNoSeriousViolations(page, 'flows');
  });

  // MKT-606: the Install Center. Scanned at the surfaces where someone actually decides to
  // install something — a review a screen-reader user cannot follow is not a review.
  test('marketplace gallery', async ({ page }) => {
    await login(page);
    const facetsReady = page.waitForResponse(response => response.url().includes('/packs/catalog/facets') && response.ok());
    await page.goto('/packs');
    const facets = await (await facetsReady).json();
    await page.getByRole('heading', { level: 1 }).first().waitFor({ timeout: 20_000 });
    const picker = page.getByRole('combobox', { name: 'Category', exact: true });
    await expect(picker).toBeVisible();
    // Wait for the loaded category labels and counts before scanning the gallery.
    for (const category of facets.categories ?? facets.data?.categories ?? []) {
      const option = picker.getByRole('option', { name: `${category.name} (${category.count})`, exact: true });
      await expect(option).toHaveAttribute('value', category.name);
    }
    await expect(page.getByRole('status', { name: 'Loading marketplace' })).toBeHidden();
    await expectNoSeriousViolations(page, 'marketplace gallery');
  });

  for (const theme of ['dark', 'light'] as const) {
  test(`packs modal — marketplace and installed tabs (${theme})`, async ({ page }) => {
    test.setTimeout(90_000);
    await login(page);
    await ensureOwnsAForm(page);
    await setTheme(page, theme);
    await page.goto('/');
    await page.getByRole('main').waitFor();
    // Let the dashboard settle after loading forms and apps.
    await page.waitForLoadState('networkidle');
    await page.getByRole('main').getByRole('button', { name: /^(Shortcuts|More)$/ }).click();
    const shortcuts = page.getByRole('dialog', { name: 'Home shortcuts' });
    await shortcuts.getByRole('button', { name: 'Start from a template', exact: true }).click();
    await expect(shortcuts).toBeHidden();
    // The catalog grid is a list of buttons; scan it before switching tabs.
    await page.getByRole('button', { name: /^Installed/ }).first().waitFor({ timeout: 20_000 });
    await expectNoSeriousViolations(page, `packs modal (marketplace, ${theme})`, '[role="dialog"]');

    await page.getByRole('button', { name: /^Installed/ }).first().click();
    await page.waitForTimeout(600);
    await expectNoSeriousViolations(page, `packs modal (installed, ${theme})`, '[role="dialog"]');

    // The extension detail panel carries the review content — slots, grants, dependencies.
    const details = page.getByRole('button', { name: /^Details$/ });
    if ((await details.count()) > 0) {
      await details.first().click();
      await page.getByText('Contributed flow nodes').first().waitFor({ timeout: 10_000 });
      await expectNoSeriousViolations(page, `packs modal (extension details, ${theme})`, '[role="dialog"]');
    }
  });
  }
});
