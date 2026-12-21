'use strict';
const assert = require('node:assert/strict');

// Adapt the upstream first-run browser scenarios to an already populated guest.
// Keep all original business assertions, including the specific visit and dates.
module.exports = function dispatch(id, flow) {
  function after(anchor, steps) {
    assert.equal(flow.split(anchor).length, 2, 'Check the FL-' + id + ' browser flow near ' + anchor);
    flow = flow.replace(anchor, () => anchor + '\n' + steps);
  }
  if (id === 12) {
    // A guest save makes two trips, to move the stops and to refresh the week.
    after("await clickInShadow('#confirm-wet-weather-btn');", `
  await waitForShadow('#route-week-board [data-weekday="4"] [data-property-code="DEMO-PROP-02"][data-rain-shifted="1"]');`);
  }
  if (id === 21) {
    // The fixture allowances belong to the first project by code. Their
    // position in the list can vary when demo projects have matching dates.
    const firstCard = 'await waitForShadow(\'#room-choices-board [data-allowance-code="PC-DEMO-01"]\');';
    assert.ok(flow.includes(firstCard), 'Check builder selections setup');
    flow = flow.replace(firstCard, `
  await waitForShadow('#prj-picker option');
  await page.evaluate(() => {
    const picker = window.__SOFTN_HANDLE.shadowRoot.querySelector('#prj-picker');
    const project = Array.from(picker.options).find(option => option.text.trim().startsWith('PRJ-DEMO-01'));
    if (!project) throw Error('Missing sample project PRJ-DEMO-01');
    picker.value = project.value;
    picker.dispatchEvent(new Event('change', { bubbles: true }));
  });
  ` + firstCard);
  }
  if (id === 22) {
    // Wait for the receipt confirmation before leaving the issued sheet list.
    after("    btn?.click();\n  });", `
  await page.waitForFunction(() =>
    window.__SOFTN_HANDLE.shadowRoot.textContent.includes('Recorded receipt acknowledgement from'),
    undefined, { timeout: 15000 });`);
  }
  if (id === 38) {
    // The wizard selects account 01. A fresh guest opens the first sorted account instead.
    after("await clickNavByLabel('Access & Billing');", `
  await waitForShadow('#bk-switcher option[value="DEMO-BKG-01"]');
  await page.evaluate(() => {
    const picker = window.__SOFTN_HANDLE.shadowRoot.querySelector('#bk-switcher');
    picker.value = 'DEMO-BKG-01';
    picker.dispatchEvent(new Event('change', { bubbles: true }));
  });`);
  }
  if (id === 39) {
    // The public viewer starts on tomorrow's edition. Use the app's holiday
    // shortcut, and wait for the selected day's figures before testing them.
    after("await waitShadow('#subscriber-week-grid');", `
  await waitShadow('#btn-date-fri-holiday');
  await clickShadow('#btn-date-fri-holiday');
  await waitShadow('#bundle-tally-panel[data-target-date="2026-08-14"]');`);
    after("await clickShadow('#btn-save-settings');", `
  await page.waitForFunction(() =>
    window.__SOFTN_HANDLE.shadowRoot.textContent.includes('Newsagency settings updated.'),
    undefined, { timeout: 15000 });`);
  }
  if ([41,42,49].includes(id)) {
    // Do not leave the settings page before the post-save refresh completes.
    after("await clickShadow('#btn-save-settings');", `
  await page.waitForFunction(() =>
    window.__SOFTN_HANDLE.shadowRoot.textContent.includes('settings saved.'),
    undefined, { timeout: 15000 });`);
  }
  return flow;
};
