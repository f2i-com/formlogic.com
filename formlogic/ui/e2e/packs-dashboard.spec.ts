import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import type { CatalogPack } from '../src/lib/api';
test.use({ serviceWorkers: 'block' });
const starterCatalog = JSON.parse(readFileSync(new URL('../src/data/starter-catalog.json', import.meta.url), 'utf8')) as CatalogPack[];
const pack = { ...starterCatalog.find(p => p.slug === 'aokie-receptionist')!, versions: [] };
for (const mode of ['public', 'signed-in', 'demo']) {
  for (const width of [1440, 390]) {
    test(`packs navigation ${mode} ${width}px`, async ({ page }, testInfo) => {
      const errors: string[] = [];
      page.on('pageerror', error => errors.push(error.message));
      await page.setViewportSize({ width, height: 900 });
      await page.addInitScript(() => localStorage.setItem('formlogic-ui-storage', JSON.stringify({ state: { theme: 'dark', sidebarCollapsed: false }, version: 0 })));
      await page.route('**/api/**', async route => {
        const url = new URL(route.request().url());
        const path = url.pathname.replace(/^.*\/api/, '');
        if (path === '/auth/me') return route.fulfill({ status: mode === 'public' ? 401 : 200, json: mode === 'public' ? { message: 'Sign in' } : { user: { id: 'packs-review', email: 'review@example.test', name: 'Reviewer', isDemo: mode === 'demo' } } });
        if (path === '/packs/catalog') {
          const found = url.searchParams.get('search') !== 'no-match';
          return route.fulfill({ json: { packs: found ? [pack] : [], totalPages: found ? 2 : 1, total: found ? 13 : 0 } });
        }
        if (path === '/packs/catalog/facets') return route.fulfill({ json: { categories: [{ name: 'Business apps', count: 13 }], tags: [{ name: 'calls', count: 13 }] } });
        if (path === '/packs/catalog/aokie-receptionist') return route.fulfill({ json: { pack } });
        if (path === '/packs/catalog/aokie-receptionist/ratings') return route.fulfill({ json: { ratings: [], total: 0 } });
        if (path === '/packs/catalog/missing-template') return route.fulfill({ status: 404, json: { message: 'Not found' } });
        return route.fulfill({ json: { apps: [], forms: [], installations: [], notices: [] } });
      });
      const workspaceNavigation = width >= 768 ? page.getByRole('navigation', { name: 'Workspace', exact: true }) : page.getByRole('navigation').filter({ has: page.getByRole('link', { name: 'Home', exact: true }) });
      await page.goto('/packs');
      if (mode === 'public') {
        await expect(page.getByRole('heading', { name: 'SoftN Apps, Plugins & Templates' })).toBeVisible();
        await expect(page.getByRole('navigation', { name: 'Workspace', exact: true })).toHaveCount(0);
      } else {
        // Inside the workspace the catalogue is a workspace page: the Header names it.
        await expect(page.getByRole('heading', { name: 'Marketplace', exact: true })).toBeVisible();
        await expect(workspaceNavigation).toHaveCount(1);
        await expect(page.locator('footer')).toHaveCount(0);
        if (mode === 'demo' && width < 768) {
          await page.setViewportSize({ width: 320, height: 760 });
          const connection = page.getByRole('button', { name: 'Desktop connection: Demo bridge' });
          await expect(connection).toHaveAttribute('data-placement', 'banner');
          await connection.click();
          await expect(page.getByRole('dialog', { name: 'Desktop connection' })).toBeInViewport({ ratio: 1 });
          await page.keyboard.press('Escape');
          await page.setViewportSize({ width, height: 900 });
        }
      }
      const search = page.getByRole('searchbox', { name: 'Search marketplace' });
      // React Router may finish writing the previous character after the next key.
      await search.pressSequentially('tutortrack', { delay: 5 });
      await expect(page).toHaveURL(url => url.searchParams.get('q') === 'tutortrack');
      await expect(search).toHaveValue('tutortrack');
      await search.fill('no-match');
      await expect(page.getByText('No matching listings', { exact: true })).toBeVisible();
      await page.getByRole('button', { name: width < 768 ? 'Browse all listings' : 'Clear filters', exact: true }).click();
      await expect(search).toBeFocused();
      await search.fill('aokie');
      await page.getByRole('combobox', { name: 'Sort by' }).selectOption('name');
      await page.getByRole('combobox', { name: 'Category' }).selectOption('Business apps');
      await page.getByRole('combobox', { name: 'Tag', exact: true }).selectOption('calls');
      await expect(page.getByRole('combobox', { name: 'Category' })).toHaveValue('');
      await page.getByRole('button', { name: 'Next', exact: true }).click();
      await expect(page.getByText('Page 2 of 2')).toBeVisible();
      const listView = page.getByRole('button', { name: 'List view', exact: true });
      await listView.click();
      await expect(listView).toHaveAttribute('aria-pressed', 'true');
      const resultsUrl = new URL(page.url());
      expect([...resultsUrl.searchParams]).toEqual([['q', 'aokie'], ['sort', 'name'], ['tag', 'calls'], ['page', '2'], ['view', 'list']]);
      const card = page.getByRole('link', { name: pack.name, exact: true });
      await expect(card).toBeVisible();
      await expect(page.locator('[aria-label="Loading marketplace"]')).toHaveCount(0);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
      await page.screenshot({ path: testInfo.outputPath('gallery.png'), fullPage: true });
      await card.click();
      await expect(page).toHaveURL(new URL('/packs/aokie-receptionist' + resultsUrl.search, resultsUrl).href);
      await expect(page.getByRole('heading', { name: pack.name, exact: true })).toBeVisible();
      await expect(page.getByText('Published Invalid Date')).toHaveCount(0);
      if (mode !== 'public') await expect(workspaceNavigation).toHaveCount(1);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
      await page.screenshot({ path: testInfo.outputPath('detail.png'), fullPage: true });
      // The public page leads back by its breadcrumb, the workspace page by its Header.
      if (mode === 'public') await page.getByRole('navigation', { name: 'Breadcrumb' }).getByRole('link', { name: 'Marketplace' }).click();
      else await page.getByRole('button', { name: 'Back to templates', exact: true }).click();
      await expect(page).toHaveURL(resultsUrl.href);
      await expect(listView).toHaveAttribute('aria-pressed', 'true');
      await page.getByRole('button', { name: 'Grid view', exact: true }).click();
      expect(new URL(page.url()).searchParams.has('view')).toBe(false);
      await expect(search).toHaveValue('aokie');
      await expect(page.getByText('Page 2 of 2')).toBeVisible();
      await page.goto('/packs/missing-template');
      await expect(page.getByText('Template not found', { exact: true })).toBeVisible();
      if (mode !== 'public') await expect(workspaceNavigation).toHaveCount(1);
      expect(errors).toEqual([]);
    });
  }
}

test('Marketplace keyboard navigation, plugin return path and removal confirmation on a phone', async ({ page }) => {
  await page.setViewportSize({ width: 320, height: 760 });
  let removed = false;
  const writes: string[] = [];
  await page.route('**/api/**', route => {
    const req = route.request();
    const path = new URL(req.url()).pathname.replace(/^.*\/api/, '');
    if (!['GET', 'OPTIONS'].includes(req.method())) writes.push(`${req.method()} ${path}`);
    if (path === '/auth/me') return route.fulfill({ json: { user: { id: 'review', email: 'review@example.test' } } });
    if (path === '/member-plugins/plug' && req.method() === 'DELETE') {
      removed = true;
      return route.fulfill({ json: { success: true } });
    }
    if (path === '/member-plugins') return route.fulfill({ json: { plugins: removed ? [] : [
      { id: 'plug', name: 'Example plugin', catalogSlug: pack.slug, version: '1.0', attachedAppCount: 2, enabled: true },
    ] } });
    if (path === '/packs/catalog/' + pack.slug) return route.fulfill({ json: { pack: { ...pack, itemType: 'plugin' } } });
    return route.fulfill({ json: { apps: [], forms: [], installations: [], licenses: [], notices: [], packs: [], ratings: [] } });
  });
  await page.goto('/packs?view=list');
  await page.getByRole('tab', { name: 'Browse Marketplace' }).press('ArrowRight');
  const active = page.getByRole('tab', { name: 'My Plugins & Licenses' });
  await expect(active).toBeFocused();
  await expect(active).toHaveAttribute('aria-selected', 'true');
  const plugin = page.getByRole('link', { name: 'Example plugin' });
  await plugin.click();
  await page.getByRole('button', { name: 'Back to templates' }).click();
  await expect(active).toHaveAttribute('aria-selected', 'true');
  expect(new URL(page.url()).searchParams.get('view')).toBe('list');
  const remove = page.getByRole('button', { name: 'Remove Example plugin' });
  await remove.click();
  const dialog = page.getByRole('dialog', { name: 'Remove plugin?' });
  await expect(dialog).toContainText('attached to 2 apps');
  await dialog.getByRole('button', { name: 'Cancel' }).click();
  await expect(dialog).toBeHidden();
  expect(writes).toEqual([]);
  await remove.click();
  await dialog.getByRole('button', { name: 'Remove plugin', exact: true }).click();
  await expect(page.getByText('No plugins installed yet')).toBeVisible();
  expect(writes).toEqual(['DELETE /member-plugins/plug']);
});
