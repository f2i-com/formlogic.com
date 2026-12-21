import { test, expect } from '@playwright/test';

test.use({ serviceWorkers: 'block' });

for (const width of [360, 1440]) {
  test('search and industry filters survive a pack visit ' + width, async ({ page }, testInfo) => {
    const industry = { slug: 'personal-care', name: 'Beauty & personal care' };
    const category = 'Beauty, fashion & personal care';
    const pack = {
      id: 'salon', slug: 'salon-beauty-studio-softn', name: 'Salon Studio', itemType: 'softn_app', industry, category,
      description: 'Book appointments by stylist and track client colour formulas.',
      tags: ['salon', 'beauty', 'appointments', 'bookings', 'clients', 'hairdresser', 'hairdressing', 'hair stylist'],
      formCount: 5, appCount: 2, ratingCount: 0, downloadCount: 0, screenshots: [], versions: [], priceCents: 0,
    };
    const searches: URLSearchParams[] = [];
    await page.setViewportSize({ width, height: 900 });
    await page.route('**/api/**', route => {
      const url = new URL(route.request().url());
      if (url.pathname === '/api/auth/me') return route.fulfill({ status: 401, json: { message: 'Sign in' } });
      if (url.pathname === '/api/packs/catalog/facets') return route.fulfill({ json: {
        industries: [{ ...industry, count: 11 }], categories: [{ name: category, count: 11 }],
        tags: pack.tags.map(name => ({ name, count: 1 })),
      } });
      if (url.pathname === '/api/packs/catalog') {
        searches.push(url.searchParams);
        return route.fulfill({ json: { softnOnly: true, packs: [pack], total: 1, totalPages: 1 } });
      }
      if (url.pathname === '/api/packs/catalog/' + pack.slug) return route.fulfill({ json: { pack } });
      return route.fulfill({ json: { ratings: [], total: 0 } });
    });
    await page.goto('/packs?type=softn_app');
    const picker = page.getByRole('combobox', { name: 'Industry', exact: true });
    await picker.selectOption(industry.slug);
    await page.getByRole('searchbox', { name: 'Search marketplace' }).fill('hairdressing');
    await expect.poll(() => searches.some(params => params.get('industry') === industry.slug
      && params.get('search') === 'hairdressing' && params.get('itemType') === 'softn_app')).toBe(true);
    const tag = page.getByRole('link', { name: 'Browse listings tagged hairdressing', exact: true });
    await expect(tag).toBeVisible();
    await expect(picker).toHaveValue(industry.slug);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
    await page.screenshot({ path: testInfo.outputPath('industry-search.png'), fullPage: true });
    const results = page.url();
    await page.getByRole('link', { name: 'Salon Studio', exact: true }).click();
    await expect(page.getByRole('heading', { name: pack.name, exact: true })).toBeVisible();
    await expect(tag).toBeVisible();
    await page.getByRole('button', { name: 'Show all 8 tags' }).click();
    await expect(page.getByRole('link', { name: 'Browse listings tagged hair stylist' })).toBeVisible();
    await page.getByRole('navigation', { name: 'Breadcrumb' }).getByRole('link', { name: 'Marketplace', exact: true }).click();
    await expect(page).toHaveURL(results);
    await expect(picker).toHaveValue(industry.slug);
    await tag.click();
    await expect(page).toHaveURL(url => url.searchParams.get('tag') === 'hairdressing' && !url.searchParams.has('q'));
    await page.getByRole('button', { name: 'Clear filters', exact: true }).click();
    await expect(picker).toHaveValue('');
  });
}

for (const [width, mode] of [[360, 'public'], [390, 'demo'], [768, 'member'], [1440, 'public']] as const) {
  test('industry guide and filter return ' + mode + ' ' + width, async ({ page }) => {
    const groups = [{ slug: 'construction', name: 'Construction', headline: 'Check the right drawing revision', count: 1 }];
    const pack = {
      slug: 'drawing', name: 'Drawing register for multiple construction projects',
      priceCents: 0, screenshots: [], task: { summary: 'Compare revisions', outputs: ['Issue log', 'Revision list', 'Current sheet'] },
    };
    let starts = 0;
    await page.setViewportSize({ width, height: 844 });
    await page.emulateMedia({ reducedMotion: 'reduce', colorScheme: width === 360 || width === 768 ? 'light' : 'dark' });
    await page.route('**/api/**', route => {
      const path = new URL(route.request().url()).pathname;
      if (path === '/api/auth/me') return route.fulfill(mode === 'public' ? { status: 401, json: { message: 'Sign in' } } :
        { json: { user: { id: 'industry-test', email: 'guide@example.test', name: 'Alex', isDemo: mode === 'demo' } } });
      if (path === '/api/industries/construction') return route.fulfill({
        json: { groups, selected: { ...groups[0], workflows: ['Check drawings', 'Assign revisions', 'Issue sheets'], apps: [pack] } },
      });
      if (path === '/api/industries') return route.fulfill({ json: { groups, selected: null } });
      if (path.endsWith('/demo/session')) starts++;
      return route.fulfill({ json: { apps: [], forms: [], installations: [], notices: [] } });
    });
    await page.goto('/industries/construction?q=drawings&view=list');
    await expect(page.getByRole('heading', { name: groups[0].headline })).toBeVisible();
    await expect(page.getByText('Current sheet')).toBeVisible();
    await expect(page.locator('iframe')).toHaveCount(0);
    const button = page.getByRole('button', { name: 'Try ' + pack.name });
    await button.focus();
    await page.keyboard.press('Tab');
    const install = page.getByRole('link', { name: 'Install options' });
    await expect(install).toBeFocused();
    await expect(install).toHaveAttribute('href', '/packs/drawing?q=drawings&view=list&fromIndustry=construction');
    await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', 'noindex, nofollow');
    await expect(page.getByRole('navigation', { name: 'Breadcrumb' }).getByText('Marketplace')).toHaveAttribute('href', '/packs?q=drawings&view=list');
    expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
    await page.getByRole('navigation', { name: 'Breadcrumb' }).getByText('Industries').click();
    await expect(page.getByRole('heading', { name: /Find business apps/ })).toBeVisible();
    await page.goBack();
    await expect(button).toBeVisible();
    expect(starts).toBe(0);
  });
}

test('local mining example separates a proposed dispatch from the approved movement and return', async ({ page }) => {
  const writes: string[] = [];
  const group = { slug: 'mining', name: 'Mining', headline: 'Compare stock movements', count: 1 };
  await page.route('**/api/**', route => {
    const url = new URL(route.request().url());
    if (route.request().method() !== 'GET') writes.push(url.pathname);
    if (url.pathname === '/api/auth/me') return route.fulfill({ status: 401, json: { message: 'Sign in' } });
    if (url.pathname === '/api/industries') return route.fulfill({ json: { groups: [group], selected: null } });
    if (url.pathname === '/api/industries/mining') return route.fulfill({
      json: { groups: [group], selected: { ...group, workflows: ['Compare tonnes'], apps: [{ slug: 'stock', name: 'Stock', priceCents: 0 }] } },
    });
    return route.fulfill({ json: {} });
  });
  await page.goto('/industries');
  await page.getByRole('link', { name: /Mining/ }).first().click();
  const demo = page.getByRole('region', { name: 'Mining workflow example' });
  const button = (name: string) => demo.getByRole('button', { name, exact: true });
  await button('Propose a rebuild').click();
  await button('Carry to next shift').click();
  await button('Carry to next shift').click();
  await expect(demo).toContainText('Now on shift 3 with Sam.');
  await expect(button('Proposal recorded')).toBeDisabled();
  await button('Stock reconciliation').click();
  await button('Review outbound docket').click();
  await expect(demo.locator('dd')).toHaveText(['100.000 t', '82.000 t']);
  await button('Approve dispatch').click();
  await expect(demo.locator('dd')).toHaveText(['82.000 t', '82.000 t']);
  await button('Review void').click();
  await expect(demo.locator('dd')).toHaveText(['82.000 t', '100.000 t']);
  await button('Approve return').click();
  await expect(demo.locator('dd')).toHaveText(['100.000 t', '100.000 t']);
  await expect(demo).toContainText('Movement 002 returned');
  await button('Reset example').click();
  await button('Shift handover').click();
  await expect(demo).toContainText('Now on shift 1 with Alex.');
  await expect(demo).toContainText('No rebuild requested');
  expect(writes).toEqual([]);
});

test('offline SoftN filters stay on the requested page and retry the same search', async ({ page }) => {
  let offline = true;
  const queries: string[] = [];
  await page.route('**/api/**', route => {
    const url = new URL(route.request().url());
    if (url.pathname === '/api/auth/me') return route.fulfill({ status: 401, json: { message: 'Sign in' } });
    if (url.pathname === '/api/packs/catalog' && url.searchParams.has('search')) {
      queries.push(url.search);
      if (offline) return route.abort();
      return route.fulfill({ json: { softnOnly: true, packs: [], total: 0, totalPages: 1 } });
    }
    if (url.pathname === '/api/packs/catalog/facets') return route.fulfill({ json: { tags: [{ name: 'form-only', count: 4 }], categories: [] } });
    return route.fulfill({ json: { packs: [] } });
  });
  await page.goto('/packs?q=quarry&type=softn_app&page=2');
  await expect(page.getByText(/live catalogue is unavailable/i)).toBeVisible();
  await expect(page.getByText('No matching listings')).toHaveCount(0);
  await expect(page.getByRole('combobox', { name: 'Tag' })).toHaveCount(0);
  await expect(page).toHaveURL(/page=2/);
  offline = false;
  await page.getByRole('button', { name: 'Retry live catalogue' }).click();
  await expect(page.getByText('No matching listings')).toBeVisible();
  expect(queries.length).toBeGreaterThanOrEqual(2);
  expect(queries[1]).toEqual(queries[0]);
  await expect(page.getByRole('searchbox')).toHaveValue('quarry');
});
