import { expect, test, type Page } from '@playwright/test';

test.use({ serviceWorkers: 'block', reducedMotion: 'reduce' });

const user = { id: 'workspace-review', email: 'alex@example.test', name: 'Alex Morgan', mfaEnabled: true };
const updatedAt = '2026-01-15T12:00:00Z';
const dates = { createdAt: '2026-01-01T12:00:00Z', updatedAt };
const forms = [
  { id: 'booking', title: 'Workshop booking', status: 'published', responseCount: 12 },
  { id: 'feedback', title: 'Customer feedback', status: 'published', responseCount: 0 },
  { id: 'draft', title: 'Volunteer registration', status: 'draft', responseCount: 0 },
].map(form => ({ ...form, ...dates, settings: {}, fields: [] }));
const portal = 'Workshop portal';
const studio = 'Art studio and community exhibition bookings for visiting artists';
const apps = [
  { id: 'portal', slug: 'workshops', name: portal, settings: {}, formCount: 1 },
  { id: 'studio', slug: 'art-studio', name: studio, settings: { softnApp: true }, formCount: 0 },
].map(app => ({ ...app, ...dates, ownerId: user.id, isOwner: true, role: 'owner', status: 'published', navConfig: [] }));

// One form belongs to the portal. The two standalone forms let us verify that
// searching across apps and clearing the search restore the right scope.
const responses: Record<string, unknown> = {
  '/auth/me': { user },
  '/health': { status: 'ok', plans: { paymentsEnabled: false, siteAiEnabled: false } },
  '/forms': { forms, count: forms.length },
  '/apps': { apps, count: apps.length },
  '/apps/summary': { apps: {
    portal: { softn: false, installed: false, members: 4 },
    studio: { softn: true, installed: true, version: 3, backend: true, tables: 2, bytes: 28672, domain: 'studio.example.test' },
  } },
  '/apps/portal/forms': { forms: [{ formId: 'booking' }] },
  '/dashboard/activity': { activity: Object.fromEntries(forms.map(form => [
    form.id, { totalResponses: form.responseCount, responsesByDate: [] },
  ])) },
  '/forms/booking/responses': { responses: [{ id: 'submission', formId: 'booking', submittedAt: updatedAt }], count: 12 },
};

async function expectPageFits(page: Page) {
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
}

test.afterEach(async ({ page }) => {
  expect(await page.pageErrors()).toEqual([]);
});

for (const { width, theme } of [{ width: 1440, theme: 'dark' }, { width: 390, theme: 'light' }]) {
  test.describe(`Workspace navigation at ${width}px`, () => {
    const phone = width === 390;
    test.beforeEach(async ({ page }) => {
      await page.setViewportSize({ width, height: 900 });
      await page.addInitScript(({ theme, userId }) => {
        localStorage.setItem('formlogic_storage_mode', 'api');
        localStorage.setItem('formlogic-forms', JSON.stringify({ state: { forms: [], storageMode: 'api', pendingDeletions: [] }, version: 0 }));
        localStorage.setItem('formlogic_onboarding_dismissed:' + userId, '1');
        localStorage.setItem('formlogic-ui-storage', JSON.stringify({ state: { theme }, version: 0 }));
      }, { theme, userId: user.id });
      await page.route('**/api/**', async route => {
        const path = new URL(route.request().url()).pathname.replace(/^.*\/api\//, '/');
        // Never fall through to a live session, even for unexpected writes.
        if (route.request().method() !== 'GET') return route.fulfill({ status: 405 });
        return route.fulfill({ json: responses[path] ?? { installations: [], notices: [] } });
      });
      await page.goto('/dashboard');
      await expect(page.getByRole('heading', { name: 'Home', exact: true })).toBeVisible();
      await expect(page.getByRole('region', { name: 'Your apps' })).toContainText('2 tables across your apps');
      await expectPageFits(page);
    });

    test('Home opens the app library with sorting, type filters and domain search', async ({ page }) => {
      const homeApps = page.getByRole('region', { name: 'Your apps' });
      await expect(homeApps.getByRole('link', { name: /^Art studio/ })).toHaveAttribute('href', '/apps/studio/web');
      await expect(homeApps.getByRole('button', { name: /^Remove / })).toHaveCount(0);
      await homeApps.getByRole('button', { name: 'View all apps' }).click();
      await expect(page).toHaveURL(/\/apps$/);

      const main = page.getByRole('main');
      const webApp = main.getByRole('link', { name: /^Art studio/ });
      const formsApp = main.getByRole('link', { name: /^Workshop portal/ });
      await expect(formsApp).toHaveAttribute('href', '/apps/portal/studio');
      if (phone) {
        await main.getByRole('combobox', { name: 'Sort by' }).selectOption('name');
      } else {
        await main.getByRole('button', { name: 'App', exact: true }).press('Enter');
        await expect(main.getByRole('columnheader', { name: 'App', exact: true })).toHaveAttribute('aria-sort', 'ascending');
      }
      await main.getByRole('button', { name: 'Cards', exact: true }).click();
      await expect(main.getByRole('article').getByRole('heading')).toHaveText([studio, portal]);
      await expectPageFits(page);

      const kind = main.getByRole('group', { name: 'App type' });
      await kind.getByRole('button', { name: 'Web apps' }).click();
      await expect(page).toHaveURL(/\/apps\?kind=web$/);
      // Reopening a filtered library should preserve the URL filter and saved view.
      await page.reload();
      await expect(main.getByRole('button', { name: 'Cards', exact: true })).toHaveAttribute('aria-pressed', 'true');
      await expect(webApp).toBeVisible();
      await expect(formsApp).toHaveCount(0);
      await kind.getByRole('button', { name: 'All kinds' }).click();
      await expect(formsApp).toBeVisible();

      const search = main.getByRole('searchbox', { name: /Search apps by name/ });
      if (!phone) {
        await page.keyboard.press('/');
        await expect(search).toBeFocused();
      }
      await search.fill('studio.example.test');
      await expect(formsApp).toHaveCount(0);
      await expect(webApp).toBeVisible();
      await search.press('Escape');
      await expect(formsApp).toBeVisible();
      await expect(page).toHaveURL(/\/apps$/);
      await expectPageFits(page);
    });

    test('Home opens Forms and a search finds a form inside an app', async ({ page }) => {
      const panels = page.getByRole('group', { name: 'Home sections' });
      if (phone) await panels.getByRole('button', { name: 'Activity' }).click();
      const activity = page.getByRole('region', { name: 'Recent activity' });
      await expect(activity.getByRole('button', { name: /Workshop booking/ })).toBeVisible();
      if (phone) await panels.getByRole('button', { name: 'Forms' }).click();
      const homeForms = page.getByRole('region', { name: 'My forms' });
      await expect(homeForms.getByRole('link', { name: /Open Workshop booking/ })).toBeVisible();
      await homeForms.getByRole('button', { name: /View all/ }).click();
      await expect(page).toHaveURL(/\/forms$/);

      const main = page.getByRole('main');
      const booking = main.getByRole('link', { name: /Open Workshop booking/ });
      await expect(main.getByRole('heading', { name: /Standalone forms/ })).toBeVisible();
      await expect(booking).toHaveCount(0);
      const drafts = main.getByRole('tab', { name: /Drafts/ });
      await drafts.click();
      await expect(main.getByRole('link', { name: /Open Volunteer registration/ })).toBeVisible();
      await expect(main.getByRole('link', { name: /Open Customer feedback/ })).toHaveCount(0);
      const search = main.getByRole('textbox', { name: 'Search forms and apps' });
      await search.fill('booking');
      await expect(booking).toHaveAttribute('href', '/builder/booking');
      await expectPageFits(page);
      await search.press('Escape');
      await expect(drafts).toHaveAttribute('aria-selected', 'true');
      await expect(booking).toHaveCount(0);

      await main.getByRole('button', { name: /Workshop portal/ }).click();
      await expect(booking).toBeVisible();
      await main.getByRole('button', { name: 'List view' }).click();
      await expect(main.getByRole('link', { name: 'Workshop booking', exact: true })).toHaveAttribute('href', '/responses/booking');
      await expectPageFits(page);
      await main.getByRole('navigation', { name: 'Breadcrumb' }).getByRole('button', { name: 'Forms' }).click();
      await expect(main.getByRole('heading', { name: /Standalone forms/ })).toBeVisible();
      await page.getByRole('navigation', { name: 'Workspace', exact: true }).getByRole('link', { name: 'Home', exact: true }).click();
      await expect(page.getByRole('heading', { name: 'Home', exact: true })).toBeVisible();
    });
  });
}
