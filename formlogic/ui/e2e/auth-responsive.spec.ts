import { expect, test } from '@playwright/test';

test.use({ serviceWorkers: 'block' });

for (const width of [320, 1440]) {
  test(`account forms fit at ${width}px and preserve the destination when switching`, async ({ page }) => {
    await page.setViewportSize({ width, height: 800 });
    await page.route('**/api/auth/me', route => route.fulfill({ status: 401, json: { message: 'Sign in' } }));
    const destination = '/apps/new?type=upload';
    await page.goto(destination);
    const signIn = page.getByRole('heading', { name: 'Sign in', exact: true });
    await expect(signIn).toBeVisible();
    await expect(page.getByRole('link', { name: 'FormLogic home' })).toHaveCount(1);
    await expect(page.getByRole('textbox', { name: 'Email' })).toHaveAttribute('autocomplete', 'username');
    await expect(page.getByRole('button', { name: 'Sign in', exact: true })).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width + 1);

    await page.getByRole('link', { name: 'Create one' }).press('Enter');
    await expect(page.getByRole('heading', { name: 'Create your account' })).toBeVisible();
    expect(new URL(page.url()).searchParams.get('redirect')).toBe(destination);
    const passwords = page.locator('input[autocomplete="new-password"]');
    await passwords.first().fill('sample-for-layout');
    await passwords.last().fill('different');
    await expect(page.getByText('Passwords do not match', { exact: true })).toBeVisible();
    await passwords.last().fill('sample-for-layout');
    await expect(page.getByText('Passwords do not match', { exact: true })).toBeHidden();
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width + 1);

    await page.getByRole('link', { name: 'Sign in', exact: true }).press('Enter');
    await expect(signIn).toBeVisible();
    expect(new URL(page.url()).searchParams.get('redirect')).toBe(destination);
  });
}
