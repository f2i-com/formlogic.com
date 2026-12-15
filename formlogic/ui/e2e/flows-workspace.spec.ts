import { test, expect, type Page } from '@playwright/test';

/**
 * Smoke for the first-class Flows workspace (nav swap + @xyflow editor).
 * Runs against the live WAMP stack like the other e2e specs.
 */

const EMAIL = process.env.E2E_EMAIL || 'test@example.com';
const PASSWORD = process.env.E2E_PASSWORD || 'password123';

async function login(page: Page) {
  await page.goto('/login');
  await page.locator('input[type="email"]').fill(EMAIL);
  await page.locator('input[type="password"]').fill(PASSWORD);
  await page.getByRole('button', { name: /sign ?in|log ?in/i }).click();
  await page.waitForURL((url) => !url.pathname.startsWith('/login'), { timeout: 20_000 });
}

test.describe('flows workspace', () => {
  test('Automations is a top-level nav item and the editor renders a created flow', async ({ page }) => {
    test.setTimeout(120_000);
    await login(page);

    const API = process.env.E2E_API_URL || 'http://api.formlogic.local';
    // Isolation: remove any E2E-created workspace flows left by a prior run (fixed slug would collide).
    const cleanup = () => page.evaluate(async (API) => {
      const m = document.cookie.match(/(?:^|;\s*)formlogic_csrf=([^;]*)/);
      const token = m ? decodeURIComponent(m[1]) : '';
      const list = await (await fetch(API + '/api/flows', { credentials: 'include' })).json().catch(() => null);
      for (const f of list?.flows ?? []) {
        if (/^e2e-smoke/i.test(String(f.slug))) {
          await fetch(API + '/api/flows/' + f.id, { method: 'DELETE', credentials: 'include', headers: { 'X-CSRF-Token': token } });
        }
      }
    }, API);
    await cleanup();

    await page.goto('/forms');
    const workspace = page.getByRole('navigation', { name: 'Workspace', exact: true });
    await workspace.getByRole('link', { name: 'Automations', exact: true }).click();
    await expect(page).toHaveURL(/\/flows/);
    // The page's two sections are links under its header; "Create a flow" holds the form.
    const newFlow = page.getByRole('navigation', { name: 'Automation workspace' }).getByRole('link', { name: 'Create a flow', exact: true });
    await expect(newFlow).toBeVisible({ timeout: 30_000 });

    await newFlow.click();
    // The form: name field + "Create in" + starting-point cards + "Create flow".
    await expect(page.getByText(/new flow/i).first()).toBeVisible({ timeout: 15_000 });
    const nameInput = page.getByLabel('Flow name');
    if (await nameInput.isVisible().catch(() => false)) {
      await nameInput.fill('E2E Smoke Flow');
    }
    // Pick the "Blank flow" starter card, then confirm.
    await page.getByText('Blank flow', { exact: true }).first().click().catch(() => {});
    await page.getByRole('button', { name: 'Create flow', exact: true }).click();

    // The @xyflow canvas mounts (react-flow root) — proves the editor renders.
    await expect(page.locator('.react-flow').first()).toBeVisible({ timeout: 20_000 });

    await cleanup();
  });

  test('Settings opens from the account menu outside primary workspace links', async ({ page }) => {
    await login(page);
    await page.goto('/flows');
    const workspace = page.getByRole('navigation', { name: 'Workspace', exact: true });
    await expect(workspace).toBeVisible();
    await expect(workspace.getByRole('link', { name: 'Settings', exact: true })).toHaveCount(0);
    await page.getByRole('button', { name: /^User menu\b/ }).click();
    const account = page.getByRole('region', { name: 'Workspace and account' });
    await account.getByRole('link', { name: 'Settings', exact: true }).click();
    await expect(page).toHaveURL(/\/settings/);
    await expect(page.getByRole('heading', { name: 'Settings', level: 1 })).toBeVisible();
  });
});
