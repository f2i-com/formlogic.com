'use strict';
const fs = require('node:fs');
const path = require('node:path');

// The public demo has already completed the wizard. These scenarios open a
// blank workspace first and load sample data later, via real guest controls.
const fresh = [96,104,112,113,123,134,141];
const finalSetup = {17:60,22:60,96:64,100:56,104:72,108:57,112:74,113:56,118:57,123:101,125:65,127:57,134:106,135:57,137:117,141:99,142:57,145:117,148:57,149:117};

module.exports = async function early({page,frame,slug,width,folder,assert}) {
  const id = Number(slug.slice(3,6));
  const lines = fs.readFileSync(path.join(folder,'tests','browser-flow.mjs'),'utf8').split(/\r?\n/);
  const start = lines.findIndex(line => /^ *await .*(wizard|setup|load-demo)/i.test(line));
  const last = finalSetup[id] ?? lines.findIndex((line,index) =>
    index >= start && /^ *await click.*(demo|sample|wizard-actions)/i.test(line));
  assert(start > 0 && last > start && last - start < 25 && /await click|^ *\}\);/.test(lines[last]), 'Unexpected wizard boundary for '+id);
  const wizard = await frame.locator('#setup-wizard,#btn-setup-demo,[data-testid="setup-wizard"],#fl-wizard-heading').first().isVisible();
  if (!wizard) {
    lines.splice(start,last-start+1);
    if (fresh.includes(id)) {
      const clear = frame.getByRole('button',{name:/^(Reset|Clear) Demo Data$/i}).first();
      // Dashboard polling can keep the parent page busy. Wait for this
      // app's reset and the resulting bootstrap, even on a fast response.
      let resetSeen = false;
      const [reload] = await Promise.all([
        page.waitForResponse(response => {
          if (response.frame() !== frame || !response.url().endsWith('/demo/request')) return false;
          const {method, path} = response.request().postDataJSON();
          if (method === 'POST' && path === '/api/demo/reset' && response.ok()) resetSeen = true;
          return resetSeen && method === 'GET' && path === '/api/bootstrap';
        },{timeout:15000}),
        clear.click({timeout:4000}),
      ]);
      assert(reload.ok(), 'Could not reload after clearing demo data');
      await reload.finished();
      await clear.waitFor({state:'hidden',timeout:4500});
    }
  }
  // A seeded workspace can sort a different record first. Select the exact
  // sample that the upstream flow checks before running its assertions.
  const select = {
    70: '[data-ticket-id="demo_tkt_1"]',
    75: 'button[data-order-code="DEMO-ORD-01"]',
    85: 'button[data-select-build="demo_bld_1"]',
    94: '[data-trace-chip="BAT-DEMO-01"]',
    101: 'button.nur-queue-item:has-text("DEMO-PRP-101")',
  }[id];
  if (id === 27) await frame.locator('#job-switcher').selectOption('DEMO-JOB-01');
  if (select) await frame.locator(select).first().click();
  if (id === 75) {
    // Selecting the order updates its header first. Wait for the piece
    // weights and billing basis of that order, not the initial order.
    await frame.waitForFunction(() => document.querySelector('button[data-order-code="DEMO-ORD-01"]')?.getAttribute('aria-selected') === 'true' &&
      document.querySelector('#kpi-final-total')?.textContent.includes('139.68'));
  }
  let flow = require('./dispatch.cjs')(id,lines.join('\n'));
  if (id === 52) {
    const decision = "await clickShadow('#btn-record-decision');";
    assert(flow.includes(decision));
    flow = flow.replace(decision, "await page.waitForFunction(() => Boolean(document.querySelector('#btn-record-decision:enabled')));"+decision);
  }
  // The public sample is in USD, whereas the fresh setup scripts choose AUD.
  if (id === 92) flow = flow.replace("'+$7.48'", "'+US$7.48'").replace("'-$'", () => "'-US$'");
  if (id === 93) flow = flow.replaceAll('A$', 'US$');
  if (id === 113) flow = flow.replace('await waitShadow(`tr[data-machine-code="${code}"]`);', s => s+'\n    await page.waitForTimeout(180);');
  if (id === 112) flow = flow.replaceAll('BBQ-0001', 'DKT-0001')
    .replace('page.mouse.click(fulBox.x, fulBox.y)', "page.selectOption('Fulfilled')")
    .replace('page.mouse.click(allBox.x, allBox.y)', "page.selectOption('All Order Statuses')");
  // Give the shipped SoftN browser tests the document used by this iframe
  // and the real sandbox transport. All data stays in the disposable copy.
  await frame.evaluate(() => {
    window.__SOFTN_HANDLE = {
      shadowRoot:document.body,
      backendTransport: { async fetch({path,...options}) {
        const response = await window.fetch(path,options);
        return {status:response.status,body:await response.arrayBuffer()};
      }},
    };
    document.body.tabIndex = -1;
    document.body.focus({preventScroll:true});
  });
  const element = await frame.frameElement();
  await element.scrollIntoViewIfNeeded();
  const pending = new Set();
  const begin = request => { if (request.url().endsWith('/demo/request')) pending.add(request); };
  const end = request => pending.delete(request);
  page.on('request', begin).on('requestfinished', end).on('requestfailed', end);
  // The hosted demo may refresh a record after a write. Keep the original
  // UI assertions, but wait for the actual redraw instead of a fixed sleep.
  async function settle(ms) {
    await frame.waitForTimeout(ms);
    const until = Date.now()+12000;
    while (pending.size && Date.now()<until) {
      await frame.waitForTimeout(100);
      if (!pending.size) await frame.waitForTimeout(160);
    }
  }
  const driver = {
    evaluate: (...args) => frame.evaluate(...args),
    evaluateHandle: (...args) => frame.evaluateHandle(...args),
    keyboard: page.keyboard, viewportSize: () => page.viewportSize(),
    selectOption: name => frame.getByRole('option',{name,exact:true}).click(),
    mouse: { async click(x,y) {
      // Keep the selected option in view in both nested viewports.
      await element.evaluate((el, y) => {
        const rect = el.getBoundingClientRect();
        if (rect.top+y >= innerHeight-10 || rect.top+y < 60) {
          window.scrollBy({top:rect.top+y-innerHeight/2,behavior:'instant'});
        }
      }, y);
      const box = await element.boundingBox();
      await page.mouse.click(box.x+x,box.y+y);
    }},
    waitForTimeout: settle,
    async waitForFunction(fn,arg,options) {
      if (!options && arg && Object.keys(arg).join() === 'timeout') { options=arg; arg=undefined; }
      try { return await frame.waitForFunction(fn,arg,options); }
      catch(e) { throw Error(e.message+' '+String(fn).slice(0,155)+' '+JSON.stringify(arg)?.slice(0,100)); }
    },
  };
  const {runBrowserActions} = await import('data:text/javascript;base64,'+Buffer.from(flow).toString('base64'));
  try {
    const save = [51,59].includes(id) ? page.waitForResponse(r =>
      r.url().endsWith('/demo/request') && r.request().postDataJSON().method === 'PATCH' &&
      r.request().postDataJSON().path === '/api/settings' && r.ok(), {timeout:60000}) : undefined;
    await Promise.all([runBrowserActions(driver,{viewportName:width > 600 ? 'desktop' : 'mobile'}), save]);
    await settle(80);
    return slug.slice(7).replaceAll('-',' ')+' browser acceptance flow';
  } finally {
    page.off('request',begin).off('requestfinished',end).off('requestfailed',end);
    await frame.evaluate(() => { delete window.__SOFTN_HANDLE; }).catch(()=>{});
  }
};
