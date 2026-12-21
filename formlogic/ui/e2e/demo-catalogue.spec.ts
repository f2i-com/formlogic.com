import { expect, test, type Page } from '@playwright/test';

test.use({ serviceWorkers: 'block', reducedMotion: 'reduce' });

const barber = {
  name: 'Barber Walk-In Queue', slug: 'fl-151-barber-walk-in-queue', icon: 'Scissors',
  description: 'Book a haircut or join the waiting list.', tags: ['barbershop', 'hairdressing'],
  category: 'Beauty, fashion & personal care', industry: { slug: 'personal-care', name: 'Beauty & personal care' },
  demoEnabled: true, itemType: 'softn_app',
};

async function fixtures(page: Page) {
  const writes: string[] = [];
  const requests: URLSearchParams[] = [];
  const examples = Array.from({ length: 61 }, (_, n) => ({
    id: 'example-' + n, name: 'Installed sample ' + n, slug: 'sample-' + n, ownerId: 'guest',
    status: 'published', updatedAt: '2026-01-01', createdAt: '2026-01-01', settings: {}, navConfig: [], formCount: 1,
  }));
  const packs = Array.from({ length: 281 }, (_, n) => ({
    ...barber, name: 'Example ' + n, slug: 'example-' + n, demoEnabled: n !== 1,
  }));
  packs[150] = barber;
  await page.route('**/api/**', route => {
    const request = route.request();
    const { pathname, searchParams } = new URL(request.url());
    if (request.method() !== 'GET') {
      writes.push(pathname);
      if (request.method() !== 'POST' || pathname !== '/api/packs/catalog/' + barber.slug + '/demo/session') {
        return route.fulfill({ status: 405 });
      }
      return route.fulfill({ json: {
        slug: barber.slug, token: 'fixture', expiresAt: new Date(Date.now() + 3600000).toISOString(),
        framePath: '/api/packs/catalog/' + barber.slug + '/demo/frame/fixture/', renderMode: 'sandbox_web',
      } });
    }
    if (pathname.endsWith('/demo/frame/fixture/')) {
      return route.fulfill({ contentType: 'text/html', body: '<button>Book a haircut</button>' });
    }
    if (pathname === '/api/auth/me') return route.fulfill({ json: { user: {
      id: 'guest', email: 'demo@example.test', name: 'Demo', isDemo: true,
    } } });
    if (pathname === '/api/apps') return route.fulfill({ json: { apps: examples, count: 61 } });
    if (pathname === '/api/packs/catalog/facets') return route.fulfill({ json: {
      categories: [{ name: barber.category, count: 16 }], tags: [{ name: 'barbershop', count: 1 }],
      industries: [{ ...barber.industry, count: 18 }],
    } });
    if (pathname === '/api/packs/catalog') {
      requests.push(searchParams);
      const limit = Number(searchParams.get('limit'));
      const number = Number(searchParams.get('page'));
      const data = searchParams.get('search') === 'hairdressing' ? [barber] : packs;
      return route.fulfill({ json: {
        packs: data.slice((number - 1) * limit, number * limit), total: data.length, page: number,
        totalPages: Math.ceil(data.length / limit), limit,
      } });
    }
    return route.fulfill({ json: { apps: [], forms: [], installations: [], notices: [] } });
  });
  return { writes, requests };
}

for (const width of [320, 390, 1440]) {
  test('demo guest can filter and launch a hairdressing app at ' + width + 'px', async ({ page }) => {
    await page.setViewportSize({ width, height: 844 });
    await page.addInitScript(theme => {
      if (window.top !== window) return;
      localStorage.setItem('formlogic-ui-storage', JSON.stringify({ state: { theme }, version: 0 }));
    }, width === 390 ? 'light' : 'dark');
    const { writes, requests } = await fixtures(page);
    await page.goto('/dashboard');
    const catalogue = page.getByRole('region', { name: 'Explore apps' });
    await expect(catalogue).toContainText('1–12 of 281 apps');
    expect(requests.at(-1)?.get('itemType')).toBe('softn_app');
    await expect(catalogue.getByRole('button', { name: 'Try Example 1', exact: true })).toHaveCount(0);
    await catalogue.getByLabel('Jump to page').selectOption('24');
    await expect(catalogue).toContainText('277–281 of 281 apps');
    await expect(catalogue.getByRole('button', { name: 'Next' })).toBeDisabled();
    const title = catalogue.getByRole('heading', { name: 'Explore apps' });
    await expect(title).toBeInViewport();
    const banner = await page.getByText('Live demo', { exact: true }).boundingBox();
    const header = await page.getByRole('heading', { name: 'Home', exact: true }).boundingBox();
    expect(header!.y).toBeGreaterThanOrEqual(banner!.y + banner!.height);
    expect((await title.boundingBox())!.y).toBeGreaterThanOrEqual(header!.y + header!.height);
    await catalogue.getByRole('searchbox').fill('hairdressing');
    await catalogue.getByLabel('Industry').selectOption(barber.industry.slug);
    await catalogue.getByLabel('Category').selectOption(barber.category);
    await catalogue.getByLabel('Tag', { exact: true }).selectOption('barbershop');
    const launch = catalogue.getByRole('button', { name: 'Try ' + barber.name });
    await expect(launch).toBeVisible();
    expect(Object.fromEntries(requests.at(-1)!)).toMatchObject({
      category: barber.category, industry: barber.industry.slug, page: '1', tag: 'barbershop', search: 'hairdressing',
    });
    expect(writes).toEqual([]);
    await expect(page.locator('iframe')).toHaveCount(0);
    await launch.click();
    const dialog = page.getByRole('dialog', { name: barber.name });
    await expect(dialog.frameLocator('iframe').getByText('Book a haircut')).toBeVisible();
    await expect(dialog.locator('iframe')).toHaveAttribute('sandbox', 'allow-scripts allow-forms');
    await expect(dialog.getByRole('button', { name: 'Close modal' })).toBeInViewport();
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await expect(launch).toBeFocused();
    await expect(catalogue.getByRole('searchbox')).toHaveValue('hairdressing');
    await catalogue.getByRole('button', { name: 'Clear filters' }).click();
    await expect(catalogue).toContainText('1–12 of 281 apps');
    expect(await page.locator('main').evaluate(node => node.scrollWidth - node.clientWidth)).toBeLessThanOrEqual(1);
    await page.getByRole('link', { name: /Installed examples/ }).click();
    await expect(page.getByRole('region', { name: 'Your apps' })).toContainText('Installed sample');
    await expect(catalogue).toHaveCount(0);
    await page.getByRole('link', { name: 'App catalogue' }).click();
    await expect(catalogue).toContainText('1–12 of 281 apps');
    expect(writes).toEqual(['/api/packs/catalog/' + barber.slug + '/demo/session']);
    expect(await page.pageErrors()).toEqual([]);
  });
}
