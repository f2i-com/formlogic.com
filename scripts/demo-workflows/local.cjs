'use strict';

// The sandbox holds two sets of records. Switch away from the sample data to
// test the actual entry forms, then switch back and forth to verify a fresh read.
const button = (scope, name) => scope.getByRole('button', { name, exact: typeof name === 'string' });
const click = (scope, name) => button(scope, name).click();
async function fill(root, fields) {
  for (const [name, value] of Object.entries(fields)) await root.locator('[name="' + name + '"]').fill(value);
}

async function walks(frame, expect, day) {
  const app = frame.locator('main.walking');
  const walk = dog => app.locator('article.walk').filter({ has: frame.getByRole('heading', { name: dog, exact: true }) });
  const goToDate = () => app.getByLabel('Go to date').fill(day);
  const confirm = async (dog, action) => {
    await click(walk(dog), action);
    await expect(app.locator('.prompt')).toContainText(dog);
    await click(app.locator('.prompt'), action);
  };
  const book = async (dog, start) => {
    await click(app, 'Book walk');
    await fill(app, { dog_name: dog, client_name: 'Morgan', phone: '0491570006', suburb: 'Enmore',
      start_time: start, notes: 'Meet at the park gate.' });
    await expect(app.locator('[name="walk_date"]')).toHaveValue(day);
  };

  await click(app, 'Back to my walks');
  // Exercise the availability editor without enabling any phone integration.
  await click(app, 'Phone bookings');
  await click(app, 'Book automatically');
  await fill(app, { start_time: '08:00', end_time: '08:15' });
  await expect(app.getByRole('alert')).toContainText('at least one 30-minute walk');
  await expect(button(app, 'Save settings')).toBeDisabled();
  await fill(app, { end_time: '16:30' });
  await expect(button(app, 'Save settings')).toBeEnabled();
  await click(app, 'Go back');
  // Always test the currently displayed week, even on a Sunday.
  await click(app, 'Today');
  const today = app.locator('.week [aria-current="date"]');
  const selected = app.locator('.week [aria-pressed="true"]');
  await app.locator('.week [aria-pressed="false"]').first().click();
  await expect(today).toHaveAttribute('aria-pressed', 'false');
  await expect.poll(() => app.locator('.week').evaluate(week => {
    const fill = selector => getComputedStyle(week.querySelector(selector)).backgroundColor;
    return fill('[aria-current="date"]') !== fill('[aria-pressed="true"]');
  }), { message: 'Today and the selected date should have distinct backgrounds' }).toBe(true);
  await expect(selected).toHaveCount(1);
  await goToDate();
  await book('Pip', '09:00');
  await click(app, '45 min');
  // A second activation before the save finishes must not duplicate the walk.
  await button(app, 'Confirm booking').dblclick();
  await expect(app.locator('.success')).toContainText('Walk booked for Pip.');
  await expect(walk('Pip')).toContainText('45 min');
  await click(walk('Pip'), 'Edit / reschedule');
  await fill(app, { start_time: '09:30' });
  await click(app, 'Save changes');
  await expect(walk('Pip')).toContainText('9:30 am');
  await expect(walk('Pip')).toContainText('10:15 am');

  await book('Loki', '10:00');
  await expect(app.getByRole('alert')).toContainText('overlaps Pip');
  await expect(button(app, 'Confirm booking')).toBeDisabled();
  await click(app, 'Use 10:15 am');
  await expect(app.locator('[name="start_time"]')).toHaveValue('10:15');
  await click(app, 'Confirm booking');
  await expect(walk('Loki')).toContainText('10:15 am');
  await confirm('Loki', 'Cancel walk');
  await expect(app.locator('.success')).toContainText('Walk cancelled.');
  await confirm('Pip', 'Mark complete');
  await expect(app.locator('.success')).toContainText('Walk marked complete.');

  await click(app, 'View sample walks');
  await expect(walk('Pip')).toHaveCount(0);
  await click(app, 'Back to my walks');
  await goToDate();
  await click(app, 'Refresh schedule');
  await expect(button(app, 'Refresh schedule')).toBeEnabled();
  await expect(app.locator('article.walk')).toHaveCount(2);
  await expect(app.locator('article.walk button')).toHaveCount(0);
  await expect(walk('Pip')).toContainText('completed');
  await expect(walk('Pip')).toContainText('Meet at the park gate.');
  await expect(walk('Loki')).toContainText('cancelled');
  await expect(app.locator('.summary')).toContainText(/1 of 1 complete.*1 cancelled/);
  return 'Validated phone booking hours, booked and rescheduled a 45-minute walk, blocked a clash, booked the suggested time, cancelled it and verified both final states after refresh.';
}

async function orders(frame, expect, day) {
  const app = frame.locator('main.food');
  const ticket = app.locator('article.ticket').filter({ hasText: 'Morgan' });
  const dish = async (name, price) => {
    await click(app, 'Add dish');
    await fill(app, { dish: name, price });
    await click(app, 'Save dish');
    await expect(app.locator('.menu .dish').filter({ hasText: name })).toContainText('$' + price);
  };
  await click(app, 'Back to my kitchen');
  await expect(app.locator('.banner')).toHaveCount(0);
  await click(app, 'Menu');
  await dish('Tofu bowl', '18.50');
  await dish('Lemon soda', '4.50');
  await click(app, 'New order');
  await click(app, 'Add Tofu bowl');
  await click(app, 'Add Tofu bowl');
  await click(app, 'Add Lemon soda');
  await expect(app.locator('.total')).toContainText('$41.50');
  await click(app, 'Remove Tofu bowl');
  await fill(app, { client_name: 'Morgan', phone: '0491570006', pickup_date: day, pickup_time: '19:30', notes: 'No onion' });
  await click(app, 'Review order · $23.00');
  await expect(app.locator('.preview')).toContainText('19:30');
  await click(app, 'Edit order');
  await expect(app.locator('[name="notes"]')).toHaveValue('No onion');
  await click(app, 'Review order · $23.00');
  await button(app, 'Accept order · $23.00').dblclick();
  await expect(app.locator('.notice')).toContainText('Order accepted');
  await expect(ticket).toContainText('No onion');
  await expect(ticket).toContainText('$23.00');
  await click(ticket, /^Start cooking/);
  await expect(ticket).toHaveClass(/\bpreparing\b/);
  await click(ticket, /^Mark ready/);
  await expect(ticket).toHaveClass(/\bready\b/);
  await click(ticket, /^Collect/);
  await expect(app.locator('.prompt')).toContainText('Morgan');
  await click(app, 'Mark collected');
  await expect(app.locator('.notice')).toContainText('Collected');
  await expect(ticket).toHaveCount(0);

  // Keep the original ticket price in History, even after a menu edit.
  await click(app, 'Menu');
  await click(app, 'Edit Tofu bowl');
  await fill(app, { price: '20.00' });
  await click(app, /Available to order/);
  await click(app, 'Save dish');
  await expect(app.locator('.menu .dish').filter({ hasText: 'Tofu bowl' })).toContainText('Sold out');
  await click(app, 'New order');
  await expect(button(app, 'Add Tofu bowl')).toHaveCount(0);
  await click(app, 'Add Lemon soda');
  await fill(app, { client_name: 'Charlie', phone: '0491570007', pickup_date: day, pickup_time: '19:45' });
  await click(app, 'Review order · $4.50');
  await click(app, 'Accept order · $4.50');
  const cancelled = app.locator('article.ticket').filter({ hasText: 'Charlie' });
  await click(cancelled, /^Cancel order/);
  await expect(app.locator('.prompt')).toContainText('Charlie');
  await click(app, 'Cancel order');
  await expect(app.locator('.notice')).toContainText('Cancelled');
  await expect(app.locator('article.ticket')).toHaveCount(0);

  await click(app, 'View sample kitchen');
  await expect(app.locator('.banner')).toBeVisible();
  await click(app, 'Back to my kitchen');
  await expect(app.locator('.banner')).toHaveCount(0);
  await click(app, 'History');
  await expect(app.locator('article.ticket')).toHaveCount(2);
  await expect(app.locator('article.ticket button')).toHaveCount(0);
  await expect(cancelled).toHaveClass(/\bcancelled\b/);
  await app.getByLabel('Find a ticket').fill('0491 570 006');
  await expect(cancelled).toHaveCount(0);
  await expect(ticket).toHaveClass(/\bcollected\b/);
  for (const detail of ['Tofu bowl', 'Lemon soda', '19:30', 'No onion', '$23.00']) await expect(ticket).toContainText(detail);
  return 'Created two dishes, changed quantities, reviewed and accepted a $23 pickup order, cooked it, marked it ready and collected, cancelled a second order and checked the original price in History after a menu edit.';
}

module.exports = async function local({ frame, slug, expect, assert }) {
  assert.ok(['dog-walking', 'food-orders'].includes(slug));
  assert.ok(new URL(frame.url()).pathname.startsWith('/api/packs/catalog/' + slug + '/demo/frame/'), 'Requires a temporary demo frame');
  // Use the app's local day, including when the runner and the browser use different time zones.
  const day = await frame.evaluate(() => {
    const d = new Date();
    d.setDate(d.getDate() + 1);
    return [d.getFullYear(), String(d.getMonth() + 1).padStart(2, '0'), String(d.getDate()).padStart(2, '0')].join('-');
  });
  // Each write is followed by a fresh server read before the page changes.
  const check = expect.configure({ timeout: 15000 });
  return slug === 'dog-walking' ? walks(frame, check, day) : orders(frame, check, day);
};
