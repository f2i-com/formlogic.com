'use strict';
const fs = require('node:fs');
const path = require('node:path');
const {pathToFileURL} = require('node:url');

const ts = require('node:module').createRequire(path.resolve(__dirname,'../../formlogic/ui/package.json'))('typescript');

// The redesigned apps (catalogue-designs.json) ship a browser test that starts on their own first page: fill in the
// setup, load the sample, then work with it. In the sandbox the setup is done and the sample is there, so the steps up
// to the sample are left out and the rest runs as it is. A test that first builds its own records and loads the sample
// late gets an empty workspace instead: the sample is removed the way a visitor does it, with the app's own button.
function steps(source, file) {
  const tree = ts.createSourceFile(file,source,ts.ScriptTarget.Latest,true,ts.ScriptKind.JS);
  const named = node => ts.isFunctionDeclaration(node) && node.modifiers?.some(m => m.kind === ts.SyntaxKind.ExportKeyword);
  const body = tree.statements.find(named).body.statements;
  const helper = node => ts.isFunctionDeclaration(node) || (ts.isVariableStatement(node) && node.declarationList.declarations.every(d =>
    d.initializer && (ts.isArrowFunction(d.initializer) || ts.isFunctionExpression(d.initializer))));
  return body.filter(node => !helper(node)).map(node => ({text:node.getText(),from:node.getStart(),to:node.getEnd(),
    value:ts.isVariableStatement(node) && (!node.getText().includes('await ')
      // A reading that a later step returns. It changes nothing.
      || node.declarationList.declarations.some(d => ts.isIdentifier(d.name) && /evaluate\(/.test(node.getText())
        && !/click|press|submit/i.test(node.getText()) && source.slice(node.getEnd()).split(d.name.text).length > 3))}));
}

function sandboxed(source, file) {
  const list = steps(source,file);
  const press = /click|press|submit/i;
  const sample = list.findIndex(s => press.test(s.text) && /demo|sample|example/i.test(s.text));
  const fresh = sample < 0 || sample > 12;
  let last = fresh ? list.findIndex(s => press.test(s.text)) : sample;
  // The sample can be a choice on the setup page, which is sent off after it.
  while (/(#|testid=.?["'])(wiz|setup)/.test(list[last+1]?.text || '')) last++;
  let flow = source;
  // The two apps without a setup page start empty, as they are once the sample is gone.
  if (!/#wiz|setup|load-demo|try-demo/i.test(list.slice(0,last+1).map(s => s.text).join())) {
    if (!fresh || !list.slice(0,4).some(s => s.text.includes('.empty'))) throw Error('Unexpected first page in '+file);
    return {flow,fresh};
  }
  if (last < 0 || last > 12) throw Error('Unexpected first page in '+file);
  for (const s of list.slice(0,last+1).reverse()) if (!s.value) flow = flow.slice(0,s.from)+flow.slice(s.to);
  // Some apps show their first page again once the sample is gone. Then the test runs from its beginning.
  const first = /['"`]([#[][^'"`]*(?:"[^"]*")?[^'"`]*)['"`]/.exec(list.slice(0,last+1).map(s => s.text).join('\n'))?.[1];
  return {flow,fresh,whole:source,first};
}

// Every request of the sandbox is a fresh start of the guest server. Waits written for the local engine run slower here.
const patience = 8;
const clock = `const RealDate = globalThis.Date, begun = RealDate.now();
const Date = class extends RealDate { static now() { return begun+(RealDate.now()-begun)/${patience}; } };
`;

// What an app's test relies on beyond the sample: the record the app opens right after loading it, where the sandbox
// starts with the most urgent one, or a choice made on the setup page: a name, a number series, the currency.
const before = {
  'fl-058': [["await clickShadow('#btn-save-settings')", "await setInputShadow('#set-first-start', '2026-12-01'); "]],
  'fl-070': [["await waitForShadow('#bag-checklist-panel')", "await clickShadow('[data-ticket-id=\"demo_tkt_1\"]'); "]],
  'fl-085': [["await waitForShadow('[data-swap-option=\"demo_opt_whl_1\"]')", "await clickShadow('[data-select-build=\"demo_bld_1\"]'); "]],
  'fl-164': [["await clickShadow('#settings-save-btn')", "await setInputShadow('#settings-org-name', 'Southern Cross Logistics'); "]],
  'fl-201': [["await clickShadow('#submit-ticket')", "await setInputVal('#tkt-who', 'Brett Kowalski'); "]],
  'fl-248': [["await pickSafeSelectOption('#set-temp', 'Fahrenheit')", "await typeShadow('#set-org-name', 'Southern Bayside Bakeries'); "]],
};
const instead = {
  'fl-112': [['BBQ-0001','DKT-0001']],
  'fl-130': [["'#in-category', 'Small kitchen appliances'","'#in-category', 'Small Kitchen Appliances'"]],
  'fl-173': [['Bayside Links Golf Club','Bayside Links']],
  'fl-182': [['Southern Bayside Community Relief','Central Community Hub']],
  'fl-184': [['was awarded $11,500','was awarded US$11,500']],
  'fl-241': [["assert(initialFees.includes('A$')","assert(initialFees.includes('US$')"]],
  'fl-250': [['A$','US$'],["'#settings-currency', 'AUD'","'#settings-currency', 'USD'"]],
  // The sandbox's business works in US dollars and charges no tax. These four count on the 10% of an Australian one.
  'finance-os-au-softn': [["await says('.foot-sum', '$480.00 of it is GST');","if ((await text('.foot-sum')).includes('GST')) fail('GST without a rate');"]],
  'job-invoice-management-softn': [['$4,840.00','$4,400.00'],["'4840.00'","'4400.00'"],["'4,840.00'","'4,400.00'"],['$2,145.00','$1,950.00'],
    ['$5,980.00','$5,300.00'],['$7,770.00','$7,200.00'],["'125.05'","'0.00'"],['$1,375.55','$1,250.50'],["'375.55'","'250.50'"],['-$375.55','-$250.50'],
    ["await says('.paper', 'Tax invoice');","await says('.paper', 'Invoice'); if ((await text('.paper')).includes('Tax invoice')) fail('A tax invoice without tax');"]],
  'mechanic-workshop-softn': [['$367.95','$334.50']],
  'plumbing-field-service-softn': [['$238.81','$217.10'],['$332.31','$302.10'],['$539.00','$490.00']],
};
function suited(source, slug) {
  const code = slug.startsWith('fl-') ? slug.slice(0,6) : slug;
  for (const [step, extra] of before[code] || []) {
    if (!source.includes(step)) throw Error('Its test has changed: '+step);
    source = source.replace(step,() => extra+step);
  }
  // The sandbox has set the business up, so no first page comes back once the sample is removed.
  source = source.replace(/(click\('#demo-remove-yes'\);)\s*await wait\('#setup-form'\);\s*(await type\('#setup-[^\n]*?await click\('#setup-open'\);)/g,'$1');
  for (const [text, other] of instead[code] || []) {
    if (!source.includes(text)) throw Error('Its test has changed: '+text);
    source = source.replaceAll(text,() => other);
  }
  return source;
}

// A visitor-facing button is found by what it says, as the wording differs between apps.
function inPage() {
  const visible = el => el.checkVisibility({visibilityProperty:true}) && el.getBoundingClientRect().width > 1;
  const text = el => (el.textContent || '').replace(/\s+/g,' ').trim();
  const buttons = root => [...root.querySelectorAll('button,[role=menuitem]')].filter(el => visible(el) && !el.disabled);
  const dialog = () => [...document.querySelectorAll('[role=dialog],[role=alertdialog]')].filter(visible).pop();
  const press = el => { if (!el) return ''; const name = text(el) || el.id; el.click(); return name.slice(0,60); };
  window.__visitor = {
    remove: () => press(buttons(document).find(el => /^(remove|clear|reset|take)\b.*(demo|example|sample)|^(demo|example|sample).*(off|away)/i.test(text(el)))
      || buttons(document).find(el => /(reset|remove|clear).*demo|demo.*(reset|remove|clear)/i.test(el.id))),
    confirm: () => {
      const box = dialog();
      if (!box) return press(buttons(document).find(el => /^(remove (it|them) all|yes\b|remove it$|take it (all )?(off|away))/i.test(text(el))));
      return press(buttons(box).filter(el => !/^(cancel|close|keep|back|no\b|not now|leave|×|✕)/i.test(text(el))
        && !/close|cancel/i.test(el.getAttribute('aria-label') || '')).pop());
    },
    menu: () => press(buttons(document).find(el => /^(more|menu|settings)$/i.test(text(el)))),
  };
}

module.exports = async function redesigned({page,frame,slug,width,expect,assert,folder}) {
  let {flow: source, fresh, whole, first} = sandboxed(fs.readFileSync(path.join(folder,'tests','browser-flow.mjs'),'utf8'),slug);
  const pending = new Set();
  const calls = [];
  const begin = request => { if (request.url().endsWith('/demo/request')) pending.add(request); };
  const end = request => pending.delete(request);
  const answer = response => {
    if (!response.url().endsWith('/demo/request')) return;
    const {method, path: route} = response.request().postDataJSON();
    calls.push([method, route.split('?')[0], response.status()]);
  };
  page.setDefaultTimeout(5000*patience);
  page.on('request',begin).on('requestfinished',end).on('requestfailed',end).on('response',answer);
  // One request often leads to the next. On a busy computer the pause between them is long: FLOW_QUIET=1500 waits for it.
  const quiet = Number(process.env.FLOW_QUIET || 0);
  const settle = async (ms = 200, still = quiet) => {
    const until = Date.now() + 12000;
    let seen;
    do {
      seen = calls.length;
      await frame.waitForTimeout(Math.max(ms,still));
    } while ((pending.size || (still && calls.length > seen)) && Date.now() < until);
  };
  try {
    await settle(200,Math.max(quiet,1200));
    source = suited(source,slug);
    if (slug === 'food-orders') {
      // Its test names records by number. The numbers go on after the sample's own.
      const top = await frame.evaluate(async () => {
        const data = await (await window.fetch('/api/bootstrap?demo=1')).json();
        const most = rows => Math.max(0,...rows.map(row => Number(row.id)));
        return {menu:most(data.items),orders:most(data.orders)};
      });
      source = source.replaceAll('/api/menu/1',`/api/menu/${top.menu+1}`).replace(/item_id:([12])\b/g,(_,n) => 'item_id:'+(top.menu+Number(n)))
        .replaceAll('/api/orders/3/',`/api/orders/${top.orders+3}/`).replaceAll('#3 for',`#${top.orders+3} for`)
        .replaceAll('#001','#'+String(top.orders+1).padStart(3,'0'));
    }
    if (fresh) {
      await frame.evaluate(inPage);
      let pressed = await frame.evaluate(() => window.__visitor.remove());
      if (!pressed && await frame.evaluate(() => window.__visitor.menu())) {
        await settle();
        pressed = await frame.evaluate(() => window.__visitor.remove());
      }
      assert(pressed, 'No button to remove the sample');
      await frame.waitForTimeout(300);
      for (let tries = 0; tries < 3 && !calls.some(([method]) => method !== 'GET'); tries++) {
        await frame.evaluate(() => window.__visitor.confirm());
        await settle(400);
      }
      assert(calls.some(([method, , status]) => method !== 'GET' && status < 300), 'The sample was not removed: ' + pressed);
      await settle(400);
      if (first && await frame.evaluate(selector => !!document.querySelector(selector), first)) source = whole;
    }
    await frame.evaluate(() => {
      delete window.__visitor;
      // What SoftN's own test page offers: the app's document and the real sandbox transport.
      window.__SOFTN_HANDLE = {
        shadowRoot: document.body,
        backendTransport: { async fetch({path, ...options}) {
          const response = await window.fetch(path,options);
          return {status:response.status,body:await response.arrayBuffer()};
        }},
      };
    });
    source = source.replace(/(waitForSelector\([^)]*timeout: ?)(\d+)/g,(_,head,ms) => head+ms*patience);
    const code = clock + source.replaceAll('import.meta.url',JSON.stringify(pathToFileURL(path.join(folder,'tests','browser-flow.mjs')).href));
    const flow = await import('data:text/javascript;base64,' + Buffer.from(code).toString('base64'));
    const run = flow.runBrowserActions ?? flow.default;
    const driver = {
      evaluate: (...args) => frame.evaluate(...args),
      evaluateHandle: (...args) => frame.evaluateHandle(...args),
      waitForFunction: (fn, arg, options) => {
        if (!options && arg && Object.keys(arg).join() === 'timeout') [arg, options] = [undefined, arg];
        const timeout = (options?.timeout ?? 10000)*patience;
        // The sandbox's content policy forbids eval, which the browser needs to look at a condition given as text again.
        if (typeof fn === 'string') return expect.poll(() => frame.evaluate('!!('+fn+')'),{timeout}).toBe(true);
        return frame.waitForFunction(fn,arg,{...options,timeout});
      },
      // Also wait for what is under way.
      waitForTimeout: ms => settle(ms),
      // The app fills the whole window, so its coordinates are the window's. Keys go to the app, where a visitor has just
      // pressed something. The steps press through scripts, which leaves the focus with FormLogic's own window.
      keyboard: Object.fromEntries(['press','type','down','up','insertText'].map(name => [name, async (...args) => {
        if (!await frame.evaluate(() => document.hasFocus())) await (await frame.frameElement()).focus();
        return page.keyboard[name](...args);
      }])),
      mouse: page.mouse, viewportSize: () => page.viewportSize(),
      setViewportSize: size => page.setViewportSize(size), setDefaultTimeout: () => {},
      screenshot: async () => Buffer.alloc(0),
    };
    try {
      await run(driver,{viewportName:width > 600 ? 'desktop' : 'mobile'});
    } catch (error) {
      // Name the step of the app's test that stopped.
      const line = [...(error.stack || '').matchAll(/data:text\/javascript;base64,[^:\s]+:(\d+):/g)].map(m => code.split('\n')[m[1]-1]?.trim());
      error.message = `${error.message.slice(0,200)} at ${line.slice(0,2).join(' < ')}`;
      throw error;
    }
    await page.setViewportSize({width,height:width > 600 ? 960 : 844});
    await settle();
    return slug.replace(/^fl-\d+-/,'').replaceAll('-',' ') + (fresh ? ': sample removed, ' : ': ') + 'browser acceptance flow';
  } finally {
    page.setDefaultTimeout(40000);
    page.off('request',begin).off('requestfinished',end).off('requestfailed',end).off('response',answer);
    await frame.evaluate(() => { delete window.__SOFTN_HANDLE; }).catch(() => {});
  }
};
