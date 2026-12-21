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
        catalogueDesign: {
          slug: barber.slug, primary: '#243959', secondary: '#bad2ee',
          choices: [{ name: 'Coastal', primary: '#076582', secondary: '#8cdeec' }],
        },
      } });
    }
    if (pathname.endsWith('/demo/frame/fixture/')) {
      return route.fulfill({ contentType: 'text/html', body: `<button>Book a haircut</button>
        <script>
          const channel = new MessageChannel();
          channel.port1.onmessage = ({data}) => {
            document.body.dataset.colour = data.colours?.primary || '';
            document.body.dataset.logo = data.logo ? 'custom' : '';
            channel.port1.postMessage(data.id);
          };
          parent.postMessage('fl-demo:design', '*', [channel.port2]);
        </script>` });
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
    await expect(page.getByRole('button', { name: 'Show interactive guide (bot.computer)' })).toBeInViewport({ ratio: 1 });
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
    const sandbox = dialog.frameLocator('iframe');
    await expect(sandbox.getByText('Book a haircut')).toBeVisible();
    await expect(dialog.locator('iframe')).toHaveAttribute('sandbox', 'allow-scripts allow-forms');
    await expect(dialog.getByRole('button', { name: 'Close modal' })).toBeInViewport();
    const toggle = dialog.getByRole('button', { name: 'Try colours and logo' });
    await expect(toggle).toBeVisible();
    const frame = dialog.locator('iframe');
    const assertSize = async (w: number, h: number) => {
      await page.setViewportSize({ width: w, height: h });
      await expect.poll(() => frame.boundingBox()).toEqual({ x: 0, y: 0, width: w, height: h });
      await expect.poll(() => sandbox.locator('body').evaluate(() => [innerWidth, innerHeight])).toEqual([w, h]);
    };
    await assertSize(width, 844);
    await toggle.click();
    await dialog.getByRole('button', { name: 'Coastal' }).click();
    await dialog.getByRole('button', { name: 'Store', exact: true }).click();
    const apply = dialog.getByRole('button', { name: 'Apply preview' });
    const restore = dialog.getByRole('button', { name: 'Restore original design' });
    await expect(apply).toBeEnabled();
    await expect(apply).toBeInViewport();
    await expect(restore).toBeInViewport();
    expect(Math.abs((await apply.boundingBox())!.y - (await restore.boundingBox())!.y)).toBeLessThan(12);
    await apply.click();
    await expect(sandbox.locator('body')).toHaveAttribute('data-colour', '#076582');
    await expect(sandbox.locator('body')).toHaveAttribute('data-logo', 'custom');
    await expect(toggle).toBeFocused();
    await assertSize(844, 390);
    await assertSize(2560, 1440);
    await assertSize(width, 844);
    await expect(sandbox.locator('body')).toHaveAttribute('data-logo', 'custom');
    const options = dialog.getByRole('button', { name: 'Preview options', exact: true });
    await options.click();
    await dialog.getByRole('button', { name: 'Move controls to the left' }).click();
    await expect.poll(async () => (await options.boundingBox())!.x).toBeLessThan(width / 2);
    await options.click();
    await dialog.getByRole('button', { name: 'Hide preview controls' }).click();
    await dialog.getByRole('button', { name: 'Show preview controls' }).click();
    await expect(options).toBeFocused();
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

test('mobile demo can start the catalogue tour from the account menu', async ({ page }) => {
  await page.setViewportSize({ width: 320, height: 690 });
  await page.addInitScript(() => localStorage.setItem('formlogic-bot-guide-storage', JSON.stringify({
    version: 5, state: { speechEnabled: false, renderMode: '2d' },
  })));
  const { writes } = await fixtures(page);
  const assets: string[] = [];
  page.on('request', req => {
    const url = new URL(req.url());
    if (url.pathname.startsWith('/bot/')) assets.push(url.pathname);
  });
  await page.goto('/dashboard');
  await expect(page.getByRole('region', { name: 'Explore apps' })).toContainText('1–12 of 281 apps');
  await page.getByRole('button', { name: 'User menu' }).click();
  const start = page.getByRole('button', { name: 'Take a guided tour' });
  await expect(start).toBeInViewport();
  expect(assets).toEqual([]);
  await start.click();
  await expect(start).toBeHidden();
  const controls = page.getByRole('group', { name: 'Tour navigation' });
  await expect(controls).toBeInViewport({ ratio: 1 });
  await expect(page.locator('.bc-guide-answer')).toContainText('App catalogue');
  await controls.getByRole('button', { name: 'Next' }).click();
  await expect(page.locator('.bc-guide-answer')).toContainText('hairdressing');
  await expect(page.getByRole('searchbox')).toBeInViewport();
  await controls.getByRole('button', { name: 'Finish' }).click();
  await expect(controls).toBeHidden();
  expect(assets).toEqual(['/bot/bot-embed.js']);
  expect(writes).toEqual([]);
});
