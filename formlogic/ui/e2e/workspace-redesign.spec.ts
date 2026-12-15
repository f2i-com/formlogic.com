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
  '/trash': { items: [
    { id: 'flow', kind: 'flow', name: 'Notify guests', daysRemaining: 27 },
    { id: 'form', kind: 'form', name: 'Workshop invitation', daysRemaining: 2 },
    { id: 'app', kind: 'app', name: 'Workshop portal', daysRemaining: 9 },
  ].map(item => ({ ...item, deletedAt: updatedAt, status: 'trashed', meta: {}, sizeBytes: 1024 })) },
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

    if (phone) test('Chat opens and restores from the phone bar without a floating button covering content', async ({ page }) => {
      await page.setViewportSize({ width: 320, height: 844 });
      const nav = page.getByRole('navigation', { name: 'Workspace', exact: true });
      const chat = page.getByRole('dialog', { name: 'Site chat' });
      await expect(page.getByRole('button', { name: 'Open chat' })).toHaveCount(1);
      await nav.getByRole('button', { name: 'Open chat' }).click();
      await expect(chat).toBeVisible();
      await nav.getByRole('button', { name: 'Minimize chat' }).click();
      await expect(chat).toBeHidden();
      await nav.getByRole('button', { name: 'Restore chat' }).click();
      await expect(chat).toBeVisible();
      await expectPageFits(page);
    });

    test('Review a filtered page of responses, find answers and inspect the records behind an analytics total', async ({ page }) => {
      const fields = ['First name', 'Last name', 'Notes', 'City', 'Phone', 'Reference', 'Venue', 'Team'].map((label, order) => ({
        id: label.toLowerCase(), label, type: 'short_text', properties: {}, order,
      }));
      const form = { ...forms[0], fields, responseCount: 28 };
      const records = await page.evaluate(() => Array.from({ length: 28 }, (_, i) => {
        const date = new Date();
        date.setDate(date.getDate() - i);
        date.setHours(12, 0, 0, 0);
        return {
          id: 'r' + i, formId: 'booking', status: 'approved', submittedAt: date.toISOString(), metadata: {},
          answers: { 'first name': 'Kim', 'last name': 'Reed', notes: 'Session ' + i, team: 'Blue group' },
        };
      }));
      await page.route(/\/api\/forms\/booking(?:[/?]|$)/, async route => {
        if (route.request().method() !== 'GET') return route.fulfill({ status: 405 });
        const path = new URL(route.request().url()).pathname.split('/booking')[1];
        if (!path) return route.fulfill({ json: { form } });
        if (path === '/analytics') return route.fulfill({ json: { analytics: { totalResponses: records.length, totalStarts: 0 } } });
        if (path === '/responses') return route.fulfill({ json: { responses: records, count: records.length } });
        if (/^\/responses\/r\d+$/.test(path)) return route.fulfill({ json: { response: records.find(row => path.endsWith('/' + row.id)) } });
        return route.fallback();
      });
      await page.goto('/responses/booking');
      const main = page.getByRole('main');
      const search = main.getByLabel('Search responses');
      await expect(search).toBeVisible();
      await page.keyboard.press('/');
      await expect(search).toBeFocused();
      await search.pressSequentially('session', { delay: 5 });
      await main.getByLabel('Filter by status').selectOption('approved');
      await main.getByRole('button', { name: 'Fields', exact: true }).click();
      const picker = page.getByRole('dialog', { name: 'Choose preview fields' });
      await picker.getByRole('button', { name: 'Clear selection' }).click();
      await picker.getByLabel('Find a field').fill('team');
      await picker.getByRole('checkbox', { name: 'Team' }).check();
      await picker.getByRole('button', { name: 'Apply fields' }).click();
      await main.getByRole('button', { name: 'Next page' }).click();
      await expect(main.getByRole('region', { name: 'Responses, page 2 of 2' })).toBeVisible();
      await main.getByRole('button', { name: /View response details/ }).first().click();
      await expect(main.getByRole('heading', { name: 'Kim Reed' })).toBeVisible();
      expect(await page.evaluate(() => JSON.stringify(history.state))).not.toContain('session');
      await main.getByLabel('Hide empty').check();
      await main.getByLabel('Find a field or answer').fill('ession 25');
      await expect(main.getByText('1 of 4 fields', { exact: true })).toBeVisible();
      await main.getByRole('button', { name: 'Next record' }).click();
      await expect(main.getByText('Session 26', { exact: true })).toBeVisible();
      await expect(main.getByLabel('Hide empty')).toBeChecked();
      await main.getByRole('button', { name: 'Back', exact: true }).click();
      await expect(search).toHaveValue('session');
      await expect(main.getByLabel('Filter by status')).toHaveValue('approved');
      await expect(main.getByRole('region', { name: 'Responses, page 2 of 2' })).toContainText('Blue group');
      await expect(main.getByRole('button', { name: /View response details/ }).nth(1)).toBeFocused();
      await main.getByRole('link', { name: 'Analytics', exact: true }).click();
      await main.getByRole('button', { name: 'Last 14 days' }).click();
      await main.getByRole('button', { name: 'View 14 responses' }).click();
      await expect(search).toHaveValue('');
      await expect(main.getByLabel('Filter by submission date')).toHaveValue('14');
      await expect(main.getByText('14 of 28 responses')).toBeVisible();
      await page.goBack();
      await expect(main.getByRole('button', { name: 'Last 14 days' })).toHaveAttribute('aria-pressed', 'true');
      await main.getByRole('button', { name: 'Show data table' }).click();
      await main.getByRole('button', { name: /View 1 response on/ }).first().click();
      await expect(main.getByText('1 of 28 responses', { exact: true })).toBeVisible();
      await expectPageFits(page);
      await main.getByRole('button', { name: 'Clear filters' }).click();
      await expect(main.getByLabel('Filter by submission date')).toHaveValue('all');
    });

    test('Workspace search finds apps and forms together and opens a page from the keyboard', async ({ page }) => {
      if (phone) {
        await page.getByRole('button', { name: /User menu/ }).click();
        await page.getByRole('button', { name: 'Search workspace' }).click();
      } else {
        await page.keyboard.press('Control+k');
      }
      const dialog = page.getByRole('dialog', { name: 'Search workspace' });
      const input = dialog.getByRole('combobox');
      await expect(input).toBeFocused();
      await input.fill('workshop');
      const matches = dialog.getByRole('option');
      await expect(matches).toHaveCount(2);
      await expect(matches.first()).toContainText(portal);
      await input.press('ArrowDown');
      await expect(dialog.getByRole('option', { selected: true })).toContainText('Workshop booking');
      await dialog.getByRole('button', { name: 'Forms', exact: true }).click();
      await expect(matches).toHaveCount(1);
      await expect(input).toBeFocused();
      await input.fill('No such name');
      await expect(dialog.getByRole('status')).toContainText('No results');
      await input.press('Escape');
      await expect(dialog).toHaveCount(0);
      await page.keyboard.press('Control+k');
      await dialog.getByRole('button', { name: 'Pages' }).click();
      await input.fill('forms');
      await expectPageFits(page);
      await input.press('Enter');
      await expect(page).toHaveURL(/\/forms$/);
      await expect(dialog).toHaveCount(0);
    });

    test('Recycle bin combines name and type filters and sorts by time remaining', async ({ page }) => {
      await page.goto('/trash');
      const rows = page.getByRole('rowheader');
      await expect(rows.first()).toContainText('Notify guests');
      await page.getByLabel('Sort deleted items').selectOption('expiring');
      await expect(rows.first()).toContainText('Workshop invitation');
      await page.getByRole('searchbox', { name: 'Search deleted items' }).fill('workshop');
      await expect(rows).toHaveCount(2);
      await page.getByLabel('Deleted item type').selectOption('app');
      await expect(rows).toHaveCount(1);
      await expect(rows.first()).toContainText(portal);
      await page.getByLabel('Deleted item type').selectOption('flow');
      await page.getByRole('button', { name: 'Clear filters' }).click();
      await expect(rows).toHaveCount(3);
      await expectPageFits(page);
    });

    test('Database source tabs switch by keyboard and preserve pasted SQL', async ({ page }) => {
      await page.goto('/import');
      const source = page.getByRole('tab', { name: /File or text/ });
      await expect(page.getByRole('button', { name: 'Choose files' })).toBeInViewport();
      const editor = page.getByLabel('Or paste a schema or SQL dump');
      const sql = 'CREATE TABLE guests (id INTEGER PRIMARY KEY, name TEXT);';
      await editor.fill(sql);
      await source.press('ArrowRight');
      const local = page.getByRole('tab', { name: /Connect locally/ });
      await expect(local).toBeFocused();
      await expect(local).toHaveAttribute('aria-selected', 'true');
      await local.press('Home');
      await expect(editor).toHaveValue(sql);
      await expectPageFits(page);
    });

    test('Stars reorder Home, survive a reload and filter both app views', async ({ page }) => {
      const home = page.getByRole('region', { name: 'Your apps' });
      await home.getByRole('button', { name: /^Star Art studio/ }).click();
      await page.reload();
      await expect(home.getByRole('listitem').first()).toContainText(studio);
      await expect(home.getByRole('button', { name: /^Star Art studio/ })).toHaveAttribute('aria-pressed', 'true');
      if (!phone) {
        const sidebar = page.getByRole('navigation', { name: 'Workspace', exact: true });
        await expect(sidebar.getByRole('button', { name: /Art studio|Workshop portal/ }).first()).toContainText(studio);
      }
      await home.getByRole('button', { name: 'View all apps' }).click();
      const main = page.getByRole('main');
      await main.getByRole('button', { name: 'Filters', exact: true }).click();
      await main.getByRole('button', { name: 'Starred only' }).click();
      await expect(main.getByRole('link', { name: /^Workshop portal/ })).toHaveCount(0);
      await expect(main.getByRole('button', { name: /^Star Art studio/ })).toHaveAttribute('aria-pressed', 'true');
      await main.getByRole('button', { name: 'Cards', exact: true }).click();
      await main.getByRole('article').getByRole('button', { name: /^Star Art studio/ }).click();
      await expect(main.getByRole('article')).toHaveCount(0);
      await main.getByRole('button', { name: 'Starred only' }).click();
      await expect(main.getByRole('article')).toHaveCount(2);
      await expectPageFits(page);
    });

    test('Typing fast preserves both app and form searches and Back restores the form filters', async ({ page }) => {
      const main = page.getByRole('main');
      await page.goto('/apps');
      const apps = main.getByRole('searchbox', { name: /Search apps by name/ });
      await apps.pressSequentially('workshop', { delay: 5 });
      await expect(page).toHaveURL(/q=workshop$/);
      await expect(apps).toHaveValue('workshop');
      await main.getByRole('button', { name: 'Clear app search' }).click();
      await expect(apps).toBeFocused();
      await page.goto('/forms');
      const include = main.getByRole('checkbox', { name: 'Include app forms' });
      await include.check();
      await expect(main.getByRole('link', { name: /Open Workshop booking/ })).toBeVisible();
      await main.getByRole('combobox', { name: 'Sort forms by' }).selectOption('name');
      await page.keyboard.press('/');
      const forms = main.getByRole('textbox', { name: 'Search forms and apps' });
      await expect(forms).toBeFocused();
      await forms.pressSequentially('customer', { delay: 5 });
      await expect(forms).toHaveValue('customer');
      await main.getByRole('tab', { name: /Published/ }).click();
      await expect(main.getByRole('link', { name: /Open Customer feedback/ })).toBeVisible();
      await page.getByRole('navigation', { name: 'Workspace', exact: true }).getByRole('link', { name: 'Home', exact: true }).click();
      await expect(page.getByRole('heading', { name: 'Home', exact: true })).toBeVisible();
      await page.goBack();
      await expect(forms).toHaveValue('customer');
      await expect(main.getByRole('tab', { name: /Published/ })).toHaveAttribute('aria-selected', 'true');
      await expect(main.getByRole('combobox', { name: 'Sort forms by' })).toHaveValue('name');
      await forms.press('Escape');
      await expect(include).toBeChecked();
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
