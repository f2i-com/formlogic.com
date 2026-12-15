import { test, expect } from '@playwright/test';

for (const width of [1440, 390]) for (const theme of ['light', 'dark']) {
  test(`automation creation and library ${width}px ${theme}`, async ({ page }, testInfo) => {
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.setViewportSize({ width, height: 900 });
    await page.addInitScript(theme => {
      localStorage.setItem('formlogic-ui-storage', JSON.stringify({ state: { theme, sidebarCollapsed: false }, version: 0 }));
      sessionStorage.setItem('oaiy.token:http://127.0.0.1:17972', 'fixture-only');
    }, theme);
    const flows = Array.from({ length: 23 }, (_, i) => ({
      id: `flow-${i + 1}`, ownerUserId: 'review', appId: i < 17 ? null : 'app-one',
      name: `Follow up ${String(i + 1).padStart(2, '0')}`, slug: i === 0 ? 'a'.repeat(60) : `follow-up-${i + 1}`,
      description: 'Keep customers informed after a form submission.', engine: 'f2i',
      flowJson: { nodes: [{ id: 'input', type: 'input', data: {}, position: { x: 0, y: 0 } }], edges: [] },
      version: 1, enabled: true, createdAt: '2026-09-13T00:00:00Z', updatedAt: '2026-09-13T00:00:00Z',
    }));
    // The same slug can exist in the workspace and in an app. This older app run has no flow id.
    Object.assign(flows[17], { name: flows[1].name, slug: flows[1].slug, enabled: false });
    let creations = 0;
    await page.route('**/api/**', async route => {
      const url = new URL(route.request().url());
      const path = url.pathname.replace(/^.*\/api/, '');
      if (url.port === '17972') {
        if (path === '/health') return route.fulfill({ json: { product: 'oaiy-desktop', protocol: 'oaiy-bridge/1', version: 'test', status: 'ok' } });
        if (path === '/services') return route.fulfill({ json: { services: [{ id: 'llamacpp', name: 'Local Qwen', category: 'llm', status: 'running', port: 8081 }] } });
        return route.fulfill({ json: { events: [], providers: [], connectors: [] } });
      }
      if (path === '/auth/me') return route.fulfill({ json: { user: { id: 'review', email: 'review@example.test', name: 'Reviewer' } } });
      if (path === '/flow-runs' && !url.searchParams.has('flowId')) return route.fulfill({ json: {
        runs: [{ runId: 'run-one', appId: 'app-one', flow: 'follow-up-2', flowDefinitionId: null, triggerEvent: 'form.submitted', status: 'failed', createdAt: '2026-09-15T00:00:00Z' }],
        total: 1,
      } });
      if (path === '/flows' && route.request().method() === 'POST') {
        creations++;
        if (creations === 1) return route.fulfill({ status: 500, json: { message: 'Temporary test failure' } });
        const input = route.request().postDataJSON();
        expect(input.slug).toBe(`${'a'.repeat(58)}-2`);
        const flow = { ...flows[0], ...input, id: 'created-flow', appId: null };
        flows.unshift(flow);
        return route.fulfill({ json: { flow } });
      }
      if (path === '/flows/created-flow' && route.request().method() === 'PUT') {
        const flow = flows.find(f => f.id === 'created-flow')!;
        Object.assign(flow, route.request().postDataJSON());
        return route.fulfill({ json: { flow } });
      }
      if (path === '/flows') return route.fulfill({ json: { flows: flows.filter(f => f.appId === null) } });
      if (path === '/apps/app-one/flows') return route.fulfill({ json: { flows: flows.filter(f => f.appId) } });
      if (path === '/apps') return route.fulfill({ json: { apps: [{ id: 'app-one', name: 'Customer hub', slug: 'customer-hub', navConfig: [] }] } });
      return route.fulfill({ json: { flows: [], forms: [], bindings: [], runs: [], total: 0, connections: [], notices: [], definitions: [] } });
    });
    await page.goto('/flows');
    await expect(page.getByRole('heading', { name: 'New flow' })).toBeVisible();
    expect(creations).toBe(0);
    await page.getByLabel('Flow name').fill('a'.repeat(60));
    await page.getByRole('button', { name: /Form submission/ }).click();
    const preview = page.getByRole('region', { name: 'Starting steps' });
    if (!await preview.isVisible()) await page.getByText('Preview the 3 starting steps').click();
    await expect(preview.getByRole('listitem')).toHaveText(['Trigger', 'Template', 'Output']);
    await expect(page.getByLabel('Flow name')).toHaveValue('a'.repeat(60));
    await page.getByRole('button', { name: /Blank flow/ }).click();
    await page.screenshot({ path: testInfo.outputPath('create.png'), fullPage: true });
    const navigation = page.getByRole('navigation', { name: 'Automation workspace' });
    // The page's two sections are links under its header; the list is a table of twelve rows a page.
    await navigation.getByRole('link', { name: /Existing flows/ }).click();
    await expect(page.getByRole('navigation', { name: 'Flow pages' })).toContainText('1–12 of 23 flows');
    await page.getByRole('button', { name: 'Next', exact: true }).click();
    await expect(page.getByRole('navigation', { name: 'Flow pages' })).toContainText('13–23 of 23 flows');
    await expect(page.getByRole('button', { name: 'Follow up 13 in Workspace', exact: true })).toBeInViewport();
    await expect(page.getByRole('button', { name: 'Next', exact: true })).toBeDisabled();
    await page.getByLabel('Search flows').fill('Follow up 23');
    await expect(page.getByRole('navigation', { name: 'Flow pages' })).toHaveText('1 flow');
    const status = page.getByRole('group', { name: 'Flow status' });
    await status.getByRole('button', { name: /Disabled 0/ }).click();
    await expect(page.getByText('No flows match this status.')).toBeVisible();
    await page.getByRole('button', { name: 'Clear filters' }).click();
    await page.getByLabel('Search flows').fill('missing');
    await expect(page.getByText('No flows match "missing".')).toBeVisible();
    await page.getByRole('button', { name: 'Clear filters' }).click();
    await page.getByLabel('Show flows from').selectOption('app-one');
    await expect(page.getByRole('navigation', { name: 'Flow pages' })).toContainText('1–6 of 6 flows');
    await page.screenshot({ path: testInfo.outputPath('library.png'), fullPage: true });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
    await navigation.getByRole('link', { name: 'Create a flow', exact: true }).click();
    await expect(page.getByLabel('Flow name')).toHaveValue('a'.repeat(60));
    await page.getByRole('button', { name: 'Create flow', exact: true }).click();
    await expect(page.getByText('Failed to create flow', { exact: true })).toBeVisible();
    await expect(page.getByLabel('Flow name')).toHaveValue('a'.repeat(60));
    await page.getByRole('button', { name: 'Create flow', exact: true }).click();
    await expect(page.locator('.react-flow').first()).toBeVisible();
    expect(creations).toBe(2);
    await expect(page.getByRole('button', { name: 'Test run', exact: true })).toBeInViewport();
    await expect.poll(() => page.locator('.react-flow').evaluate(canvas => {
      const bounds = canvas.getBoundingClientRect();
      return [...canvas.querySelectorAll('.react-flow__node')].every(node => {
        const box = node.getBoundingClientRect();
        const card = node.firstElementChild!.getBoundingClientRect();
        return Math.abs(box.width - card.width) < 1 && box.left >= bounds.left - 1 && box.right <= bounds.right + 1;
      });
    })).toBe(true);
    await page.screenshot({ path: testInfo.outputPath('editor.png'), fullPage: true });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
    await page.getByRole('button', { name: 'Test run', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Run in browser', exact: true })).toBeVisible();
    await page.screenshot({ path: testInfo.outputPath('test-panel.png'), fullPage: true });
    await page.getByRole('button', { name: /^Close test run$/i }).click();
    if (width < 768) {
      await expect(page.getByRole('button', { name: 'Triggers', exact: true })).toBeInViewport();
      await expect(page.getByRole('button', { name: 'History', exact: true })).toBeInViewport();
    }
    await expect(page.getByRole('button', { name: 'Arrange steps', exact: true })).toBeInViewport();
    if (await page.getByRole('button', { name: 'Add step', exact: true }).isVisible()) await page.getByRole('button', { name: 'Add step', exact: true }).click();
    await page.getByRole('textbox', { name: 'Search steps', exact: true }).fill('Template');
    await expect(page.getByRole('button', { name: 'Add Template step', exact: true })).toContainText('text');
    await page.screenshot({ path: testInfo.outputPath('step-picker.png'), fullPage: true });
    await page.getByRole('button', { name: 'Add Template step', exact: true }).click();
    await expect(page.locator('.react-flow__node-template')).toHaveCount(1);
    await page.screenshot({ path: testInfo.outputPath('step-settings.png'), fullPage: true });
    await page.getByRole('button', { name: width < 768 ? 'Close Template settings' : 'Close step settings', exact: true }).click();
    await page.getByRole('button', { name: 'Undo', exact: true }).click();
    await expect(page.locator('.react-flow__node-template')).toHaveCount(0);
    await page.getByRole('button', { name: 'Redo', exact: true }).click();
    await expect(page.locator('.react-flow__node-template')).toHaveCount(1);
    if (await page.getByRole('button', { name: /Close (Template settings|step settings)/ }).isVisible()) await page.getByRole('button', { name: /Close (Template settings|step settings)/ }).click();
    await page.getByRole('button', { name: 'Arrange steps', exact: true }).click();
    await page.getByRole('button', { name: 'Back to flows', exact: true }).click();
    await expect(page.getByRole('navigation', { name: 'Flow pages' })).toContainText('of 24 flows');
    const search = page.getByLabel('Search flows');
    await search.pressSequentially('Follow up', { delay: 5 });
    await expect(search).toHaveValue('Follow up');
    await page.getByRole('button', { name: 'Next', exact: true }).click();
    const appFlow = page.getByRole('button', { name: 'Follow up 02 in Customer hub', exact: true });
    await expect(page.getByRole('row').filter({ has: appFlow })).toContainText('failed');
    await appFlow.click();
    await expect(page).toHaveURL(/flow=flow-18\b/);
    await page.getByRole('button', { name: 'Back to flows', exact: true }).click();
    await expect(search).toHaveValue('Follow up');
    await expect(appFlow).toBeFocused();
    await expect(page.getByRole('navigation', { name: 'Flow pages' })).toContainText('13–23 of 23 flows');
    await search.fill('02 customer');
    await page.getByLabel('Show flows from').selectOption('app-one');
    await status.getByRole('button', { name: /Disabled 1/ }).click();
    await page.getByRole('switch', { name: 'Enable Follow up 02 in Customer hub' }).click();
    await expect(page.getByText(/Enable "Follow up 02" in Customer hub/)).toBeVisible();
    await page.getByRole('button', { name: 'Cancel', exact: true }).click();
    await search.press('Enter');
    await expect(page).toHaveURL(/flow=flow-18\b/);
    await page.getByRole('button', { name: 'Back to flows', exact: true }).click();
    await expect(search).toHaveValue('02 customer');
    await expect(page.getByLabel('Show flows from')).toHaveValue('app-one');
    await expect(status.getByRole('button', { name: /Disabled 1/ })).toHaveAttribute('aria-pressed', 'true');
    await page.getByRole('button', { name: /Follow up 02 failed Customer hub/ }).click();
    await expect(page).toHaveURL(/flow=flow-18\b/);
    await expect(page.getByRole('heading', { name: 'Run history', exact: true })).toBeVisible();
    // Mobile history is a modal. On desktop the History toolbar button toggles the side panel.
    await page.getByRole('button', { name: width < 768 ? /^Close run history$/i : /^History$/ }).click();
    await page.getByRole('button', { name: 'Back to flows', exact: true }).click();
    await page.getByRole('button', { name: 'Open AI services', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'OAIY services', exact: true })).toBeVisible();
    await expect(page.getByText('Local Qwen', { exact: true })).toBeVisible();
    await page.screenshot({ path: testInfo.outputPath('oaiy-services.png'), fullPage: true });
    expect(errors).toEqual([]);
  });
}
