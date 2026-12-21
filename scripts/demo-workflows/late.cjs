'use strict';

// The application repos ship Playwright exercises for an empty SoftN install.
// In the guest frame the host has already performed first-run setup. Identify
// the reviewed setup interval and leave all the subsequent workflow steps in
// place. Refuse to run against a changed setup boundary.
const fs = require('node:fs');
const path = require('node:path');

function endsSetup(line, id) {
  // Some wizards submit after selecting sample data, others let the user
  // load sample data only after initial setup has completed.
  if (id === 153 || id === 159) return /^  await clickShadow\(.*-submit"\]/.test(line);
  if (id === 220 || id === 225 || id === 233) {
    return /^  await (?:clickShadow|evalShadow).*#(?:btn-load-demo|load-demo-btn)'/.test(line);
  }
  if (/^  await (?:clickShadow\(|evalShadow\(\(sr\) => sr\.querySelector\()/.test(line)) {
    return /(?:setup|wizard-|wiz-|load-demo)/.test(line);
  }
  return /^  await waitText\('\.(?:bq|sp|fl)-brand-title'/.test(line) ||
    /^  await clickShadowButton\('(?:Save & Open (?:Packing Desk|Broadcast Grid)|Launch (?:Exhibition Operations|UAT Control Desk)|Open Editorial Workspace)'\)/.test(line);
}

module.exports = async function run({ page, frame, slug, width, assert, folder }) {
  const id = Number(slug.split('-')[1]);
  const origin = new URL(frame.url());
  assert(['127.0.0.1', 'localhost'].includes(origin.hostname));
  assert(origin.pathname.includes('/demo/frame/') && origin.pathname.includes('/' + slug + '/'));
  assert(id >= 151 && id <= 250 && path.basename(folder).toLowerCase() === 'fl-' + id);
  const file = path.join(folder, 'tests', 'browser-flow.mjs');
  const lines = fs.readFileSync(file, 'utf8').split(/\r?\n/);
  const begin = lines.findIndex(l => /^  await /.test(l));
  const end = lines.findIndex(line => endsSetup(line, id)) + 1;
  assert(begin > 0 && end > begin && end - begin <= 21 && /^  await wait/.test(lines[begin]));
  assert(/(?:wiz|setup|configure)/i.test(lines.slice(begin, begin + 2).join(' ')), 'Expected first-run wizard');
  await frame.waitForFunction(() => document.body.innerText.length > 70 && document.querySelector('button'));
  const wizard = await frame.locator([
    '#setup-wizard', '#btn-setup-demo', '[data-testid="setup-wizard"]',
    '#fl-wizard-heading', '[id^="wiz-"]', '#setup-org-name', '#setup-load-demo-btn',
    '[data-testid="wiz-load-demo"]', '[data-testid="setup-demo-btn"]', '[data-testid="setup-load-demo"]',
  ].join(',')).first().isVisible();
  if (!wizard) lines.splice(begin, end - begin);
  let flow = lines.join('\n');
  // Demo titles and currencies are those of the site's guest template.
  if (!wizard && id === 173) flow = flow.replaceAll('Bayside Links Golf Club', 'Golf Competition Tee Sheets & Results');
  if (!wizard && id === 182) flow = flow.replaceAll('Southern Bayside Community Relief', 'Volunteer Shift & Availability Coordination');
  // "returned" already appears on the Pantry summary before cancellation.
  // Require the success message after the stock release and its refresh.
  if (id === 183) {
    const match = "await waitShadowText('returned');";
    assert(flow.includes(match), 'Review the pantry cancellation assertion');
    flow = flow.replace(match, "await waitShadowText('reserved unit(s) to available stock.');");
  }
  if (!wizard && id === 191) flow = flow.replaceAll('Charlotte & Liam', 'Wedding Reception');
  if (!wizard && id === 249) flow = flow.replace("txt.includes('$2.00')", "txt.includes('USD 2.00')");
  if (!wizard && id === 250) {
    const restore = flow.indexOf("await selectSafeOption('#settings-currency', 'AUD')");
    assert(restore > 0);
    flow = flow.slice(0, restore).replaceAll('A$', 'US$') + flow.slice(restore);
  }
  if (!wizard && [195, 197].includes(id)) {
    // Opening on an empty live calendar conceals the sample bookings.
    // Do not switch tabs here. The visitor must see the data immediately.
    const active = id === 195 ? '.is-active' : '.pb-btn-primary';
    await frame.locator('#btn-scope-demo' + active).waitFor({ state: 'visible', timeout: 8000 });
  }
  if (!wizard && id === 241) flow = flow.replace("initialFees.includes('A$')", () => "initialFees.includes('US$')");
  // An anonymous visitor does not inherit an installer's reviewer name.
  if (id === 201) {
    flow = flow.replace("await setInputVal('#app-note',", "await setInputVal('#app-reviewer', 'Alex Rivers');\n  await setInputVal('#app-note',");
  }
  // The guest may still be refreshing after the previous write when the
  // next control first renders. Let Playwright wait for it to be enabled.
  if (id === 194) {
    flow = flow.replace("await evalShadow((sr) => sr.querySelector('#btn-open-audit').click());",
      "await page.pressControl('#btn-open-audit');");
  }
  if (id === 201) {
    flow = flow.replace(/await clickShadow\('(\[data-testid="submit-(?:approve-rev|release-ticket)"\])'\);/g,
      (_, sel) => "await page.pressControl('" + sel + "');");
  }
  if (flow.includes("save-settings") || flow.includes("settings-save")) {
    // Save can finish rerendering a KPI before the rest of the form is
    // interactive again. Wait for each real settings write and reload.
    flow = flow.replace(/^  await (?:clickShadow\(|evalShadow\(\(sr\) => sr\.querySelector\()'([^']*(?:save-settings|settings-save)[^']*)'.*;$/gm,
      (_, selector) => '  await page.saveSettings(' + JSON.stringify(selector) + ');');
  }
  // The original pointer helper uses top-level coordinates. Click the same
  // selector inside the frame so the browser handles nested scrolling.
  if (flow.includes('const mouseSelect =')) {
    flow = flow.replace('await page.mouse.click(box.x, box.y);', 'await page.pressControl(triggerSel);')
               .replace('await page.mouse.click(opt.x, opt.y);', 'await page.pressOption(optionNeedle);');
  }
  if (!wizard && [151,157,166,176].includes(id)) {
    // These four flows create their own initial records and later verify
    // the app's sample-data loader. Clear only the private demo rows.
    if (id === 157) await frame.getByRole('button',{ name: 'Settings', exact: true }).first().click();
    const clear = frame.getByRole('button', { name: 'Reset Demo Data', exact: true }).first();
    await clear.click({ timeout: 4500 });
    await clear.waitFor({ state: 'hidden', timeout: 5000 });
    if (id === 157) {
      await frame.locator('#set-prefix').fill('BOT-');
      await frame.locator('#set-next-seq').fill('1001');
      await frame.getByRole('button', { name: 'Save Settings', exact: true }).click();
      await frame.waitForTimeout(350);
    }
  }
  // Preserve the actual sandbox DOM, response bytes, and frame fetch shim.
  await frame.evaluate(() => {
    window.__SOFTN_HANDLE = {
      shadowRoot: document.body,
      async fetchApi(method, path) {
        const res = await fetch(path, { method });
        return { status: res.status, text: await res.text() };
      },
      backendTransport: {
        async fetch({ path, ...params }) {
          const res = await window.fetch(path, params);
          return { status: res.status, body: await res.arrayBuffer() };
        },
      },
    };
    const tabIndex = document.body.getAttribute('tabindex');
    document.body.tabIndex = -1;
    document.body.focus({ preventScroll: true });
    if (tabIndex === null) document.body.removeAttribute('tabindex');
    else document.body.setAttribute('tabindex', tabIndex);
  });
  const frameElement = await frame.frameElement();
  await frameElement.scrollIntoViewIfNeeded();
  const driver = {
    evaluate: (...args) => frame.evaluate(...args),
    waitForTimeout: t => frame.waitForTimeout(t),
    waitForFunction: async (fn, arg, options) => {
      if (options === undefined && arg && Object.keys(arg).join() === 'timeout') {
        options = arg;
        arg = undefined;
      }
      try {
        return await frame.waitForFunction(fn, arg, options);
      } catch (e) {
        throw new Error(e.message + ' ' + String(fn).slice(0, 180) + ' ' + JSON.stringify(arg)?.slice(0, 140));
      }
    },
    async saveSettings(selector) {
      const [res] = await Promise.all([
        page.waitForResponse(r => r.url().endsWith('/demo/request') &&
          r.request().postDataJSON()?.path === '/api/settings' &&
          r.request().postDataJSON().method !== 'GET', { timeout: 10000 }),
        frame.locator(selector).click(),
      ]);
      assert(res.ok(), 'Settings update failed with HTTP ' + res.status());
      await frame.waitForLoadState('networkidle', { timeout: 12000 });
    },
    keyboard: page.keyboard,
    pressControl: sel => frame.locator(sel).click(),
    pressOption: text => frame.locator('[role="option"]:visible').filter({ hasText: text }).first().click(),
    viewportSize: () => page.viewportSize(),
    mouse: {
      async click(x, y) {
        const box = await frameElement.boundingBox();
        await page.mouse.click(box.x + x, box.y + y);
      },
    },
  };
  const { runBrowserActions } = await import('data:text/javascript;base64,' + Buffer.from(flow).toString('base64'));
  try {
    await runBrowserActions(driver, { viewportName: width <= 640 ? 'mobile' : 'desktop' });
    return 'FL-' + id + ' ' + slug.slice(7).replaceAll('-', ' ') + ' browser acceptance flow';
  } finally {
    await frame.evaluate(() => { delete window.__SOFTN_HANDLE; }).catch(() => {});
  }
};