import { test, expect } from '@playwright/test';

// A transport contract test. The installed-host proofs run in scripts/suite-browser.py.
for (const width of [390, 1440]) {
  test('a paused installation still lets its owner revoke without fetching records at ' + width, async ({ page }) => {
    await page.setViewportSize({ width, height: 900 });
    const requests: unknown[] = [];
    const decision = { id: 'd'.repeat(32), label: 'Case 101', status: 'sent', canSend: false, canRevoke: true,
      expires: Math.floor(Date.now() / 1000) + 600 };
    const user = { name: 'Owner', email: 'owner@example.test', id: 'owner' };
    await page.route('**/api/**', async route => {
      const request = route.request();
      const path = new URL(request.url()).pathname;
      if (path === '/api/auth/me') return route.fulfill({ json: { user } });
      if (path === '/api/suite-installations/home') return route.fulfill({ json: {
        state: 'paused', installationId: 'home', businessName: 'Field office', siteId: 'West', name: 'Field service',
        slug: 'trades', selections: ['S02'], revision: 1, installEnabled: false,
        bindings: { a: 'source', b: 'destination' },
        apps: [
          { id: 'a', name: 'Timesheets', version: '1', appId: 'source', launchSlug: 'exact-workspace-app' },
          { id: 'b', name: 'Roster', version: '1', appId: 'destination', launchSlug: 'exact-roster' },
        ],
        tiles: [], connections: [
          { id: 'C026', purpose: 'Review hours', state: 'paused', stage: 'eligible', source: 'a', destination: 'b',
            fields: [], ready: false, setupEnabled: false, withdrawEnabled: true, reason: 'suite_not_active' },
        ],
      } });
      if (path === '/api/suite-installations/home/setup') {
        const body = request.postDataJSON();
        requests.push(body);
        return route.fulfill({ json: body.operation === 'history' ? { history: [decision] }
          : { ...decision, canRevoke: false, status: 'revoked' } });
      }
      return route.fulfill({ json: { apps: [], packs: [], forms: [], installations: [], notices: [], demoEnabled: true } });
    });
    await page.goto('/suite-installations/home');
    await expect(page.locator('[data-suite-app="a"]')).toHaveAttribute('href', '/app/exact-workspace-app/native');
    await expect(page.locator('.su-shortcuts a[href="/apps/source/web"]')).toHaveText('Manage');
    await page.getByRole('link', { name: /Review hours/ }).click();
    await page.getByTestId('suite-setup-C026').click();
    await expect(page.getByText('Case 101')).toBeVisible();
    await expect(page.getByRole('button', { name: /Send for review|Access approved|Continue to evidence/ })).toHaveCount(0);
    await page.getByTestId('setup-revoke').click();
    expect(requests).toEqual([{ operation: 'history', route: 'C026' }]);
    await page.getByTestId('setup-confirm-revoke').click();
    await expect(page.getByText('Revoked', { exact: true })).toBeVisible();
    expect(requests).toEqual([{ operation: 'history', route: 'C026' },
      { operation: 'revoke', route: 'C026', id: decision.id, manual: true }]);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
    expect(await page.pageErrors()).toEqual([]);
  });
}
