// Chromium smoke and workflow checks for a disposable, loopback FormLogic catalogue.
// Never point mutating workflow tests at an installed customer site.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium, expect } = require('node:module').createRequire(path.resolve(__dirname, '../../formlogic/ui/package.json'))('@playwright/test');
const designs = require('../../formlogic/backend/resources/catalogue-palettes.json');
const [label, workers, group, sizes = '1440,390'] = process.argv.slice(2);
const dashboard = process.argv.includes('--dashboard');
const screenshots = process.argv.includes('--screenshots');
assert(/^[\w-]+$/.test(label) && workers && group, 'run.cjs <label> <localhost ports> <all|1-150|151-250|bundled|local|slugs> [1440,390]');
const out = path.resolve(process.env.FLOW_REPORTS || '.git/workspace/workflows', label);
fs.mkdirSync(out, {recursive:true});
const delay = ms => new Promise(resolve => setTimeout(resolve, ms));
const clean = text => String(text).replace(/sbx[\w-]+/g, '[session]').replace(/\s+/g, ' ').slice(0, 400);
const range = input => input.split(',').flatMap(part => {
  const [a,b] = part.split('-').map(Number);
  return b ? Array.from({length:b-a+1}, (_,i) => a+i) : [a];
});
const portfolio = Object.keys(designs);
const local = ['dog-walking', 'food-orders'];
const ids = group === 'all' ? portfolio : group === 'bundled' ? portfolio.filter(s => !s.startsWith('fl-') && !local.includes(s)) :
  group === 'local' ? local : /^[0-9,-]+$/.test(group) ? range(group).map(n => portfolio.find(s => s.startsWith('fl-' + String(n).padStart(3,'0') + '-'))) : group.split(',');
assert(ids.length && ids.every(id => designs[id]), 'Unknown catalogue slug');
const cases = range(sizes).flatMap(width => ids.map(slug => ({slug,width})));
const ports = range(workers);
assert(ports.every(n => Number.isInteger(n) && n > 1024 && n < 65536));

async function branding(page, frame, row) {
  const {slug,width} = row;
  const button = name => page.getByRole('button', {name, exact:true}).first();
  const trigger = button('Try colours and logo');
  const apply = button('Apply preview');
  const choice = designs[slug].choices[width > 600 ? 0 : 1];
  await trigger.click();
  await button(choice.name).click();
  const main = page.getByLabel('Main colour hex code');
  assert.equal(await main.inputValue(),choice.primary);
  const primary = width > 600 ? '#265b53' : '#543685';
  const secondary = width > 600 ? '#f9d46e' : '#ffa477';
  await main.fill(primary);
  await page.getByLabel('Accent colour hex code').fill(secondary);
  if (width > 600) await button('Store').click();
  else await page.locator('input[aria-label="Logo image file"]').setInputFiles({
    name: 'test.svg', mimeType: 'image/svg+xml',
    buffer: Buffer.from('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 72 50"><path d="M4 46L29 4L52 46Z" fill="#4b326e"/><circle cx="55" cy="29" r="14" fill="#ffa172"/></svg>'),
  });
  const image = page.getByAltText('App logo preview');
  await image.waitFor();
  const url = await image.getAttribute('src');
  assert.match(url, /^data:image\/png;base64,/);
  await apply.click();
  await expect(trigger).toHaveAttribute('aria-expanded','false');
  const state = await frame.evaluate(({primary,secondary,url}) => {
    const el = document.documentElement;
    const read = k => getComputedStyle(el).getPropertyValue('--brand-'+k).trim();
    return el.hasAttribute('data-fl-brand') && el.hasAttribute('data-fl-logo') &&
      read('primary') === primary && read('secondary') === secondary && read('logo').includes(url);
  }, {primary,secondary,url});
  assert(state, 'Frame did not receive the custom colours and PNG');
  await expect.poll(async () => {
    row.applied = await frame.evaluate(require('./layout.cjs'));
    return row.applied.logos.length;
  }, {message:'No logo painted in the app header',timeout:10000}).toBeGreaterThan(0);
  row.brand = {scheme:choice.name, primary, secondary, logo:width > 600 ? 'Store' : 'SVG'};
  return async () => {
    await trigger.click();
    await button('Restore original design').click();
    await apply.click();
    await expect(trigger).toHaveAttribute('aria-expanded','false');
    assert(await frame.evaluate(() => !document.documentElement.matches('[data-fl-brand],[data-fl-logo]')), 'Restore failed');
    row.restored = true;
  };
}

async function run(browser, port) {
  const base = 'http://127.0.0.1:' + port;
  // Reuse only this disposable worker's guest sign-in, never its app storage.
  let guestCookies;
  let last = 0;
  while (cases.length && !fs.existsSync(path.join(out, 'stop'))) {
    const item = cases.shift();
    const {slug, width} = item;
    const row = {...item, entry:dashboard?'dashboard':'listing', actions:[], issues:[]};
    const id = slug+'-'+width;
    const file = path.join(out, id+'.json');
    if (fs.existsSync(file)) {
      const prior = JSON.parse(fs.readFileSync(file));
      if (prior.ok && (prior.entry ?? 'listing') === row.entry &&
        (!screenshots || fs.existsSync(path.join(out,id+'-checked.jpg')))) continue;
    }
    await delay(Math.max(0, last+4150-Date.now()));
    last = Date.now();
    const page = await browser.newPage({viewport:{width,height: width > 600 ? 960 : 844},hasTouch:width < 600,
      reducedMotion:'reduce',serviceWorkers:'block'});
    const capture = async (suffix = '') => {
      if (screenshots) await page.screenshot({path:path.join(out,id+suffix+'.jpg'),quality:86,animations:'disabled'});
    };
    page.setDefaultTimeout(12500);
    page.on('pageerror', e => row.issues.push(clean(e.message)));
    page.on('dialog', d => d.accept());
    await page.route('**/*', route => {
      const url = new URL(route.request().url());
      if(url.origin === base) return route.continue();
      if(url.hostname === 'fonts.googleapis.com') return route.fulfill({contentType:'text/css',body:''});
      return route.abort();
    });
    let loads = 0;
    page.on('request', r => {
      if (r.postData()?.includes('data:image/png;base64,')) row.issues.push('Unexpected PNG upload');
    });
    page.on('response', r => {
      const url = new URL(r.url());
      if (url.origin !== base) return;
      if (url.pathname.endsWith('/demo/session')) row.session = r.status();
      if (url.pathname.includes('/demo/frame/') && r.request().resourceType() === 'document') loads++;
      if (url.pathname.endsWith('/demo/request')) {
        const body = r.request().postDataJSON();
        const action = [body.method,body.path?.split('?')[0],r.status()];
        row.actions.push(action);
        if (require('./rules.cjs')(slug, action) && !row.rejections?.some(seen => seen[1] === action[1])) {
          (row.rejections ??= []).push(action);
          return;
        }
      }
      if(r.status() >= 400 && !url.pathname.startsWith('/api/auth/')) row.issues.push(r.status()+' '+clean(url.pathname));
    });
    let frame;
    try {
      row.stage = 'launch';
      if (dashboard) {
        if (!guestCookies) {
          await page.goto(base+'/login',{waitUntil:'domcontentloaded'});
          await page.getByRole('link',{name:'Try live demo'}).first().click();
          await page.waitForURL(base+'/dashboard',{timeout:30000});
          guestCookies = await page.context().cookies(base);
        } else {
          await page.context().addCookies(guestCookies);
        }
        await page.goto(base+'/dashboard?q='+encodeURIComponent(slug),{waitUntil:'domcontentloaded'});
        const card = page.getByRole('region',{name:'Explore apps'}).locator('article')
          .filter({has:page.locator('a[href="/packs/'+slug+'"]')});
        await card.getByRole('button',{name:/^Try /}).click({timeout:30000});
      } else {
        await page.goto(base+'/packs/'+slug,{waitUntil:'domcontentloaded',timeout:30000});
        await page.getByRole('button',{name:'Launch Live Sandbox'}).first().click();
      }
      await page.getByRole('button',{name:'Try colours and logo'}).first().waitFor({timeout:30000});
      const el = await page.locator('iframe[src*="/demo/frame/"]').first().elementHandle();
      frame = await el.contentFrame();
      await frame.waitForFunction(() => document.body.innerText.trim().length > 75 && document.readyState === 'complete',null,{timeout:20000});
      await expect(frame.locator('html')).toHaveAttribute('data-fl-app',slug);
      // A text-heavy loading screen can meet the initial readiness condition.
      // Wait for the app shell before measuring, including the real logo slot.
      await frame.locator('header, .fl-topbar, .tk-topbar, .tk-door, .tk-brand, .tk-rail').filter({visible:true}).first().waitFor({timeout:20000});
      if (dashboard) {
        // The viewer can finish loading the document before the window
        // animation and stylesheet finish sizing the iframe.
        await frame.waitForFunction(w => innerHeight > 200 && innerWidth >= Math.min(w * 0.9, 1680), width);
        const bounds = await el.boundingBox();
        assert(bounds && bounds.x >= -1 && bounds.x + bounds.width <= width + 1, 'Viewer extends beyond screen');
        if (width <= 600) assert(bounds.width >= width - 1, 'Phone viewer should use the full width');
        row.frameHeight = Math.round(bounds.height);
        assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'Dashboard overflow');
      }
      await frame.waitForFunction(() => !document.querySelector('.k-skeleton'));
      assert.equal(await page.getByText('The sample could not be fully loaded.', {exact:false}).count(), 0,
        'The sandbox reported incomplete sample data');
      row.original = await frame.evaluate(require('./layout.cjs'));
      row.frameWidth = row.original.width;
      await capture();
      row.stage = 'branding';
      const restore = await branding(page,frame,row);
      await capture('-custom');
      row.stage = 'workflow';
      const number = Number(/^fl-(\d+)/.exec(slug)?.[1]);
      const family = number ? number <= 150 ? 'early' : 'late' : local.includes(slug) ? 'local' : 'bundled';
      const folder = path.resolve(process.env.FORMLOGIC_APP_SOURCES || 'E:/turnkey_apps/apps',slug.slice(0,6).toUpperCase());
      delete require.cache[require.resolve('./'+family+'.cjs')];
      const scenario = require('./'+family+'.cjs');
      row.workflow = await scenario({page,frame,slug,width,expect,assert,folder});
      assert(row.workflow, 'Missing scenario outcome');
      row.stage = 'restore';
      await restore();
      row.final = await frame.evaluate(require('./layout.cjs'));
      await capture('-checked');
      assert.equal(loads,1,'Unexpected viewer reload');
      for (const view of [row.original,row.applied,row.final]) {
        assert.deepEqual(view.serif, [], 'Serif type detected: '+view.serif);
        assert(view.overflow <= 1, 'Horizontal overflow: '+view.overflow);
      }
      assert.equal(row.session,201);
      if (dashboard) {
        await page.getByRole('button',{name:'Close modal'}).click();
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await expect(page.getByRole('region',{name:'Explore apps'})).toBeVisible();
      }
      assert.deepEqual(row.issues,[]);
      row.ok = true;
      row.stage = 'complete';
    } catch(e) {
      row.error = clean(e.message);
      row.where = clean(e.stack?.split('\n').filter(t=>t.includes('.cjs')||t.includes('.mjs')).slice(0,3));
      row.screen = await frame?.locator('body').innerText({timeout:1000}).then(clean).catch(()=>null);
      await page.screenshot({path:path.join(out,id+'.png'),timeout:3000}).catch(()=>{});
    } finally {
      row.ms = Date.now()-last;
      await page.context().close();
      fs.writeFileSync(file,JSON.stringify(row,null,2)+'\n');
      console.log(row.ok?'OK':'FAIL',port,id,row.stage,row.ms,row.error || '');
    }
  }
}
(async()=>{
  const b = await chromium.launch();
  try { await Promise.all(ports.map(p=>run(b,p))); } finally { await b.close(); }
  if (ids.some(slug=>range(sizes).some(width=>{
    const file=path.join(out,slug+'-'+width+'.json');
    return !fs.existsSync(file)||!JSON.parse(fs.readFileSync(file)).ok;
  }))) process.exitCode=1;
})().catch(e => { console.error(clean(e.message)); process.exitCode=1; });
