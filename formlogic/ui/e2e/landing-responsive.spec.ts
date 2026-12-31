import { expect, test } from '@playwright/test';

test('the app-only home uses the published app count and shows interactive call examples without saving data', async ({ page }) => {
  await page.route('**/api/health', route => route.fulfill({ json: { status: 'ok', demoEnabled: false } }));
  const packs = [
    { slug: 'practice-room', itemType: 'softn_app', name: 'Practice Room' },
    { slug: 'food-orders', itemType: 'softn_app', name: 'Food Orders' },
  ];
  await page.route('**/api/packs/catalog?*', route => route.fulfill({ json: { softnOnly: true, packs, total: 2 } }));
  const writes: string[] = [];
  await page.route('**/api/demo/**', route => { writes.push(route.request().url()); return route.abort(); });
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/');
  await expect(page.getByRole('link', { name: 'Browse 2 apps' })).toHaveAttribute('href', '/packs?type=softn_app');
  await expect(page.locator('#live-demo a[href^="/packs/"]')).toHaveCount(2);
  await expect(page.locator('#live-demo a[href="/packs/practice-room"]')).toBeVisible();
  await expect(page.getByRole('link', { name: 'Try live demo', exact: true })).toHaveCount(0);
  const sample = page.getByRole('region', { name: 'Interactive Aokie call examples' });
  page.on('request', request => { if (request.method() !== 'GET') writes.push(request.url()); });
  await expect(sample.getByRole('button', { name: /Projector in use/ })).toBeDisabled();
  await sample.getByRole('button', { name: '2 pm Available' }).click();
  await sample.getByRole('button', { name: 'Confirm booking' }).click();
  await expect(sample.getByRole('status')).toHaveText('Room and projector booked');
  await expect(sample.getByRole('button', { name: '2 pm Reserved' })).toBeDisabled();
  await sample.getByRole('button', { name: 'Equipment' }).click();
  await sample.getByRole('button', { name: 'Reserve drill' }).click();
  await expect(sample.getByRole('status')).toHaveText('Drill reserved for pickup');
  await sample.getByRole('button', { name: 'Food' }).click();
  await sample.getByRole('button', { name: 'Send for staff review' }).click();
  await expect(sample.getByRole('status')).toHaveText('Order ready for staff review');
  await sample.getByRole('button', { name: 'Reset' }).click();
  await expect(sample.getByRole('status')).toHaveText('Food Orders');
  expect(writes).toEqual([]);
});

test('workspace demo entry remains available on a SoftN-only site', async ({ page }) => {
  let starts = 0;
  const user = { id: 'demo', name: 'Demo', email: 'demo@example.test', isDemo: true };
  const responses: Record<string, unknown> = {
    '/api/health': { status: 'ok', demoEnabled: true },
    '/api/packs/catalog': {
      softnOnly: true, packs: [{ slug: 'food-orders', itemType: 'softn_app', name: 'Food Orders' }], total: 1,
    },
    '/api/forms': { forms: [], count: 0 },
    '/api/apps': { apps: [], count: 0 },
    '/api/dashboard/activity': { activity: {} },
  };
  await page.route('**/api/**', route => {
    const path = new URL(route.request().url()).pathname;
    if (path === '/api/demo/start' && route.request().method() === 'POST') {
      starts++;
      return route.fulfill({ json: { user } });
    }
    if (route.request().method() !== 'GET') return route.fulfill({ status: 405 });
    if (path === '/api/auth/me') return starts
      ? route.fulfill({ json: { user } }) : route.fulfill({ status: 401, json: { message: 'Sign in' } });
    return route.fulfill({ json: responses[path] ?? { notices: [], installations: [] } });
  });
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/');
  await expect(page.locator('#live-demo a[href="/packs/food-orders"]')).toBeVisible();
  const demo = page.getByRole('link', { name: 'Try live demo', exact: true });
  await expect(demo).toHaveAttribute('href', '/demo');
  await expect(demo).toBeVisible();
  await page.goto('/login');
  await expect(demo).toHaveAttribute('href', '/demo');
  expect(starts).toBe(0);
  await demo.click();
  await expect(page).toHaveURL(/\/dashboard$/);
  await expect(page.getByText('Live demo', { exact: true })).toBeVisible();
  await page.reload();
  await expect(page.getByText('Live demo', { exact: true })).toBeVisible();
  expect(starts).toBe(1);
});

test('the landing demo link has a useful destination when the site has no live demos', async ({ page }) => {
  await page.route('**/api/demo/apps', route => route.fulfill({ json: { apps: [] } }));
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/#live-demo');
  const templates = page.getByRole('link', { name: 'Browse the marketplace' });
  await expect(templates).toBeInViewport();
  await templates.click();
  // Featured shortcuts only appear when those packs aren't already at the top.
  await expect(page).toHaveURL(/\/packs$/);
  await expect(page.getByRole('searchbox', { name: 'Search marketplace' })).toBeVisible();
  // The app's own link; a card also links to its tags.
  await expect(page.getByRole('article').first().getByRole('link').first()).toBeVisible();
});

test('every public page opened on its own has the same styled header', async ({ page }) => {
  await page.setViewportSize({ width: 1360, height: 900 });
  const header = async (path: string) => {
    // A full load each time, so no page is dressed by styles another one brought.
    await page.goto(path);
    const brand = page.locator('.lv2-nav__brand');
    await expect(brand).toBeVisible();
    return brand.evaluate(el => {
      const box = el.getBoundingClientRect();
      const mark = el.querySelector('.lv2-mark__tile')!.getBoundingClientRect();
      return { left: Math.round(box.left), markWidth: Math.round(mark.width), markHeight: Math.round(mark.height) };
    });
  };
  const home = await header('/');
  expect(home.markWidth).toBeGreaterThan(15);
  for (const path of ['/industries', '/suites', '/packs', '/docs']) expect(await header(path), path).toEqual(home);
});

test('keyboard users can inspect a product screenshot and open its guide', async ({ page }) => {
  await page.goto('/#product');
  const tabs = page.getByRole('tablist', { name: 'Product tour' });
  await tabs.getByRole('tab', { name: /Form builder/ }).press('ArrowRight');
  const responses = tabs.getByRole('tab', { name: /Responses/ });
  await expect(responses).toBeFocused();
  await expect(responses).toHaveAttribute('aria-selected', 'true');
  const enlarge = page.getByRole('button', { name: 'Enlarge Responses screenshot' });
  await enlarge.press('Enter');
  const dialog = page.getByRole('dialog', { name: 'Responses screenshot' });
  await expect(dialog).toBeVisible();
  await dialog.locator('img').evaluate(img => img.decode());
  await dialog.getByRole('button', { name: 'Zoom in' }).click();
  await expect(dialog.getByRole('button', { name: 'Fit screenshot' })).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(dialog).toBeHidden();
  await expect(enlarge).toBeFocused();
  await page.getByRole('link', { name: 'Work with responses' }).click();
  await expect(page).toHaveURL(/\/docs#responses$/);
  await expect(page.locator('#responses')).toBeInViewport();
});

test('a phone can page and search demos and open either side of a paired example', async ({ page, context }) => {
  const apps = Array.from({ length: 7 }, (_, i) => ({
    name: 'Studio ' + i, slug: 'studio-' + i, softnAppSlug: 'studio-softn-' + i,
    logoUrl: null, description: 'Book a class',
  }));
  await page.route('**/api/demo/apps', route => route.fulfill({ json: { apps } }));
  await context.route('**/api/demo/start', route => route.fulfill({ status: 503, json: { error: 'Unavailable' } }));
  await page.setViewportSize({ width: 360, height: 800 });
  await page.goto('/#live-demo');
  const results = page.getByRole('region', { name: 'Demo apps' });
  await results.getByRole('button', { name: 'Next page' }).click();
  await expect(results.getByRole('article')).toHaveCount(1);
  const search = results.getByRole('searchbox');
  await search.fill('class 2');
  await expect(results.getByRole('link', { name: /Forms and charts for Studio 2/ })).toHaveAttribute('href', '/demo?app=studio-2');
  await search.press('Escape');
  await expect(results.getByRole('article')).toHaveCount(6);
  const app = results.getByRole('link', { name: /SoftN app for Studio 0/ });
  await expect(app).toHaveAttribute('href', '/demo?app=studio-softn-0');
  const opened = page.waitForEvent('popup');
  await app.click();
  const popup = await opened;
  await expect(popup.getByRole('heading', { name: 'Could not start the demo' })).toBeVisible();
  await popup.close();
  await expect(page).toHaveURL(/\/#live-demo$/);
});

test('an unavailable demo offers the in-browser notebook', async ({ page }) => {
  await page.route('**/api/health', route => route.fulfill({ json: { status: 'ok', demoEnabled: true } }));
  await page.route('**/api/demo/start', route => route.fulfill({ status: 503, json: { error: 'Unavailable' } }));
  await page.goto('/');
  await page.getByRole('link', { name: 'Try live demo', exact: true }).first().click();
  await page.getByRole('button', { name: 'Try Field Ops', exact: true }).click();
  await expect(page).toHaveURL(/\/#sample$/);
  await expect(page.getByRole('heading', { name: 'Team job notes' })).toBeInViewport();
});

test('the hosted example starts near the viewport and supports retry and reset', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 800 });
  await page.emulateMedia({ reducedMotion: 'reduce' });
  let finishLoading!: () => void;
  const pending = new Promise<void>(resolve => { finishLoading = resolve; });
  await page.route('**/api/demo/apps', async route => {
    await pending;
    await route.fulfill({ json: { apps: [] } });
  });
  const demo = '**/api/packs/catalog/landing-pottery-studio/demo';
  let attempts = 0;
  await page.route(demo + '/session', route => ++attempts === 1
    ? route.fulfill({ status: 503, json: { error: 'Unavailable' } })
    : route.fulfill({ json: { token: 'demo', framePath: '/api/test-pottery-frame' } }));
  let resets = 0;
  await page.route(demo + '/reset', route => {
    expect(route.request().postDataJSON()).toEqual({ token: 'demo' });
    resets++;
    return route.fulfill({ json: { reset: true } });
  });
  let loads = 0;
  await page.route('**/api/test-pottery-frame', route => {
    loads++;
    return route.fulfill({ contentType: 'text/html', body: '<p>Bookings ' + resets + '</p><input aria-label="Class name">' });
  });
  await page.goto('/');
  const explore = page.getByRole('link', { name: 'Explore SoftN apps' });
  await expect(explore).toBeVisible();
  expect(attempts).toBe(0);
  await explore.click();
  await expect(page.getByRole('link', { name: 'Try Field Ops in this tab' })).toBeInViewport();
  finishLoading();
  await expect(page.getByRole('link', { name: 'Browse the marketplace' })).toBeVisible();
  await expect(page.getByRole('link', { name: 'Try Field Ops in this tab' })).toBeInViewport();
  await page.getByRole('button', { name: 'Try again', exact: true }).click();
  const frame = page.locator('iframe[title^="Kiln"]');
  const example = page.locator('figure').filter({ has: frame });
  const bookings = frame.contentFrame().locator('p');
  await expect(bookings).toHaveText('Bookings 0');
  const expand = example.getByRole('button', { name: 'Full screen', exact: true });
  const exit = example.getByRole('button', { name: 'Exit full screen' });
  await expect(exit).toHaveCount(0);
  const draft = frame.contentFrame().getByLabel('Class name');
  await draft.fill('Wheel throwing');
  await expand.click();
  for (const size of [{ width: 1280, height: 800 }, { width: 390, height: 844 }, { width: 844, height: 390 }]) {
    await page.setViewportSize(size);
    await expect.poll(() => frame.boundingBox()).toEqual({ x: 0, y: 0, ...size });
    await expect(exit).toBeInViewport({ ratio: 1 });
  }
  const bounds = (await exit.boundingBox())!;
  await page.mouse.move(bounds.x + bounds.width / 2, bounds.y + bounds.height / 2);
  await page.mouse.down();
  await page.mouse.move(20, 20, { steps: 8 });
  await page.mouse.up();
  await expect.poll(async () => (await exit.boundingBox())!.x).toBeLessThan(30);
  await page.setViewportSize({ width: 390, height: 844 });
  await expect(exit).toBeInViewport({ ratio: 1 });
  await exit.press('ArrowRight');
  await expect.poll(async () => (await exit.boundingBox())!.x).toBeGreaterThan(310);
  await exit.click();
  await expect(expand).toBeFocused();
  await expect.poll(async () => (await frame.boundingBox())!.width).toBeLessThan(844);
  await expand.click();
  await page.keyboard.press('Escape');
  await expect(expand).toBeFocused();
  await expect(draft).toHaveValue('Wheel throwing');
  expect([attempts, loads, resets]).toEqual([2, 1, 0]);
  await example.getByRole('button', { name: 'Reset', exact: true }).click();
  await expect(bookings).toHaveText('Bookings 1');
  expect([loads, resets]).toEqual([2, 1]);
});

test('landing bookmarks open their section and respect reduced motion', async ({ page }) => {
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.setViewportSize({ width: 390, height: 844 });
  await page.route('**/api/demo/apps', route => route.fulfill({ json: { apps: [] } }));
  for (const [fragment, heading] of [['product', 'Inside FormLogic.'], ['live-demo', 'Find a starting point.']]) {
    await page.goto('about:blank');
    await page.goto('/#' + fragment);
    const target = page.getByRole('heading', { name: heading, exact: true });
    await expect(target).toBeInViewport();
    await expect.poll(async () => (await target.boundingBox())?.y ?? Infinity).toBeLessThan(220);
  }
  expect(await page.evaluate(() => getComputedStyle(document.documentElement).scrollBehavior)).toBe('auto');
});

test('a web app link keeps its encoded subpath, query and fragment without the native runtime', async ({ page }) => {
  await page.goto('/open/app/field-notes/view/weekly%20report?sort=recent#notes');
  await expect(page).toHaveURL(/\/app\/field-notes\/view\/weekly%20report\?sort=recent#notes$/);
});

test('privacy sections can be reached by keyboard and have shareable addresses', async ({ page }) => {
  await page.goto('/privacy');
  await expect(page).toHaveTitle('Privacy Policy · FormLogic');
  const summary = page.getByText('Jump to a section', { exact: true });
  await summary.focus();
  await page.keyboard.press('Enter');
  const sectionLink = page.getByRole('link', { name: 'Your Rights', exact: true });
  await sectionLink.focus();
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/\/privacy#your-rights$/);
  await expect(page.getByRole('heading', { name: 'Your Rights' })).toBeInViewport();
  await page.goto('/terms');
  await page.goto('/privacy#your-rights');
  await expect(page.getByRole('heading', { name: 'Your Rights' })).toBeInViewport();
});

test('Explore supports keyboard navigation, closes on Escape and links to the interactive example', async ({ page }) => {
  await page.setViewportSize({ width: 1200, height: 800 });
  await page.goto('/');
  const nav = page.getByRole('navigation', { name: 'FormLogic primary navigation' });
  const explore = nav.getByRole('button', { name: 'Explore' });
  const sample = nav.getByRole('link', { name: 'Field Ops' });
  await expect(sample).toBeHidden();
  await explore.press('Enter');
  await expect(sample).toBeFocused();
  await sample.press('Escape');
  await expect(explore).toBeFocused();
  await expect(explore).toHaveAttribute('aria-expanded', 'false');
  await explore.click();
  await sample.click();
  await expect(page).toHaveURL(/#sample$/);
  await expect(page.getByRole('heading', { name: 'Team job notes' })).toBeInViewport();
  await expect(sample).toBeHidden();
});

test('landing navigation fits phone widths and keeps signup reachable', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 });
  await page.goto('/');
  const nav = page.getByRole('navigation', { name: 'FormLogic primary navigation' });
  await expect(nav).toBeVisible();

  // Resize the mounted desktop header: a fresh mobile load alone misses
  // responsive layout and open-menu state changes.
  for (const width of [390, 375, 320, 640, 899]) {
    await page.setViewportSize({ width, height: 844 });
    await page.evaluate(() => new Promise<void>((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => resolve()))));
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width + 1);
    const bounds = await nav.locator('.lv2-nav__actions').boundingBox();
    expect(bounds).not.toBeNull();
    expect(bounds!.x + bounds!.width).toBeLessThanOrEqual(width - 16);
    const menu = nav.getByRole('button', { name: 'Open navigation' });
    await menu.click();
    await expect(nav.getByRole('link', { name: 'Product', exact: true })).toBeFocused();
    await expect(nav.getByRole('link', { name: 'Build apps', exact: true })).toBeVisible();
    await expect(nav.getByRole('link', { name: 'Start free', exact: true })).toBeVisible();
    await expect(nav.getByRole('link', { name: 'Sign in', exact: true })).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(menu).toBeFocused();
    await expect(menu).toHaveAttribute('aria-expanded', 'false');
  }

  await nav.getByRole('button', { name: 'Open navigation' }).click();
  await page.setViewportSize({ width: 1440, height: 1000 });
  await expect(nav.getByRole('button', { name: 'Open navigation' })).toBeHidden();
  await expect(nav.getByRole('link', { name: 'Product', exact: true })).toBeVisible();
});

test('the landing notebook keeps the form and records in sync without sending notes to a server', async ({ page }) => {
  await page.goto('/');
  const example = page.getByRole('figure', { name: 'Interactive Field Ops app, shared database and charts sample' });
  const field = example.getByLabel('Add a job note — updates SQLite, charts & flows live');
  const add = example.getByRole('button', { name: 'Add note' });
  const note = 'Review the front desk handover';
  const outgoing = new Set<string>();
  page.on('request', request => {
    if ((request.postData() ?? '').includes(note) || decodeURIComponent(request.url()).includes(note)) outgoing.add(request.url());
  });

  await expect(add).toBeDisabled();
  await field.fill('   ');
  await expect(add).toBeDisabled();
  await field.fill(note);
  await field.press('Enter');
  await expect(example.getByRole('listitem').first()).toContainText(note);
  const notebook = example.getByRole('tab', { name: 'App' });
  await notebook.focus();
  await page.keyboard.press('ArrowRight');
  const records = example.getByRole('tab', { name: 'Shared SQLite' });
  await expect(records).toBeFocused();
  await expect(records).toHaveAttribute('aria-selected', 'true');
  await expect(example.getByRole('cell', { name: note, exact: true })).toBeVisible();
  await records.press('ArrowLeft');
  await expect(field).toBeEmpty();

  await page.reload({ waitUntil: 'domcontentloaded' });
  await expect(example.getByRole('listitem')).toHaveCount(3);
  await expect(example.getByText(note)).toHaveCount(0);
  expect([...outgoing]).toEqual([]);
});
