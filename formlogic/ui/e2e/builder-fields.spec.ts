import { expect, test } from '@playwright/test';

// Full editing interactions on each layout tier, with all API calls isolated
// from the local workspace (including autosaves).
test.describe('Builder field editing', () => {
  test.use({ serviceWorkers: 'block' });

  for (const width of [1440, 960, 320]) {
    test('search, rename and reposition a question at ' + width + 'px', async ({ page }) => {
      await page.setViewportSize({ width, height: 740 });
      const form = {
        id: 'workshop', title: 'Workshop registration', status: 'draft', settings: {}, theme: {},
        fields: [
          { id: 'name', type: 'short_text', label: 'Name' },
          { id: 'source', type: 'hidden', label: 'Source of this registration link' },
          ...Array.from({ length: 12 }, (_, i) => ({ id: 'guest' + i, type: 'short_text', label: 'Guest ' + (i + 1) })),
        ].map((field, order) => ({ ...field, order, required: false, properties: {} })),
      };
      await page.addInitScript(() => {
        localStorage.setItem('formlogic_storage_mode', 'api');
        localStorage.setItem('formlogic-forms', JSON.stringify({ state: { forms: [], storageMode: 'api', pendingDeletions: [] }, version: 0 }));
      });
      await page.route('**/api/**', route => {
        const path = new URL(route.request().url()).pathname;
        if (route.request().method() === 'GET') {
          if (path.endsWith('/auth/me')) return route.fulfill({ json: { user: { id: 'owner', name: 'Owner' } } });
          if (path.endsWith('/forms')) return route.fulfill({ json: { forms: [form], count: 1 } });
          if (path.endsWith('/forms/workshop')) return route.fulfill({ json: { form } });
        }
        return route.fulfill({ json: { success: true, bindings: [], contexts: [], installations: [], notices: [], apps: [] } });
      });

      await page.goto('/builder/workshop');
      const search = page.getByRole('textbox', { name: 'Search field types' });
      const label = page.getByRole('textbox', { name: 'Label', exact: true });
      const cards = page.getByRole('button', { name: /^Edit field:/ });
      const openPalette = async () => {
        if (!await search.isVisible()) await page.getByRole('button', { name: 'Add field', exact: true }).first().click();
        await expect(search).toBeInViewport();
      };
      await expect(cards).toHaveCount(14);
      if (width === 320) expect((await cards.nth(1).boundingBox())!.height).toBeLessThan(110);
      await openPalette();
      await search.fill('number');
      // Phone, Rating and Scale also mention "number" in their descriptions.
      await search.press('Enter');
      await expect(label).toBeFocused();
      await expect(label).toHaveValue('Number');
      await page.keyboard.type('Adults attending');
      await expect(cards.last()).toContainText('Adults attending');
      await expect(cards.last()).toBeInViewport();
      const position = page.getByRole('combobox', { name: 'Position' });
      await position.selectOption({ label: '2. Before Source of this registration link' });
      await expect(cards.nth(1)).toContainText('Adults attending');
      await page.getByRole('button', { name: 'Move field up' }).click();
      await expect(cards.first()).toContainText('Adults attending');
      await expect(page.getByRole('button', { name: 'Move field up' })).toBeDisabled();

      if (width === 320) {
        await page.keyboard.press('Escape');
        await expect(cards.first()).toBeFocused();
      } else {
        await cards.first().click();
        await page.keyboard.press('Control+ArrowDown');
        await expect(cards.nth(1)).toContainText('Adults attending');
      }
      // At tablet width settings now occupy the space where the palette was.
      await openPalette();
      await search.fill('text');
      await search.press('ArrowDown');
      await search.press('Enter');
      await expect(label).toHaveValue('Your thoughts');
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
      expect(await page.pageErrors()).toEqual([]);
    });
  }
});
