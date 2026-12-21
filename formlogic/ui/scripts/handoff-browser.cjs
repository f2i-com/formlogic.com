// Called only by scripts/suites/handoff-browser.py with synthetic accounts.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium, expect } = require('@playwright/test');

async function exercise() {
  const [base, file, out, action] = process.argv.slice(2);
  assert.match(base, /^http:\/\/127\.0\.0\.1:\d+$/);
  assert.equal(path.basename(file), 'browser.json');
  assert(path.basename(path.dirname(file)).startsWith('fl-workspace-'));
  const fixture = JSON.parse(fs.readFileSync(file, 'utf8'));
  const browser = await chromium.launch();
  const page = await browser.newPage({viewport:{width:390,height:844},serviceWorkers:'block',reducedMotion:'reduce'});
  const errors = [];
  const statuses = [];
  page.on('pageerror', err => errors.push(err.name));
  page.on('response', res => {
    if (res.url() === base + '/api/suite-handoffs') statuses.push(res.status());
  });
  await page.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
  page.setDefaultTimeout(20000);
  try {
    const link = '/suite-handoffs/' + fixture.cases[0].id;
    await page.goto(base + link);
    await page.waitForURL(url => url.pathname === '/login');
    await page.locator('input[type=email]').fill(fixture.email);
    await page.locator('input[type=password]').fill(fixture.password);
    await page.locator('input[type=password]').press('Enter');
    await page.waitForURL(url => url.pathname === link);
    let nextCase = 0;
    for (const seed of fixture.cases) {
      // Each case uses up to three requests from one signed-in member.
      // Respect the ordinary 30-per-minute application limit on loopback.
      if (nextCase > Date.now()) await page.waitForTimeout(nextCase - Date.now());
      nextCase = Date.now() + 6500;
      await page.setViewportSize({width:390,height:844});
      if (seed !== fixture.cases[0]) {
        statuses.length = 0;
        await page.goto(base + '/suite-handoffs/' + seed.id);
      }
      await expect(page.getByRole('heading',{name:seed.purpose})).toBeVisible({timeout:20000});
      const button = name => page.getByRole('button',{name,exact:true});
      const snapshot = async name => {
        assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
        await page.screenshot({path:path.join(out,seed.route+'-'+name+'.png'),fullPage:true});
      };
      await snapshot('mobile');
      if (seed.route === 'C442') {
        await expect(page.getByText('Read only',{exact:true})).toBeVisible();
        await expect(button('Record review')).toHaveCount(0);
      } else if (action === 'decline') {
        await button('Decline').click();
        await button('Confirm decline').click();
        await expect(page.getByText('Declined',{exact:true})).toBeVisible();
      } else {
        if (seed.finance) await expect(page.getByText('ATTEST01')).toBeVisible();
        await expect(button('Record review')).toBeDisabled();
        await page.getByRole('checkbox',{name:/independently/}).check();
        await button('Record review').click();
        await expect(page.getByText('Review recorded',{exact:true})).toBeVisible();
      }
      await page.setViewportSize({width:1440,height:960});
      await page.reload();
      const result = seed.route === 'C442' ? 'Read only' : action === 'decline' ? 'Declined' : 'Review recorded';
      await expect(page.getByText(result,{exact:true})).toBeVisible({timeout:15000});
      await snapshot('desktop');
      assert.deepEqual(errors,[]);
      assert(statuses.length >= 2 && statuses.every(status => status===200));
      console.log('Verified authenticated review',seed.route,result,'390 and 1440 px',statuses);
    }
  } finally {
    await browser.close();
  }
}
exercise().catch(error => { console.error(error.message.slice(0,500)); process.exitCode=1; });
