import { expect, test } from '@playwright/test';

test.use({ serviceWorkers: 'block' });

const workshop = {
  id: 'workshop', title: 'Workshop registration', status: 'published',
  description: 'Reserve a place at the workshop.',
  fields: [
    { id: 'name', type: 'short_text', label: 'Your name', required: true, properties: {}, order: 0 },
    { id: 'notes', type: 'long_text', label: 'Your notes', required: false, properties: {}, order: 1 },
  ],
  settings: {
    presentationMode: 'both', defaultPresentationMode: 'focused', showNigoDashboard: true,
    submitButtonText: 'Reserve my spot',
  },
  theme: { primaryColor: '#6941c6' },
};

test.beforeEach(async ({ page }) => {
  // No form start, response or session requests should reach the real API.
  await page.route('**/api/**', route => {
    const path = new URL(route.request().url()).pathname;
    if (path.endsWith('/public/forms/workshop')) return route.fulfill({ json: { form: workshop } });
    if (path.endsWith('/auth/me')) return route.fulfill({ json: { user: null } });
    return route.fulfill({ json: { success: true } });
  });
});

test('presentation controls leave the form title visible on a phone', async ({ page }) => {
  await page.setViewportSize({ width: 320, height: 700 });
  await page.goto('/form/workshop');
  const mode = page.getByRole('group', { name: 'Presentation mode' });
  const title = page.getByRole('heading', { name: 'Workshop registration' });
  for (const label of ['One at a time', 'All questions']) {
    await mode.getByRole('button', { name: label }).click();
    await expect(title).toBeInViewport();
    const controls = await mode.boundingBox();
    const heading = await title.boundingBox();
    expect(controls!.y + controls!.height).toBeLessThanOrEqual(heading!.y);
    await expect(page.getByRole('textbox', { name: /Your name/ })).toBeVisible();
  }
});

test('Next advances without submitting and only the final action sends the answers', async ({ page }) => {
  const submissions: unknown[] = [];
  await page.route('**/api/forms/workshop/responses', route => {
    if (route.request().method() === 'POST') submissions.push(route.request().postDataJSON().answers);
    return route.fulfill({ json: { response: { id: 'r1' } } });
  });
  await page.goto('/form/workshop');
  const name = page.getByRole('textbox', { name: /Your name/ });
  const next = page.getByRole('button', { name: 'Next', exact: true });
  const submit = page.getByRole('button', { name: 'Reserve my spot', exact: true });
  await next.click();
  await expect(page.getByText('This field is required', { exact: true })).toBeVisible();
  await expect(name).toBeFocused();
  await expect(submit).toHaveCount(0);
  await name.fill('Ada');
  await next.click();

  const notes = page.getByRole('textbox', { name: /Your notes/ });
  await expect(notes).toBeFocused();
  await expect(next).toHaveCount(0);
  await expect(page.getByRole('button', { name: /next question/i })).toHaveCount(0);
  await expect(submit).toBeInViewport();
  await notes.fill('Window seat');
  await notes.press('Enter');
  await expect(notes).toHaveValue('Window seat\n');
  expect(submissions).toHaveLength(0);

  await submit.click();
  await expect(page.getByRole('heading', { name: 'Thank you!' })).toBeFocused();
  await expect(page.getByText('Your response has been submitted successfully.')).toBeVisible();
  expect(submissions).toEqual([{ name: 'Ada', notes: 'Window seat\n' }]);
});

test('a phone preview ends with a simulation notice and never posts a response', async ({ page }) => {
  await page.setViewportSize({ width: 320, height: 700 });
  await page.addInitScript(() => {
    localStorage.setItem('formlogic_storage_mode', 'api');
    localStorage.setItem('formlogic-forms', JSON.stringify({ state: { forms: [], storageMode: 'api', pendingDeletions: [] }, version: 0 }));
  });
  await page.route('**/api/auth/me', route => route.fulfill({ json: { user: { id: 'owner', name: 'Owner' } } }));
  await page.route('**/api/forms', route => route.fulfill({ json: { forms: [workshop], count: 1 } }));
  await page.route('**/api/forms/workshop', route => route.fulfill({ json: { form: workshop } }));
  const submissions: string[] = [];
  page.on('request', request => {
    if (request.method() === 'POST' && request.url().endsWith('/responses')) submissions.push(request.url());
  });

  await page.goto('/preview/workshop');
  await page.getByRole('button', { name: 'All questions' }).click();
  const name = page.getByRole('textbox', { name: /Your name/ });
  await name.fill('Ada');
  await page.getByRole('button', { name: 'Reserve my spot' }).click();
  await expect(page.getByText('Preview only. No response was submitted.')).toBeVisible();
  await expect(page.getByText('You’ve reached the end of this form.')).toBeVisible();
  await expect(page.getByText(/submitted successfully/i)).toHaveCount(0);
  await page.getByRole('button', { name: 'Try again' }).click();
  await expect(name).toHaveValue('');
  expect(submissions).toHaveLength(0);
});
