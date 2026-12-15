import { expect, test } from '@playwright/test';

test.use({ serviceWorkers: 'block' });

for (const width of [360, 1280]) {
  test(`Documentation searches headings and guide text at ${width}px`, async ({ page }) => {
    await page.setViewportSize({ width, height: 800 });
    await page.route('**/api/**', route => route.fulfill({ json: {} }));
    await page.goto('/docs');
    const search = page.getByRole('searchbox', { name: 'Find a docs section' });
    const nav = page.getByRole('navigation', { name: 'Docs sections' });
    const toggle = page.locator('#docs-menu-toggle');
    await expect(page.getByRole('heading', { name: 'FormLogic documentation' })).toBeVisible();
    await expect(page.getByRole('navigation', { name: 'Popular guides' }).getByRole('link')).toHaveCount(6);
    const missing = await page.locator('.fl-docs a[href^="#"]').evaluateAll(anchors =>
      anchors.map(anchor => anchor.getAttribute('href')!.slice(1)).filter(id => id && !document.getElementById(id)));
    expect(missing).toEqual([]);

    await page.keyboard.press('/');
    await expect(search).toBeFocused();
    await search.fill('not-found-xyz');
    await expect(page.getByText(/No matching section/)).toBeVisible();
    await search.press('Escape');
    await expect(search).toHaveValue('');
    if (width < 1024) {
      await search.press('Escape');
      await expect(toggle).toBeFocused();
      await toggle.click();
    }

    await search.fill('OAuth');
    const result = nav.getByRole('link', { name: 'Build with your AI (MCP)' });
    await expect(result).toHaveAttribute('href', '#mcp-oauth');
    await search.press('ArrowDown');
    await expect(result).toBeFocused();
    await result.press('Enter');
    await expect(page).toHaveURL(/#mcp-oauth$/);
    await expect(page.locator('#mcp-oauth')).toBeFocused();
    if (width < 1024) await expect(nav).toBeHidden();
    await expect.poll(async () => (await page.locator('#mcp-oauth').boundingBox())!.y).toBeGreaterThan(width < 1024 ? 116 : 66);

    await page.keyboard.press('/');
    await expect(search).toBeFocused();
    await search.fill('  SQLite ');
    await expect(nav.getByRole('link').first()).toHaveAttribute('href', '#shared-sqlite');
    await search.press('Enter');
    await expect(page).toHaveURL(/#shared-sqlite$/);
    await expect(page.locator('#shared-sqlite')).toBeFocused();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);

    await page.keyboard.press('/');
    await search.pressSequentially('analytics data table', { delay: 5 });
    await expect(nav.getByRole('link').first()).toHaveAttribute('href', '#analytics');
    await search.press('Enter');
    await expect(page.locator('#analytics')).toBeFocused();

    await page.keyboard.press('/');
    await search.fill('keyboard shortcuts');
    await search.press('Enter');
    await expect(page.locator('#shortcuts')).toBeFocused();
    await expect(page.locator('#shortcuts')).toBeInViewport();
    // A repeated query must also refocus the heading when the fragment hasn't changed.
    await page.keyboard.press('/');
    await search.fill('keyboard shortcuts');
    await search.press('Enter');
    await expect(page.locator('#shortcuts')).toBeFocused();
  });

  test(`Documentation opens task links and restores deep links at ${width}px`, async ({ page }) => {
    await page.setViewportSize({ width, height: 800 });
    await page.route('**/api/**', route => route.fulfill({ json: {} }));
    await page.goto('/docs');
    await page.getByRole('button', { name: 'search all guides' }).click();
    const search = page.getByRole('searchbox', { name: 'Find a docs section' });
    await expect(search).toBeFocused();
    await search.fill('status');
    await page.getByRole('button', { name: 'Clear', exact: true }).click();
    await expect(search).toHaveValue('');
    await expect(search).toBeFocused();
    if (width < 1024) await search.press('Escape');

    await page.getByRole('navigation', { name: 'Popular guides' }).getByRole('link', { name: /Automate a task/ }).click();
    await expect(page.locator('#flows')).toBeInViewport();
    await expect(page).toHaveURL(/#flows$/);
    await page.reload();
    await expect(page.locator('#flows')).toBeInViewport();
    await expect(page.getByRole('link', { name: 'Existing flows', exact: true })).toHaveAttribute('href', '/flows?view=existing');
    await expect.poll(async () => (await page.locator('#flows').boundingBox())!.y).toBeGreaterThan(width < 1024 ? 116 : 66);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
  });
}
