import { expect, test, type Page } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import type { PlannedRoute, Suite, SuiteApp, SuiteRoute } from '../src/lib/suites';

test.use({ serviceWorkers: 'block', reducedMotion: 'reduce' });

const catalogue = JSON.parse(readFileSync(resolve(process.cwd(), '../backend/resources/suites/catalogue.v1.json'), 'utf8')) as {
  suites: Record<string, Suite>; apps: Record<string, SuiteApp>; routes: Record<string, SuiteRoute>;
};
const all = Object.values(catalogue.suites);
const mine = catalogue.suites.mining;
const applications = mine.core.apps.map(id => ({ ...catalogue.apps[id], action: 'create', appId: 'app-' + id, version: '1.0.0' }));
const connections: PlannedRoute[] = mine.core.routes.map(id => ({ ...catalogue.routes[id], state: id === 'C156' ? 'blocked' : 'draft',
  reason: id === 'C156' ? 'adapter_version_unavailable' : 'approval_required' }));
const now = () => Math.floor(Date.now()/1000);
const scope = { businessId: 'biz', businessName: 'Example Mine', siteId: 'North', selections: ['S12'], exclude: [] };
const plan = { ...scope, slug: 'mining', apps: applications, connections, canInstallApps: true, requiresSetup: true,
  blockers: [], warnings: [], charges: 0, limits: { requestedBytes: 12500 }, firstTask: mine.public.workflows[0] };
const home = { ...plan, name: mine.name, installationId: 'home', state: 'setup_required', revision: 2,
  fullyConnected: false, installEnabled: true, pendingReviews: null, failedDeliveries: null,
  tiles: mine.tiles.map((label, index) => ({ label, value: ['No records yet', 'Access required', 'Unavailable'][index] })) };
const job = { name: mine.name, installationId: 'home', jobId: 'job', slug: 'mining', completed: 3, total: 8, state: 'running',
  steps: [{ key: 'app:FL-111', state: 'done' }] };

async function fixtures(page: Page, auth: 'owner' | 'demo' | 'guest') {
  const log = { plans: 0, actions: [] as string[], job: { ...job }, stale: false };
  const user = { name: 'Suite owner', email: 'owner@example.test', id: 'owner', isDemo: auth === 'demo' };
  await page.route('**/api/**', async route => {
    const req = route.request();
    const path = new URL(req.url()).pathname.replace(/^.*\/api/, '');
    const reply = (json: unknown, status = 200) => route.fulfill({ json, status });
    if (path === '/auth/me') return auth === 'guest' ? reply({ error: true }, 401) : reply({ user });
    if (path === '/auth/refresh') return reply({ error: true }, 401);
    if (path === '/suites') return reply({ suites: all, installEnabled: true });
    if (path.startsWith('/suites/')) {
      const suite = catalogue.suites[path.split('/')[2]];
      const presets = [suite.core, ...suite.options];
      const routes = [...new Set([...presets.flatMap(p => p.routes), ...suite.optional_proposals ?? []])].map(id => catalogue.routes[id]);
      const apps = [...new Set(routes.flatMap(row => [row.source, row.destination]))].map(id => catalogue.apps[id]);
      return reply({ suite, routes, apps, installEnabled: true });
    }
    if (path === '/suite-context') return reply({ businesses: [{ id: 'biz', name: 'Example Mine', sites: ['North'] }],
      folders: [], jobs: [], installations: [], installEnabled: true });
    if (path === '/suite-plans') {
      log.plans++;
      return reply({ ...plan, expiresAt: now() + 900, planId: 'plan-' + log.plans, digest: 'digest-' + log.plans }, 201);
    }
    if (req.method() !== 'GET') log.actions.push(path);
    if (/^\/suite-plans\/.+\/install$/.test(path)) {
      expect(req.headers()['idempotency-key']).toBe('suite-plan-' + log.plans);
      expect(req.postDataJSON()).toEqual({ digest: 'digest-' + log.plans });
      if (log.stale) return reply({ code: 'plan_changed' }, 409);
      return reply(log.job, 202);
    }
    if (path === '/suite-jobs/job/retry') log.job.state = 'setup_required';
    if (path.startsWith('/suite-jobs/job')) return reply(log.job);
    if (path === '/suite-installations/home') return reply({ ...home, connections: [
      { ...connections[0], state: 'active', reason: null, grantedFields: ['asset_ref'] }, ...connections.slice(1),
    ] });
    if (path === '/suite-installations/home/change-plan') {
      expect(req.postDataJSON()).toMatchObject({ action: 'detach', revision: 2 });
      return reply({ ...plan, expiresAt: now() + 900, planId: 'change', digest: 'change' }, 201);
    }
    return reply({ apps: [], forms: [], packs: [], installations: [], notices: [], demoEnabled: true });
  });
  return log;
}

async function fits(page: Page) {
  expect(await page.locator('.su').evaluate(n => n.scrollWidth - n.clientWidth)).toBeLessThanOrEqual(1);
  expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
  expect(await page.pageErrors()).toEqual([]);
}

for (const width of [360, 1440]) {
  test('reviewer roles require acknowledgement and preserve the form grants at ' + width, async ({ page }) => {
    await fixtures(page, 'owner');
    const writes: unknown[] = [];
    const app = { id:'source', name:'Source app', ownerId:'owner', status:'draft', canManage:true, settings:{ softnApp:true } };
    const role = { id:'review', appId:app.id, name:'Dedicated reviewers', isSystem:false };
    const original = [{ permission:'edit_responses', formId:'existing' }];
    await page.route('**/api/apps**', async route => {
      const request = route.request();
      const path = new URL(request.url()).pathname.replace(/^.*\/api/, '');
      if (path === '/apps') return route.fulfill({ json:{ apps:[app] } });
      if (path === '/apps/source') return route.fulfill({ json:{ app } });
      if (path === '/apps/source/roles') return route.fulfill({ json:{ roles:[role] } });
      if (path === '/apps/source/workspace') return route.fulfill({ json:{
        enabled:true, owner:true, instances:[{ id:app.id, type:'eligible' }],
        recipes:{ C029:{ source:'eligible', destination:'other', requiresReviewer:true } },
      } });
      if (path === '/apps/source/roles/review/permissions') {
        if (request.method() === 'PUT') writes.push(request.postDataJSON());
        return route.fulfill({ json:{ permissions:original } });
      }
      return route.fallback();
    });
    await page.setViewportSize({ width, height:900 });
    await page.goto('/apps/source/roles');
    await page.locator('summary').filter({ hasText:'App-wide response access' }).click();
    const view = page.getByLabel('View all responses in this app');
    const edit = page.getByLabel('Edit all responses in this app');
    await expect(view).toBeDisabled();
    await expect(edit).toBeDisabled();
    await expect(page.getByText(/all current and future members/)).toBeVisible();
    await page.getByRole('button', { name:/I understand the scope/ }).click();
    const save = page.getByRole('button', { name:'Save permissions' });
    await expect(save).toBeDisabled();
    await view.check();
    await expect(edit).not.toBeChecked();
    await edit.check();
    expect(writes).toHaveLength(0);
    expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
    await save.click();
    await expect.poll(() => writes).toEqual([{ permissions:[...original,
      { permission:'view_all_responses', formId:null }, { permission:'edit_responses', formId:null },
    ] }]);
    expect(await page.pageErrors()).toEqual([]);
  });

  test('public suite directory and all core workflows at ' + width, async ({ page }, info) => {
    test.setTimeout(120000);
    const log = await fixtures(page, 'guest');
    if (width === 1440) await page.addInitScript(() => localStorage.setItem('formlogic-ui-storage',
      JSON.stringify({ state: { theme: 'light' }, version: 1 })));
    await page.setViewportSize({ width, height: 900 });
    await page.goto('/suites');
    await expect(page.locator('.su-card')).toHaveCount(25);
    await fits(page);
    await page.screenshot({ path: info.outputPath('directory.png') });
    const search = page.getByRole('searchbox', { name: 'Search suites' });
    await search.fill('quarry');
    await page.locator('.su-card[href="/suites/mining"]').click();
    for (const suite of [mine, ...all.filter(s => s !== mine)]) {
      if (suite !== mine) await page.goto('/suites/' + suite.slug);
      await expect(page.locator('.su-title :is(h1, h2)')).toHaveText(suite.name);
      await expect(page.locator('.su-scope').filter({ visible: true })).toHaveCount(suite.core.routes.length);
      await expect(page.locator('.su-check input:checked')).toHaveCount(suite.core.apps.length);
      await fits(page);
      if (suite === mine) await page.screenshot({ path: info.outputPath('mining.png') });
    }
    expect([log.actions, log.plans]).toEqual([[], 0]);
  });
}

test('a demo can replace, combine, remove, restore and practise without authority', async ({ page }) => {
  const log = await fixtures(page, 'demo');
  await page.setViewportSize({ width: 360, height: 844 });
  await page.goto('/suites/mining?presets=S12-M01,untrusted&businessId=private');
  await expect(page.locator('.su-title :is(h1, h2)')).toHaveText(mine.name);
  await page.getByText(/Start a different workflow/).click();
  await page.getByRole('button', { name: 'Start with Quarry and claims' }).press('Enter');
  await expect(page.locator('.su-title :is(h1, h2)')).toHaveText('Quarry and claims');
  await page.getByRole('button', { name: 'Include Mine operations' }).click();
  await expect(page.getByRole('link', { name: 'Sign in to review installation' })).toHaveAttribute('href',
    '/login?redirect=' + encodeURIComponent('/suites/mining?presets=S12%2CS12-M01'));
  await page.getByRole('button', { name: 'Remove Quarry and claims' }).click();
  await page.getByRole('checkbox', { name: /Include Business Asset Register/ }).uncheck();
  await expect(page.locator('.su-note')).toContainText(['3 connections removed']);
  await page.getByRole('button', { name: /Reset to/ }).click();
  await page.getByRole('button', { name: 'Try a sample access review' }).click();
  await page.getByRole('button', { name: 'Decline' }).click();
  await expect(page.getByText(/Sample declined/)).toBeVisible();
  await fits(page);
  expect([log.actions, log.plans]).toEqual([[], 0]);
});

test('owner refreshes stale plan, submits once, returns to job, retries and reviews without granting', async ({ page }, info) => {
  const log = await fixtures(page, 'owner');
  await page.addInitScript(() => localStorage.setItem('formlogic-ui-storage', JSON.stringify({ state: { theme: 'dark' }, version: 0 })));
  await page.setViewportSize({ width: 360, height: 844 });
  await page.goto('/suites/mining');
  const install = page.getByRole('button', { name: 'Install suite', exact: true });
  await expect(install).toBeEnabled();
  await fits(page);
  await page.screenshot({ path: info.outputPath('plan.png'), fullPage: true });
  log.stale = true;
  await install.press('Enter');
  await expect(install).toBeDisabled();
  log.stale = false;
  await page.getByRole('button', { name: 'Refresh plan' }).click();
  await install.click();
  await expect(page).toHaveURL(/\/suite-jobs\/job$/);
  await expect(page.locator('progress')).toHaveAttribute('value','3');
  log.job.state = 'needs_attention';
  await page.reload();
  await page.getByRole('button', { name: 'Retry incomplete steps' }).click();
  await expect(page).toHaveURL(/\/suite-installations\/home$/);
  await expect(page.getByText('Apps installed · setup remaining')).toBeVisible();
  await fits(page);
  await page.screenshot({ path: info.outputPath('home.png') });
  await page.getByRole('button', { name: 'Review connections' }).click();
  await page.locator('summary').filter({ hasText: 'Request component assessment' }).click();
  await expect(page.getByText('Adapter version unavailable')).toBeVisible();
  await page.locator('summary').filter({ hasText: 'Identify shift plant' }).click();
  await expect(page.getByText('Approved fields')).toBeVisible();
  await expect(page.getByText('Partial access')).toBeVisible();
  await fits(page);
  await page.getByText('Back to suite home').click();
  await page.getByRole('link', { name: /Detach suite/ }).click();
  await expect(page.getByRole('button', { name: 'Detach suite' })).toBeDisabled();
  expect(log.actions).toEqual(['/suite-plans/plan-1/install','/suite-plans/plan-2/install','/suite-jobs/job/retry','/suite-installations/home/change-plan']);
});

test('matching grants start unchecked and only equal-expiry read mappings can be grouped', async ({ page }) => {
  await fixtures(page, 'owner');
  const pair = ['C153', 'C154'].map(id => ({
    ...catalogue.routes[id], state: 'draft', recipe: id, sourceId: 'register', destinationId: 'target-' + id,
  }));
  const confirmed: string[] = [];
  const recipes = Object.fromEntries(pair.map(item => [item.id, {
    source: item.source, destination: item.destination, title: item.purpose, effect: item.limit, lookup: true,
    fields: ['asset_ref','plant_code'], targetFields: ['plant_code'], actions: [], events: [],
    sourceLabel: 'Plant at this site', destinationLabel: 'Local plant',
  }]));
  const instance = (id: string, type: string) => ({ id, name: id, type, installation: id, business: 'biz', site: 'North', version: '1.0.0' });
  await page.route('**/api/suite-installations/home', route => route.fulfill({ json: { ...home, state: 'active', connections: pair } }));
  await page.route('**/api/apps/register/workspace', route => {
    if (route.request().method() === 'GET') return route.fulfill({ json: {
      enabled: true, owner: true, recipes, links: [], flags: { read: true, write: false, events: false },
      businesses: [{ id: 'biz', label: 'Example Mine' }],
      instances: [instance('register','FL-243'), ...pair.map(item => instance(item.destinationId, item.destination))],
    } });
    const operation = route.request().postDataJSON().operation;
    expect(operation).toBe('choices');
    return route.fulfill({ json: { rows: [{ id: 'id-012', code: '012', label: 'Loader' }], next: null } });
  });
  await page.route('**/api/suite-installations/home/review', route => {
    const { decisions } = route.request().postDataJSON();
    const results = decisions.map((decision: Record<string, unknown>) => {
      const id = String(decision.routeId);
      expect(decision).toMatchObject({
        revision: 2, reference: 'id-012', target: 'id-012', recipe: id, business: 'biz', destination: 'target-' + id,
        selection: { fields: ['asset_ref', 'plant_code'], targetFields: ['plant_code'] },
      });
      if (decision.operation === 'preview') return {
        id, success: true, preview: { ...recipes[id], site: 'North', digest: 'fresh-' + id, revision: 1, matched: 1, new: 0,
          ambiguous: 0, incompatible: 0, skipped: 0, map: { source: { code: '012' }, destination: { code: '012' } } },
      };
      expect(decision).toMatchObject({ operation: 'activate', confirm: 'fresh-' + id, enrol: true });
      expect(decisions).toHaveLength(2);
      confirmed.push(id);
      return id === 'C153' ? { id, success: true } : { id, success: false, code: 'stale_preview' };
    });
    return route.fulfill({ json: { results } });
  });
  await page.setViewportSize({ width: 360, height: 844 });
  await page.goto('/suite-installations/home?view=review');
  for (const route of pair) {
    const item = page.locator('.su-scope').filter({ hasText: route.purpose });
    await item.locator('summary').first().click();
    await item.getByRole('button', { name: 'Review a new mapping' }).click();
    await expect(item.getByLabel('Receiving app', { exact: false })).toBeDisabled();
    const local = item.getByLabel('Local plant', { exact: false });
    await expect(local).toHaveValue('');
    await item.getByLabel('Plant at this site', { exact: false }).selectOption('id-012');
    await local.selectOption('id-012');
    await item.getByRole('button', { name: 'Select required fields' }).click();
    await item.locator('input[type=datetime-local]').fill('2033-05-06T10:20');
    await item.getByRole('button', { name: 'Preview mapping' }).click();
    const stage = item.getByRole('button', { name: 'Add to reviewed group' });
    await expect(stage).toBeDisabled();
    await item.getByRole('checkbox', { name: /I confirm both installations/ }).check();
    await stage.click();
    await fits(page);
  }
  expect(confirmed).toEqual([]);
  const submit = page.getByRole('button', { name: 'Approve read access' });
  await expect(submit).toBeDisabled();
  await page.getByRole('checkbox', { name: /I approve the exact fields/ }).check();
  await submit.click();
  await expect(page.getByText('C153 · Read access approved')).toBeVisible();
  await expect(page.getByText('C154 · Stale preview')).toBeVisible();
  expect(confirmed).toEqual(['C153','C154']);
});

test('a trial proposal needs host support and an explicit hospitality selection', async ({ page }) => {
  const log = await fixtures(page, 'guest');
  await page.goto('/suites/hospitality?presets=S08%2CX002');
  const proposal = page.getByRole('checkbox', { name: catalogue.routes.X002.purpose });
  await expect(page.locator('.su-title :is(h1, h2)')).toHaveText(catalogue.suites.hospitality.name);
  await expect(proposal).toHaveCount(0);
  const suite = { ...catalogue.suites.hospitality, availableProposals: ['X002'] };
  await page.route('**/api/suites/hospitality', route => route.fulfill({ json: {
    suite, installEnabled: true, apps: Object.values(catalogue.apps), routes: [...suite.core.routes, 'X002'].map(id => catalogue.routes[id]),
  } }));
  await page.goto('/suites/hospitality');
  await expect(proposal).not.toBeChecked();
  await proposal.check();
  await expect(page.locator('.su-scope', { hasText: catalogue.routes.X002.purpose })).toHaveCount(1);
  await expect(page.locator('.su a[href="/packs/food-orders"]')).toBeVisible();
  await expect(page.getByRole('link', { name: 'Sign in to review installation' })).toHaveAttribute('href',
    '/login?redirect=' + encodeURIComponent('/suites/hospitality?presets=S08%2CX002'));
  await proposal.uncheck();
  await expect(page.locator('.su a[href="/packs/food-orders"]')).toHaveCount(0);
  expect([log.actions, log.plans]).toEqual([[], 0]);
});
test('Food Orders never records ready transitions until the owner confirms the exact site', async ({ page }) => {
  const log = await fixtures(page, 'owner');
  const decisions: unknown[] = [];
  const pickup = { ...catalogue.routes.X002, state: 'draft', requires: 'setupPickup', reason: 'pickup_setup_required', ready: true };
  await page.route('**/api/suite-installations/home', route => route.fulfill({ json: {
    ...home, state: 'active', siteId: 'Collins Street', connections: [{ ...pickup, ready: !decisions.length }],
  } }));
  await page.route('**/api/suite-installations/home/review', route => {
    decisions.push(route.request().postDataJSON());
    return route.fulfill({ json: { results: [{ id: 'X002', success: true }] } });
  });
  await page.goto('/suite-installations/home?view=review');
  await page.locator('summary').filter({ hasText: pickup.purpose }).click();
  const confirm = page.getByRole('button', { name: 'Record ready times' });
  await expect(confirm).toBeDisabled();
  expect(decisions).toEqual([]);
  await page.getByRole('checkbox', { name: /Use Collins Street/ }).check();
  await confirm.click();
  await expect(confirm).toHaveCount(0);
  expect(decisions).toEqual([{ decisions: [{
    operation: 'setupPickup', revision: 2, routeId: 'X002', site: 'Collins Street', confirmedSite: true,
  }] }]);
  expect(log.actions).toEqual([]);
});

test('readiness is on demand, separates phone from desktop and only reads a matched app', async ({ page }) => {
  const log = await fixtures(page, 'owner');
  const views: string[] = [];
  const appId = applications[0].appId;
  await page.route('**/api/connector-assignments', route => {
    views.push('routes');
    return route.fulfill({ json: { assignments: [], candidates: { aokie: [{ appId }] },
      desktops: [{ id: 'desktop', lastSeenAt: new Date().toISOString(), deviceName: 'Sample host' }] } });
  });
  await page.route('**/api/desktop-connections', route => route.fulfill({ json: { connections: [{ id: 'desktop', aiOnly: true }] } }));
  await page.route('**/api/aokie-companion/devices*', route => {
    views.push(new URL(route.request().url()).search);
    const phone = { id: 'phone', appId, role: 'mobile', displayName: 'Example', userId: 'owner', subjectId: 'app',
      approvedAt: '2025-01-01', lastSeenAt: '2025-01-01' };
    return route.fulfill({ json: { devices: [{ ...phone, revokedAt: '2025-01-02' }, { ...phone, appId: 'other' }] } });
  });
  await page.goto('/suite-installations/home');
  const check = page.getByRole('button', { name: 'Check receptionist readiness' });
  await expect(check).toBeVisible();
  expect(views).toEqual([]);
  await check.click();
  await expect(page.getByText(/AI-only connections cannot run Aokie/)).toBeVisible();
  await expect(page.getByText('No approved companion phone')).toBeVisible();
  expect(views).toEqual(['routes', '?appId=' + appId]);
  expect(log.actions).toEqual([]);
});

const supply = ['C021','C037','C049','C074','C126','C129','C171','C190','C295','C328','C349','C375','C398'];
const trace = ['C110','C115','C144','C147','C149','C150','C173','C369','C378','C114','C324','C364'];
const decisionsOnly = ['C134','C167','C305','C413','C435'];
const restricted = ['C091','C370','C386','C401','C186','C208'];
const vacancies = ['C183','C192','C205','C206','C225','C307','C350','C384','C391','C392','C399','C407','C412'];
const production = ['C133','C135','C139','C140','C141','C291','C299','C343','C359'];
const slots = ['C010','C011','C079','C080','C189','C383','C406'];
const visit = ['C064','C081','C094','C249','C323','C417','C425'];
const collection = ['C016','C128','C198','C219','C395','C408'];
const parcelReviews = ['C107','C112','C124','C347','C377','C427','C449'];
const courier = ['C104','C194','C238','C240',...parcelReviews];
const handoffs = [...visit, ...collection, ...courier];
const memberships = ['C232','C310','C410','C411','C414'];
const support = ['C090','C200','C266','C272','C273','C275','C277','C287','C293','C448'];
const privateReview = [...memberships, ...support];
const withTime = ['C118','C008','C019','C093','C097','C182','C211','C338','C400'];
const withDay = ['C027','C096','C106','C207','C351','C397'];
const withCount = ['C103','C093','C096','C097','C118','C143','C338','C341','C351'];
const instructions = [...withTime,...withDay,'C051','C143','C222','C087','C320','C332','C416','C095','C341','C103'];
const transfers = ['C013','C017','C322','C185','C191','C193'];
const transport = [...transfers,'C056','C195','C213','C068','C330'];
const equipmentHandoffs = ['C046','C060','C196'];
const equipment = ['C007','C009','C012','C033','C083','C331',...equipmentHandoffs];
const releaseTimes = ['C025','C178','C179','C199','C215','C368'];
const ledgerReleases = ['C164','C146','C327'];
const releases = [...releaseTimes,'C043','C052','C072','C086','C418',...ledgerReleases];
const services = [
  ...transport,
  'C065','C082','C169','C188','C197','C233','C278','C289','C297','C445','C212','C216','C131',
  'C290','C360','C066','C172','C201','C242','C274','C279',...equipment,
];
const media = ['C214','C241','C255','C262','C419','C424','C429','C252'];
const sourcing = ['C015','C221','C226','C390','C403','C443'];
const shifts = ['C030','C318','C325','C329','C366','C374','C379','C382','C387','C438'];
const rosters = ['C024','C204','C217','C245','C283','C284','C292','C420','C423','C441'];
const finance = [
  'C034','C380',
  'C003','C132','C163','C166','C170','C286','C302','C038','C301',
  'C014','C018','C020','C022','C029','C044','C045','C048','C050','C054','C055','C057','C067','C069',
  'C073','C077','C084','C092','C100','C111','C119','C125','C235','C263','C264','C276','C294','C298',
  'C309','C316','C319','C326','C335','C348','C352','C354','C355','C357','C361','C365','C376','C393',
  'C394','C396','C422','C426','C430','C431','C433','C436','C439','C446','C450',
];
const assetCodes = ['C031','C306','C311','C336','C372','C437'];
const movements = [...assetCodes,'C006','C070','C231','C267','C288','C130','C373','C381','C404'];
const assetTransfers = ['C109','C113','C116','C122','C123','C353','C152'];
const assets = [...movements,...assetTransfers,'C181','C234','C296'];
const independent = [...releases,...shifts,...media,...sourcing,...rosters,...finance];
const individual = [...instructions,...services,...independent,...assets,...privateReview,...handoffs,...slots,...production,...supply,...trace,...decisionsOnly,...restricted,...vacancies];
const duties = ['C224', 'C227', 'C230', 'C236', 'C237', 'C405', 'C409'];
const baseInbox = [...duties,'C002','C303','C005'];
const groups = [
  ...Array.from({ length:Math.ceil(finance.length/9) }, (_,i) => ({
    title:'independent finance decisions ' + (i+1), ids:finance.slice(i*9, i*9+9),
  })),
  { title:'independent media decisions', ids:media },
  { title:'independent sourcing decisions', ids:sourcing },
  { title:'exact roster coverage', ids:shifts },
  { title:'independent published schedule', ids:rosters },
  { title:'timed instructions', ids:withTime },
  { title:'service instructions and defect categories', ids:instructions.slice(withTime.length,withTime.length+9) },
  { title:'matched condition and snapshot checks', ids:instructions.slice(withTime.length+9) },
  { title:'scheduled transport and delivery checks', ids:transport },
  { title:'scoped service requests', ids:services.slice(transport.length,transport.length+10) },
  { title:'service and record checks', ids:services.slice(transport.length+10,-equipment.length) },
  { title:'timed equipment and key reviews', ids:equipment },
  { title:'independent release evidence', ids:releases },
  { title:'asset registration controls', ids:assetCodes },
  { title:'private asset movement review', ids:movements.slice(assetCodes.length) },
  { title:'internal asset requests and handoffs', ids:assets.slice(movements.length) },
  { title: 'limited lookups and courier handoffs', ids: [...baseInbox, 'C041', 'C121', 'C229', 'C138', 'C142', 'C180', 'C315', 'C345', 'C358', 'C363'] },
  { title: 'owner-only production, schema, calendar and privacy decisions', ids: [...decisionsOnly,...restricted] },
  { title: 'supply requests with explicit unit checks', ids: supply },
  { title: 'one-place vacancies', ids: vacancies.slice(0,7) },
  { title: 'private vacancy requests', ids: vacancies.slice(7) },
  { title: 'production review and approved parts quantity', ids: production },
  { title: 'authorised visitor handoffs', ids: visit },
  { title: 'private active membership checks', ids: memberships },
  { title: 'owner-only local support decisions', ids: support },
  { title: 'private pickup requests', ids: collection },
  { title: 'matched courier handling', ids: courier.slice(0,4) },
  { title: 'food, fragile parcel and collection handoffs', ids: parcelReviews },
  { title: 'schedule reviews and clearance', ids: slots },
  { title: 'trace and transfer requests', ids: trace },
];
for (const width of [360, 1440]) for (const { title, ids } of groups) test(
  title + ' require separate consent at ' + width + ' px', async ({ page }) => {
  const log = await fixtures(page, 'owner');
  const periods = ['C002', 'C134', 'C138', 'C142', 'C345', 'C358', 'C363', 'C386'];
  const zones = [...individual.filter(id=>id!=='C435'), ...baseInbox, 'C121', 'C229', 'C138', 'C180', 'C315', 'C345', 'C358'];
  const inboxes = [...instructions,...services,...independent,...assets, ...baseInbox, ...supply, ...trace, ...vacancies, ...production, ...slots, ...handoffs, ...privateReview];
  const links = ids.map(id => ({
    ...catalogue.routes[id], state: 'draft', recipe: id, sourceId: 'source-' + id, destinationId: 'target-' + id,
    workflow: inboxes.includes(id) ? 'review' : 'lookup', reviewOnly: inboxes.includes(id), partial: true,
    candidates: individual.includes(id) ? [{id:'existing'}] : [],
    requires: releases.includes(id) ? 'confirmedRelease' : instructions.includes(id) ? 'confirmedSupplemental' : media.includes(id) ? 'confirmedMedia' : sourcing.includes(id) ? 'confirmedSourcing' : [...rosters,...shifts].includes(id) ? 'confirmedRoster' : services.includes(id) ? 'confirmedServiceReview' : finance.includes(id) ? 'confirmedFinance' : assets.includes(id) ? 'confirmedAsset' : id === 'C041' ? 'projectOnly' : null,
  }));
  const instance = (id: string, type: string) => ({ id, name: id, type, installation: id, business: 'biz', site: 'North', version: '1.0.0' });
  const decisions: Record<string, unknown>[] = [];
  await page.route('**/api/suite-installations/home', route => route.fulfill({ json: { ...home, state: 'active', connections: links } }));
  await page.route('**/api/apps/source-*/workspace', route => {
    const item = links.find(row => route.request().url().includes(row.sourceId))!;
    if (route.request().method() === 'GET') return route.fulfill({ json: {
      enabled: true, owner: true, recipes: { [item.id]: {
        source: item.source, destination: item.destination, title: item.purpose, effect: item.limit,
        factoryLookup: ![...inboxes, 'C041'].includes(item.id), lookup: !inboxes.includes(item.id),
        finance: finance.includes(item.id), privateFinance: finance.includes(item.id) && item.policies.includes('private'),
        requiresReviewer: independent.includes(item.id), roster:[...rosters,...shifts].includes(item.id), rosterShift:shifts.includes(item.id),
        release:releases.includes(item.id), media:media.includes(item.id), sourcing:sourcing.includes(item.id),
        hireReview: item.id === 'C005', desk: [...instructions,...services,...independent,...assets, ...duties, ...supply, ...trace, ...vacancies, ...production, ...slots, ...handoffs, ...privateReview].includes(item.id), confirmSite: true, fields: item.fields.slice(0,1), targetFields: item.fields.slice(1),
        actions: [], events: [], sourceLabel: 'Sending record', destinationLabel: 'Receiving record',
      } }, links: [], flags: { read: true, write: true, events: true }, businesses: [{ id: 'biz', label: 'Site owner' }],
      instances: [instance(item.sourceId, item.source), instance(item.destinationId, item.destination)],
    } });
    const request = route.request().postDataJSON();
    if (request.operation === 'reviewers') {
      expect(independent).toContain(item.id);
      expect(request).toMatchObject({ destination:item.destinationId, recipe:item.id, business:'biz' });
      return route.fulfill({ json:{ reviewers:[{ id:'assigned', displayName:'Casey', roleName:'Senior reviewer' }] } });
    }
    expect(request.operation).toBe('choices');
    if (inboxes.includes(item.id) && request.instance === item.destinationId) expect(request.reference).toBe('one');
    return route.fulfill({ json: { rows: [{ id: 'one', code: '012', label: 'Local reference' }], next: null } });
  });
  await page.route('**/api/suite-installations/home/review', route => {
    const body = route.request().postDataJSON();
    expect(body.decisions).toHaveLength(1);
    const item = body.decisions[0];
    decisions.push(item);
    const id = item.routeId;
    expect(item.expiresAt).toBeGreaterThan(now());
    expect(item.confirmedSite).toBe(true);
    expect(item.reviewOnly).toBe(inboxes.includes(id) ? true : undefined);
    expect(item.confirmedDuty).toBe(duties.includes(id) ? true : undefined);
    const handoff = handoffs.includes(id);
    const visitTime = id === 'C081' || id === 'C425';
    expect(item.collectorVerified).toBe(id === 'C081' ? true : undefined);
    expect(item.confirmedHandling).toBe(id === 'C152' || courier.includes(id) ? true : undefined);
    expect(item.approvedStart).toBe(id === 'C007' ? '16:00' : undefined);
    expect(item.approvedEnd).toBe(id === 'C007' ? '17:00' : undefined);
    expect(item.serviceCode).toBe(id === 'C012' ? 'CON-01' : undefined);
    expect(item.approvedTime).toBe(['C006','C009','C193','C056'].includes(id) ? '16:15' : undefined);
    expect(item.confirmedHandoff).toBe([...equipmentHandoffs,...transfers,'C132','C360'].includes(id) || assetTransfers.includes(id) || handoff || id === 'C303' ? true : undefined);
    expect(item.projectOnly).toBe(id === 'C041' ? true : undefined);
    expect(item.factoryMatch).toBe([...inboxes, 'C041'].includes(id) ? undefined : true);
    expect(item.confirmedAsset).toBe(assets.includes(id) ? true : undefined);
    expect(item.assetCode).toBe(assetCodes.includes(id) ? 'CAM-501' : undefined);
    expect(item.modelCode).toBe(id === 'C031' ? 'MODEL-01' : undefined);
    expect(item.confirmedFinance).toBe(finance.includes(id) ? true : undefined);
    expect(item.confirmedAccount).toBe(id === 'C111' ? true : undefined);
    expect(item.confirmedPeriodBoundary).toBe(['C431','C433'].includes(id) ? true : undefined);
    expect(item.financePeriod).toBe(finance.includes(id) ? '2026-10-31' : undefined);
    expect(item.confirmedCost).toBe(id === 'C003' ? true : undefined);
    expect(item.approvedChargeMinor).toBe(id === 'C003' ? 41800 : undefined);
    expect(item.confirmedMeasurement).toBe(['C163','C166'].includes(id) ? true : undefined);
    expect(item.confirmedFinish).toBe(id === 'C034' ? true : undefined);
    expect(item.confirmedCurrency).toBe(['C170','C380'].includes(id) ? true : undefined);
    expect(item.confirmedLabour).toBe(id === 'C286' ? true : undefined);
    expect(item.confirmedAggregate).toBe(id === 'C302' ? true : undefined);
    expect(item.confirmedMedia).toBe(media.includes(id) ? true : undefined);
    expect(item.confirmedSourcing).toBe(sourcing.includes(id) ? true : undefined);
    expect(item.confirmedRelease).toBe(releases.includes(id) ? true : undefined);
    expect(item.scheduledEnd).toBe(id === 'C368' || shifts.includes(id) ? '2030-10-02T14:35' : undefined);
    expect(item.scheduledFor).toBe(releaseTimes.includes(id) || shifts.includes(id) ? '2030-10-02T12:30' : id === 'C255' ? '2029-07-07T11:00' : undefined);
    expect(item.confirmedRoster).toBe([...rosters,...shifts].includes(id) ? true : undefined);
    expect(item.confirmedGroupMapping).toBe(id === 'C103' ? true : undefined);
    expect(item.confirmedSupplemental).toBe(instructions.includes(id) ? true : undefined);
    expect(item.instructionCode).toBe(id === 'C019' ? 'mechanical' : id === 'C051' ? 'plumbing' : undefined);
    expect(item.instructionPriority).toBe(id === 'C051' ? 'normal' : undefined);
    expect(item.instructionCount).toBe(withCount.includes(id) ? 11 : undefined);
    expect(item.instructionAt).toBe(withTime.includes(id) ? '2030-07-03T10:00' : undefined);
    expect(item.instructionEnd).toBe(id === 'C400' ? '2030-07-03T12:00' : undefined);
    expect(item.instructionDate).toBe(id === 'C106' ? '2026-10-05' : withDay.includes(id) ? '2030-07-03' : undefined);
    expect(item.confirmedServiceReview).toBe(services.includes(id) ? true : undefined);
    expect(item.minimumGroup).toBe(['C103','C242','C341','C416'].includes(id) ? 5 : undefined);
    expect(item.mealCode).toBe(id === 'C242' ? 'MAIN' : undefined);
    expect(item.measureCode).toBe(id === 'C445' ? 'T10' : undefined);
    expect(item.reviewerId).toBe(independent.includes(id) ? 'assigned' : undefined);
    expect(item.checkPeriodConfirmed).toBe(ledgerReleases.includes(id) || id === 'C252' || sourcing.includes(id) || movements.includes(id) || periods.includes(id) ? true : undefined);
    expect(item.zone).toBe(zones.includes(id) ? 'Australia/Sydney' : undefined);
    expect(item.confirmedSupply).toBe(supply.includes(id) ? true : undefined);
    expect(item.approvedPartsQuantity).toBe(id === 'C139' ? 20 : undefined);
    expect(item.confirmedProduction).toBe(production.includes(id) ? true : undefined);
    expect(item.confirmedTrace).toBe(trace.includes(id) ? true : undefined);
    const vacancy = vacancies.includes(id);
    const slot = slots.includes(id);
    const range = slot && !['C079','C080'].includes(id);
    expect(item.confirmedSlot).toBe(slot ? true : undefined);
    expect(item.confirmedVacancy).toBe(vacancy ? true : undefined);
    expect(item.durationMinutes).toBe(vacancy ? 45 : undefined);
    expect(item.capacityCount).toBe(vacancy ? (['C225','C407'].includes(id) ? 3 : 1) : undefined);
    expect(item.evidenceRef).toBe([...instructions,...services,...independent,...assets,...decisionsOnly,...restricted,...vacancies,...slots,...handoffs,...privateReview].includes(id) ? 'AB/23.7-0' : undefined);
    expect(item.approvedCutTenths).toBe(id === 'C398' ? 40 : undefined);
    expect(item.effectiveOnRelease).toBe(id === 'C134' ? true : undefined);
    expect(item.approveSchema).toBe(id === 'C435' ? true : undefined);
    expect(item.schemaRevision).toBe(id === 'C435' ? 1 : undefined);
    expect(item.reviewedLanguage).toBe(id === 'C275' ? 'fr-CA' : undefined);
    if (support.includes(id)) {
      for (const key of ['device_ref','device_type','category_code','equipment_ref','localContact']) expect(item[key]).toBeUndefined();
    }
    expect(item.confirmedPrivate).toBe(services.includes(id) || ([...instructions,...independent].includes(id) && catalogue.routes[id].policies.includes('private')) || assets.includes(id) || privateReview.includes(id) || handoff || vacancy || restricted.includes(id) ? true : undefined);
    const short = vacancy || ['C186','C208'].includes(id);
    expect(item.confirmedWindow).toBe(short ? true : undefined);
    if (privateReview.includes(id)) expect(item.expiresAt).toBeLessThanOrEqual(now()+86400);
    if (short) expect(item.expiresAt).toBeLessThanOrEqual(now()+300);
    expect(item.availableUntil).toBe(id === 'C186' ? '18:45' : undefined);
    expect(item.travelMinutes).toBe(id === 'C186' ? 15 : undefined);
    expect(item.requiredLitres).toBe(id === 'C186' ? 50 : undefined);
    const calendar = ['C167','C305','C413'].includes(id);
    expect(item.approveCalendar).toBe(calendar ? true : undefined);
    expect(item.calendarDate).toBe(visitTime || calendar || vacancy || slot ? '2030-10-05' : undefined);
    expect(item.calendarStart).toBe(visitTime || courier.includes(id) || calendar || vacancy || slot ? '17:30' : undefined);
    expect(item.calendarEndDate).toBe(id === 'C167' ? '2030-10-06' : id === 'C305' ? '2030-10-05' : undefined);
    expect(item.calendarEnd).toBe(id === 'C167' ? '00:01' : visitTime || range || id === 'C305' ? '19:59' : undefined);
    const preview = { ...item.selection, site: 'North', digest: 'checked-' + id, revision: 1, matched: 1, new: 0,
      ambiguous: 0, incompatible: 0, skipped: 0, map: { source: { code: '012' }, destination: { code: '012' } } };
    return route.fulfill({ json: { results: [{ id, success: true, preview }] } });
  });
  await page.setViewportSize({ width, height: 844 });
  await page.goto('/suite-installations/home?view=review');
  for (const [index,item] of links.entries()) {
    const id = item.id;
    const row = page.locator('.su-scope').nth(index);
    await row.locator('summary').first().click();
    await expect(row.getByLabel('Compatible existing mappings')).toHaveCount(0);
    await row.getByRole('button', { name: 'Review a new mapping' }).click();
    if (inboxes.includes(id)) await expect(row.getByRole('combobox', { name: 'Receiving record' })).toHaveCount(0);
    await row.getByLabel('Sending record').selectOption('one');
    await row.getByRole('combobox', { name: 'Receiving record' }).selectOption('one');
    await row.getByRole('checkbox', { name: /I confirm both installations cover/ }).check();
    await row.getByRole('button', { name: 'Select required fields' }).click();
    if (zones.includes(id)) await row.getByLabel('Site time zone').fill('Australia/Sydney');
    await row.locator('input[type=datetime-local]').last().fill('2033-05-06T10:20');
    if (['C226','C403'].includes(id)) await expect(row).toContainText('three contributors');
    if (['C241','C262'].includes(id)) await expect(row).toContainText('exactly one match');
    if (id === 'C255') await row.getByLabel('Approved deadline in site time').fill('2029-07-07T11:00');
    const submit = row.getByRole('button', { name: 'Preview mapping' });
    if (independent.includes(id)) {
      const reviewer = row.getByLabel('Independent reviewer');
      await expect(reviewer).toHaveValue('');
      await expect(row.getByLabel('Decision reference')).toBeDisabled();
      await reviewer.selectOption('assigned');
      await row.getByLabel('Decision reference').fill('AB/23.7-0');
      if (releaseTimes.includes(id)) {
        await row.locator('input[type=datetime-local]').first().fill('2030-10-02T12:30');
        if (id === 'C368') {
          await row.getByLabel('Conflict end').fill('2030-10-03T14:35');
          await expect(row.getByLabel(/original release documentation/)).toBeDisabled();
          await row.getByLabel('Conflict end').fill('2030-10-02T14:35');
        }
      }
      if (id === 'C072') await expect(row).toContainText('VIN and year locally');
      if (id === 'C327') await expect(row).toContainText('existing internal fabrication order');
      if (id === 'C146') await expect(row).toContainText('existing local meter and maintenance plan');
      if (id === 'C418') await expect(row).toContainText('poster revision for this exact show');
      if (shifts.includes(id)) {
        await row.getByLabel('Appointment start').fill('2030-10-02T12:30');
        const end = row.getByLabel(id === 'C318' ? 'Repair appointment due' : 'Appointment end');
        await end.fill('2030-10-02T12:30');
        await expect(row.getByLabel(/selected private references/)).toBeDisabled();
        await end.fill('2030-10-03T09:00');
        await expect(row.getByText('Choose a later end on the same day.')).toBeVisible();
        await end.fill('2030-10-02T14:35');
      }
      if (finance.includes(id)) await row.getByLabel('Accounting period end').fill('2026-10-31');
      if (id === 'C003') {
        await row.getByLabel('Approved hire charge in AUD cents').fill('100000000');
        await expect(row.getByLabel(/independently approved hire charge/)).toBeDisabled();
        await row.getByLabel('Approved hire charge in AUD cents').fill('41800');
        await row.getByLabel(/independently approved hire charge/).check();
      }
      if (id === 'C132') await row.getByLabel(/verified payment and the local collector/).check();
      if (id === 'C163' || id === 'C166') await row.getByLabel(/exact tonne rate/).check();
      if (id === 'C034') await row.getByLabel(/approved room finish code/).check();
      if (id === 'C380') await row.getByLabel(/proposal used AUD/).check();
      if (id === 'C170') await row.getByLabel(/currency was AUD/).check();
      if (id === 'C286') await row.getByLabel(/entry and its timesheet/).check();
      if (id === 'C302') await row.getByLabel(/final completed monthly cohort/).check();
      if (id === 'C111') await row.getByLabel(/selected product and customer/).check();
      if (['C431','C433'].includes(id)) await row.getByLabel(/exactly matches the agreement end/).check();
      if (sourcing.includes(id) || id === 'C252' || ledgerReleases.includes(id)) await row.getByLabel(/accounting period is open/).check();
      if (catalogue.routes[id].policies.includes('private')) await row.getByLabel(/selected private references/).check();
    }
    if (instructions.includes(id)) {
      await row.getByLabel('Decision reference').fill('AB/23.7-0');
      const consent = row.getByLabel(/I verified the exact service/);
      if (!['C222','C087','C095','C320','C332'].includes(id)) await expect(consent).toBeDisabled();
      if (['C103','C341','C416'].includes(id)) await row.getByLabel('Minimum group size').fill('5');
      if (withTime.includes(id)) await row.locator('input[type=datetime-local]').first().fill('2030-07-03T10:00');
      if (withDay.includes(id)) await row.locator('input[type=date]').fill(id === 'C106' ? '2026-10-05' : '2030-07-03');
      if (id === 'C400') {
        await row.getByLabel('Instrument request ends').fill('2030-07-04T11:00');
        await expect(consent).toBeDisabled();
        await row.getByLabel('Instrument request ends').fill('2030-07-03T12:00');
      }
      if (withCount.includes(id)) {
        const count = id === 'C103' ? row.getByLabel('Authorised bed total')
          : id === 'C341' ? row.getByLabel('Released portions for confirmed meal selections')
          : id === 'C118' ? row.getByLabel('Approved power load in amps') : row.locator('input[inputmode=numeric]');
        await count.fill('10000');
        await expect(consent).toBeDisabled();
        if (id === 'C341' || id === 'C103') {
          await count.fill('4');
          await expect(row.getByText(/must meet the minimum group size/)).toBeVisible();
          await expect(consent).toBeDisabled();
        }
        if (id === 'C118') await expect(row).toContainText('arrival inside the allocated setup window');
        await count.fill('11');
      }
      if (id === 'C103') await row.getByLabel(/every shared bunk/).check();
      if (id === 'C019') await row.getByLabel('Instrument fault').selectOption('mechanical');
      if (id === 'C051') {
        await row.getByLabel('Defect category').selectOption('plumbing');
        await expect(consent).toBeDisabled();
        await row.getByLabel('Defect priority').selectOption('normal');
      }
      if (catalogue.routes[id].policies.includes('private')) await row.getByLabel(/selected private references/).check();
    }
    if (services.includes(id)) {
      await row.getByLabel('Decision reference').fill('AB/23.7-0');
      if (id === 'C007') {
        await row.getByLabel('Approved shoot start').fill('16:00');
        await row.getByLabel('Approved shoot end').fill('15:00');
        await expect(row.getByLabel(/selected private references/)).toBeDisabled();
        await row.getByLabel('Approved shoot end').fill('17:00');
      }
      if (id === 'C012') await row.getByLabel('Contracted service code').fill('CON-01');
      if (id === 'C009' || id === 'C056' || id === 'C193') {
        await expect(row.getByLabel(/selected private references/)).toBeDisabled();
        await row.getByLabel(/Approved pickup time|Approved loan due time|Due time on the reservation return date/).fill('16:15');
      }
      if ([...equipmentHandoffs,...transfers].includes(id)) await row.getByLabel(/local contact and the handoff details/).check();
      if (id === 'C360') await row.getByLabel(/completed pick is ready/).check();
      if (id === 'C242') {
        await row.getByLabel('Main meal code').fill('MAIN');
        await row.getByLabel('Minimum group size').fill('4');
        await expect(row.getByLabel(/selected private references/)).toBeDisabled();
        await row.getByLabel('Minimum group size').fill('5');
      }
      if (id === 'C445') await row.getByLabel('Approved trial measure code', { exact:true }).fill('T10');
      await row.getByLabel(/selected private references/).check();
    }
    if (assets.includes(id)) {
      await row.getByLabel('Decision reference').fill('AB/23.7-0');
      if (id === 'C006') {
        await expect(row.getByLabel(/selected private references/)).toBeDisabled();
        await row.getByLabel(/Authorised due time on the kit end date/).first().fill('16:15');
      }
      if (assetCodes.includes(id)) {
        await row.getByLabel('Receiving asset code').fill('bad/code');
        await expect(row.getByLabel(/selected private references/)).toBeDisabled();
        await row.getByLabel('Receiving asset code').fill('CAM-501');
      }
      if (id === 'C031') await row.getByLabel('Source model code').fill('MODEL-01');
      if (movements.includes(id)) await row.getByLabel(/period is open, quantities/).check();
      if (assetTransfers.includes(id)) await row.getByLabel(/local contact and the handoff/).check();
      if (id === 'C152') await row.getByLabel(/handling requirements with/).check();
      await row.getByLabel(/selected private references/).check();
    }
    if (privateReview.includes(id)) {
      await row.getByLabel('Decision reference').fill('AB/23.7-0');
      await expect(row.getByText(/Choose a future time/)).toBeVisible();
      await row.getByRole('button', { name:'End within 24 hours' }).click();
      if (id === 'C090' || id === 'C448') await expect(row).toContainText('recipient contact locally');
      if (id === 'C200') await expect(row).toContainText('room and the equipment');
      if (id === 'C272') await expect(row).toContainText('helpdesk sets the category locally');
      if (id === 'C275') {
        await row.getByLabel('Reviewed language code').fill('fr-ca');
        await expect(row.getByRole('checkbox',{name:/a private review for/})).toBeDisabled();
        await row.getByLabel('Reviewed language code').fill('fr-CA');
      }
      if (id === 'C232') await expect(row).toContainText('season reference');
    }
    if (handoffs.includes(id)) {
      await row.getByLabel('Decision reference').fill('AB/23.7-0');
      if (id === 'C081' || id === 'C425') {
        await row.getByLabel('Schedule date').fill('2030-10-05');
        await row.getByLabel('Start time at site').fill('17:30');
        await row.getByLabel('End time at site').fill('19:59');
      } else if (courier.includes(id)) await row.getByLabel('Courier handoff time at site').fill('17:30');
      if (id === 'C112' || id === 'C347') await expect(row).toContainText('same-day chilled handling');
      if (id === 'C124' || id === 'C427') await expect(row).toContainText('fragile handling');
      if (visit.includes(id)) await expect(row).toContainText('active host');
      if (collection.includes(id)) await expect(row).toContainText('time-stamped collection slot');
      await row.getByRole('checkbox', {name:/checked for duplicate requests/}).check();
    }
    if (slots.includes(id)) {
      await row.getByLabel('Decision reference').fill('AB/23.7-0');
      await row.getByLabel('Schedule date').fill('2030-10-05');
      if (id === 'C079' || id === 'C080') {
        await expect(row).toContainText('return clearance');
        await row.getByLabel('Scheduled time at site').fill('17:30');
        await expect(row.getByLabel('End time at site')).toHaveCount(0);
      } else {
        if (id === 'C010' || id === 'C011') await expect(row).toContainText('towing capability');
        await row.getByLabel('Start time at site').fill('17:30');
        await row.getByLabel('End time at site').fill('17:00');
        await expect(row.getByRole('checkbox',{name:/selected schedule/})).toBeDisabled();
        await row.getByLabel('End time at site').fill('19:59');
      }
    }
    if (vacancies.includes(id)) {
      const release = row.getByRole('checkbox', { name: /this vacancy is available/ });
      await row.getByLabel('Decision reference').fill('AB/23.7-0');
      await row.getByLabel('Service date').fill('2030-10-05');
      await row.getByLabel('Service time').fill('17:30');
      await row.getByLabel('Duration in minutes').fill('481');
      if (['C225','C407'].includes(id)) await row.getByLabel('Available places').fill('3');
      await expect(release).toBeDisabled();
      await row.getByLabel('Duration in minutes').fill('45');
      await expect(row.getByText(/Choose a future time/)).toBeVisible();
      await row.getByRole('button', { name: 'End within five minutes' }).click();
      if (id === 'C192') await expect(row).toContainText('clinic release');
      await release.check();
      await row.getByRole('checkbox',{name:/window is still free/}).check();
    }
    if (id === 'C139') {
      const parts = row.getByLabel('Approved number of parts');
      await parts.fill('100000000');
      await expect(row.getByRole('checkbox', {name:/ruled out duplicate work/})).toBeDisabled();
      await parts.fill('20');
    }
    if (id === 'C398') {
      const length = row.getByLabel('Approved cut length in tenths of a metre');
      const check = row.getByRole('checkbox', {name:/ruled out pending supply/});
      await length.fill('0');
      await expect(check).toBeDisabled();
      await length.fill('99999999');
      await check.check();
      await length.fill('40');
      await expect(check).not.toBeChecked();
    }
    if (inboxes.includes(id) || id === 'C041') {
      await expect(submit).toBeDisabled();
      await row.getByRole('checkbox', { name: /inbox review only|project drawing revision lookup only/ }).check();
      if (instructions.includes(id) || services.includes(id) || assets.includes(id) || independent.includes(id)) {
        await expect(submit).toBeDisabled();
        await row.getByLabel(/no inventory or custody changes|I request an independent review only|Nobody is assigned|current service record|I verified the exact service|matched the current media|current proof, print quantity|ruled out duplicate supply|original release documentation/).check();
      }
      if (vacancies.includes(id)) {
        await expect(submit).toBeDisabled();
        await row.getByRole('checkbox',{name:/sharing the selected vacancy/}).check();
      }
      if (privateReview.includes(id)) {
        await expect(submit).toBeDisabled();
        await row.getByRole('checkbox',{name:/I matched this member|a private review for/}).check();
      }
      if (handoffs.includes(id)) {
        await expect(submit).toBeDisabled();
        await row.getByRole('checkbox',{name:/this private handoff/}).check();
        if (id === 'C081' || courier.includes(id)) {
          await expect(submit).toBeDisabled();
          await row.getByRole('checkbox',{name:/collector’s identity|local handling requirements/}).check();
        }
      }
      if (slots.includes(id)) {
        await expect(submit).toBeDisabled();
        await row.getByRole('checkbox',{name:/selected schedule/}).check();
      }
      if (production.includes(id)) {
        if (id === 'C299') await expect(row).toContainText('no restocking order is outstanding');
        if (id === 'C343') await expect(row).toContainText('One pack matches one pack');
        await expect(submit).toBeDisabled();
        await row.getByRole('checkbox', {name:/ruled out duplicate work/}).check();
      }
      if (supply.includes(id) || trace.includes(id)) {
        await expect(submit).toBeDisabled();
        if (id === 'C149') await expect(row).toContainText('Each pack is one intact carton');
        if (id === 'C295') await expect(row).toContainText('this asset is still missing');
        if (id === 'C328') await expect(row).toContainText('replacement request');
        await row.getByRole('checkbox', {name:/ruled out pending supply|ruled out duplicate release/}).check();
      }
      if (duties.includes(id) || id === 'C002' || id === 'C303') {
        await expect(submit).toBeDisabled();
        await row.getByRole('checkbox', { name: /damaged serialised unit|courier stop appointment|selected duty and shift times/ }).check();
      }
    } else {
      await row.getByRole('checkbox', { name: /I matched|I verified|I checked both records|I checked this route/ }).check();
      if (individual.includes(id)) {
        await expect(submit).toBeDisabled();
        const ref = row.getByLabel('Decision reference');
        await ref.fill('not a code');
        await expect(row.getByRole('alert').filter({ hasText: /Start with a letter/ })).toBeVisible();
        await ref.fill('AB/23.7-0');
        if (id === 'C435') await row.getByLabel('Schema revision').fill('1');
        if (['C167','C305','C413'].includes(id)) {
          await row.getByLabel(id === 'C413' ? 'Grant closing date' : 'Start date').fill('2030-10-05');
          await row.getByLabel(id === 'C413' ? 'Closing time' : 'Start time').fill('17:30');
          if (id !== 'C413') {
            await row.getByLabel('End date').fill('2030-10-06');
            await row.getByLabel('End time').fill('19:59');
            await expect(row.getByRole('checkbox',{name:/exact calendar times/})).toBeDisabled();
            if (id === 'C305') await row.getByLabel('End date').fill('2030-10-05');
            else await row.getByLabel('End time').fill('00:01');
          }
        }
        if (id === 'C186') {
          await row.getByLabel('Travel minutes').fill('15');
          await row.getByLabel('Required litres').fill('50');
          await row.getByLabel('Available until').fill('18:45');
        }
        await row.getByRole('checkbox',{name:/exact calendar times|each bill of materials|this version of the validation rule|this private lookup/}).check();
        if (id === 'C208' || id === 'C186') {
          await expect(row.getByText(/Choose a future time/)).toBeVisible();
          await row.getByRole('button', { name: 'End within five minutes' }).click();
          await expect(submit).toBeDisabled();
          await row.getByRole('checkbox',{name:/window is still free/}).check();
        }
      }
      if (periods.includes(id)) {
        await expect(submit).toBeDisabled();
        await row.getByRole('checkbox', { name: /reporting period/ }).check();
      }
    }
    await submit.click();
    const allow = row.getByRole('button', { name: inboxes.includes(id) ? 'Connect for inbox review' : 'Connect read-only' });
    await expect(allow).toBeDisabled();
    await expect(row.getByRole('button', { name: 'Add to reviewed group' })).toHaveCount(0);
    await fits(page);
    await row.getByRole('checkbox', { name: /I confirm both installations belong/ }).check();
    if (id === 'C022') {
      await row.getByRole('button', {name:'Refresh reviewers'}).click();
      await expect(allow).toHaveCount(0);
      await expect(submit).toBeDisabled();
      await row.getByLabel('Independent reviewer').selectOption('assigned');
      await row.getByLabel(/I request an independent review only/).check();
      await row.getByLabel(/inbox review only/).check();
      await submit.click();
      await row.getByRole('checkbox', { name: /I confirm both installations belong/ }).check();
    }
    if (id === 'C435') {
      await row.getByLabel('Schema revision').fill('2');
      await expect(allow).toHaveCount(0);
      await expect(submit).toBeDisabled();
      await row.getByLabel('Schema revision').fill('1');
      await row.getByRole('checkbox',{name:/this version of the validation rule/}).check();
      await submit.click();
      await expect(allow).toBeDisabled();
      await row.getByRole('checkbox', { name: /I confirm both installations belong/ }).check();
    }
    await allow.click();
    await expect(row.getByRole('button', { name: 'Review a new mapping' })).toHaveCount(0);
  }
  expect(decisions.map(item => item.operation)).toEqual(ids.flatMap(id => id === 'C435' || id === 'C022' ? ['preview','preview','activate'] : ['preview', 'activate']));
  expect(log.actions).toEqual([]);
});

for (const width of [360,1440]) test('the assigned review stays scoped and checks fresh evidence at ' + width + ' px', async ({ page }) => {
  await fixtures(page, 'owner');
  await page.setViewportSize({ width, height:844 });
  let token = 'first';
  const seen:string[] = [];
  const responded:string[] = [];
  await page.route('**/api/apps/receiver/workspace', route => {
    const body = route.request().postDataJSON();
    expect(['specific','stale','decline','waiting','premature','incomplete']).toContain(body.link);
    if (body.operation === 'overview') {
      const link = { id:body.link, status:'commands', recipe:'C022', revision:2, source:'source', destination:'receiver' };
      return route.fulfill({json:{ enabled:true, owner:false, flags:{ write:true, read:true, events:true },
        instances:[], recipes:{ C022:{ requiresReviewer:true, finance:true, desk:true, title:'Review service', effect:'No costs posted.' } },
        links:[{ ...link, id:'other' }, ...(body.link === 'stale' ? [] : [link])],
      }});
    }
    expect(body.revision).toBe(2);
    if (body.operation === 'inspect') {
      seen.push(body.link);
      const waiting = body.link === 'waiting' || body.link === 'premature';
      const status = waiting ? 'unsent' : responded.includes(body.link) ? body.link === 'decline' ? 'rejected' : 'reviewed' : 'review';
      return route.fulfill({ json:{ map:{ source:{code:'visit'},destination:{code:'job'} },
        owner:false, site:'North', asOf:now(), state:{ sending:false, requestStatus:status, requiresReviewer:true,
          ...(body.link === 'waiting' || body.link === 'incomplete' ? {} : {financePeriod:'2026-10-31', evidenceRef:'CASE/101'}),
          reviewerLabel:'Alex', references: waiting ? [] : status === 'reviewed' ? [{ duration_min:30 }] : [{ digest:token + 'c'.repeat(64) }],
          decisionToken:waiting ? null : token, canRespond:status === 'review',
        }, events:[], rows:[], audit:[],
      }});
    }
    expect(body.confirm).toBe('second');
    if (body.link === 'specific') {
      expect(body.operation).toBe('acknowledge');
      expect(body.manualApproval).toBe(true);
    } else {
      expect(body.operation).toBe('decline');
      expect(body.manualApproval).toBeUndefined();
      expect(body.reason).toBe('duplicate');
    }
    responded.push(body.link);
    return route.fulfill({json:{ status:body.link === 'specific' ? 'reviewed' : 'rejected' }});
  });
  await page.goto('/apps/receiver/review/stale');
  await expect(page.getByText(/review is unavailable/)).toBeVisible();
  expect(seen).toEqual([]);
  await page.goto('/apps/receiver/review/waiting');
  await expect(page.getByText('Waiting for the source app to send a request')).toBeVisible();
  await expect(page.locator('.su')).not.toContainText(/CASE\/101|2026-10-31|Digest|Approve evidence/);
  for (const invalid of ['premature','incomplete']) {
    await page.goto('/apps/receiver/review/' + invalid);
    await expect(page.getByRole('alert')).toBeVisible();
    await expect(page.locator('.su')).not.toContainText(/CASE\/101|2026-10-31|Digest|Approve evidence/);
  }
  await page.goto('/apps/receiver/review/specific');
  const agree = page.getByLabel(/I independently verified the evidence/);
  const approve = page.getByRole('button',{name:'Approve evidence'});
  await expect(approve).toBeDisabled();
  await expect(page.locator('.su')).not.toContainText('Duration min');
  await expect(page.getByRole('button',{name:/Disconnect|Send for review|Enable commands|Pause/})).toHaveCount(0);
  await agree.check();
  await fits(page);
  token = 'second';
  await page.getByRole('button', {name:'Test and refresh'}).click();
  await expect(agree).not.toBeChecked();
  await expect(approve).toBeDisabled();
  await agree.check();
  await approve.click();
  await expect(page.getByText('Duration min')).toBeVisible();
  await page.goto('/apps/receiver/review/decline');
  await page.getByText('Decline request').click();
  await page.getByLabel('Reason').selectOption('duplicate');
  await page.getByRole('button',{name:'Confirm decline'}).click();
  await expect(page.getByText('Declined', {exact:true})).toBeVisible();
  expect(responded).toEqual(['specific','decline']);
  expect(seen).not.toContain('other');
});

test('a review address preserves the exact destination across sign-in', async ({page}) => {
  await fixtures(page,'guest');
  await page.goto('/apps/receiver/review/request');
  await expect(page).toHaveURL(/\/login\?/);
  expect(new URL(page.url()).searchParams.get('redirect')).toBe('/apps/receiver/review/request');
});

test('the reviewed depot can receive register lookups, older depots cannot receive kit reservations', async ({ page }) => {
  await fixtures(page, 'owner');
  const links = ['C001', 'C004'].map(id => ({
    ...catalogue.routes[id], state: 'draft', recipe: id, sourceId: 'source-' + id, destinationId: 'target-' + id,
  }));
  const instance = (id: string, type: string, version = '1.0.0') => ({ id, name: id, type, installation: id, business: 'biz', site: 'North', version });
  await page.route('**/api/suite-installations/home', route => route.fulfill({ json: { ...home, state: 'active', connections: links } }));
  await page.route('**/api/apps/source-*/workspace', route => {
    if (route.request().method() !== 'GET') return route.fulfill({ json: { rows: [], next: null } });
    const item = links.find(row => route.request().url().includes(row.sourceId))!;
    const forward = item.id === 'C001';
    const source = forward ? 'register' : 'party';
    const destination = forward ? 'hire' : 'kitHire';
    return route.fulfill({ json: {
      enabled: true, owner: true, recipes: { [item.id]: {
        source, destination, title: item.purpose, effect: item.limit, lookup: forward, hireReview: !forward,
        fields: item.fields, targetFields: [], actions: [], events: [],
      } }, links: [], flags: { read: true, write: true, events: true }, businesses: [{ id: 'biz', label: 'Site owner' }],
      instances: [instance(item.sourceId, source), instance('another', destination),
        instance(item.destinationId, forward ? 'kitHire' : 'hire', forward ? '1.1.1' : '1.0.0'),
        // The host leaves out other versions of an app, and marks one whose backend was changed like this.
        { id: 'unsupported', name: 'unsupported', type: 'kitHire', unavailable: 'unreviewed_backend' }],
    } });
  });
  await page.goto('/suite-installations/home?view=review');
  for (const item of links) {
    const row = page.locator('.su-scope').filter({ hasText: item.purpose });
    await row.locator('summary').first().click();
    await row.getByRole('button', { name: 'Review a new mapping' }).click();
    if (item.id === 'C001') {
      const select = row.getByLabel('Receiving app', { exact: false });
      await expect(select).toHaveValue('target-C001');
      await expect(select.locator('option[value="unsupported"]')).toHaveCount(0);
    } else {
      await expect(row.getByText(/Access required. Check both apps/)).toBeVisible();
      await expect(row.locator('form')).toHaveCount(0);
    }
  }
});

test('all inbox designs disclose limited effects, require explicit attachment and respect host availability', async ({ page }) => {
  const log = await fixtures(page, 'owner');
  let qualified = false;
  const reviews = Object.values(catalogue.routes).filter(item => item.workflow === 'review');
  expect(reviews).toHaveLength(54);
  const match = { id: 'link', digest: 'exact-revision', revision: 4, fields: ['load_ref'],
    targetFields: ['window_at', 'stop_ref'], mapping: 'Load → stop', site: 'North', status: 'read', expiresAt: now() + 600 };
  const decisions: unknown[] = [];
  await page.route('**/api/suite-installations/home', route => route.fulfill({ json: {
    ...home, state: 'active', connections: reviews.map(row => ({
      ...row, state: 'draft', recipe: row.id, sourceId: 'source', destinationId: 'destination',
      partial: true, reviewOnly: qualified, candidates: row.id === 'C005' ? [match] : [],
    })),
  } }));
  await page.route('**/api/suite-installations/home/review', route => {
    decisions.push(route.request().postDataJSON());
    return route.fulfill({ json: { results: [{ id: 'C005', success: true }] } });
  });
  await page.goto('/suite-installations/home?view=review');
  const scope = page.locator('.su-scope');
  await expect(scope.locator('summary').filter({ hasText: 'Inbox review only' })).toHaveCount(54);
  const row = scope.filter({ hasText: catalogue.routes.C005.purpose });
  await row.locator('summary').first().click();
  await expect(row.getByText(/Inbox review is unavailable/)).toBeVisible();
  await expect(row.locator('button, select')).toHaveCount(0);
  qualified = true;
  await page.reload();
  await row.locator('summary').first().click();
  await row.getByLabel('Compatible existing mappings').selectOption(match.id);
  const attach = row.getByRole('button', { name: 'Use this mapping' });
  await expect(attach).toBeDisabled();
  expect(decisions).toEqual([]);
  await row.getByRole('checkbox', { name: /I consent to inbox review only/ }).check();
  await attach.click();
  await expect(attach).toHaveCount(0);
  expect(decisions).toEqual([{ decisions: [{
    routeId: 'C005', revision: 2, operation: 'attach', link: 'link', linkRevision: 4, confirm: 'exact-revision',
    enrol: true, reviewOnly: true,
  }] }]);
  expect(log.actions).toEqual([]);
});

test('disabled discovery and installation preserve owner jobs, hide unavailable actions and keep ordinary apps accessible', async ({ page }) => {
  const log = await fixtures(page, 'owner');
  await page.route('**/api/suites', route => route.fulfill({ json: { suites: [], installEnabled: false } }));
  await page.route('**/api/suite-context', route => route.fulfill({ json: {
    businesses: [], jobs: [job], installEnabled: false, installations: [
      { ...home, state: 'active', instanceKey: 'Primary' },
      { ...home, state: 'paused', siteId: 'South', instanceKey: 'West', installationId: 'south' },
    ],
  } }));
  await page.goto('/suites');
  await expect(page.getByText('North', { exact: false })).toContainText('Primary');
  await expect(page.getByText('South', { exact: false })).toContainText('West');
  await expect(page.locator('.su-card')).toHaveCount(0);
  await expect(page.locator('.su a[href="/suite-jobs/job"]')).toBeVisible();
  await expect(page.locator('.su').getByRole('link', { name: 'Browse individual apps' })).toHaveAttribute('href', '/packs');
  await page.route('**/api/suites/mining', route => route.fulfill({ json: {
    suite: mine, routes: mine.core.routes.map(id => catalogue.routes[id]),
    apps: mine.core.apps.map(id => catalogue.apps[id]), installEnabled: false,
  } }));
  await page.goto('/suites/mining');
  await expect(page.getByText(/Suite installation is paused/)).toBeVisible();
  await expect(page.locator('.su-action')).toHaveCount(0);
  await page.route('**/api/suite-installations/home', route => route.fulfill({ json: {
    ...home, state: 'active', installEnabled: false, connections: [{
      ...connections[0], recipe: 'C153', ready: false, state: 'draft', sourceId: 'source', destinationId: 'destination',
    }],
  } }));
  await page.goto('/suite-installations/home');
  await expect(page.locator('.su a[href^="?change="]')).toHaveCount(0);
  await page.getByRole('button', { name: 'Review connections' }).click();
  await page.locator('summary').filter({ hasText: 'Identify shift plant' }).click();
  await expect(page.getByRole('button', { name: 'Review a new mapping' })).toHaveCount(0);
  expect(log.plans).toBe(0);
  expect(log.actions).toEqual([]);
});
for (const width of [390, 1440]) {
  test('customisation survives login but requires a new acknowledgement at ' + width, async ({ page }) => {
    const guest = await fixtures(page, 'guest');
    await page.setViewportSize({ width, height: 900 });
    await page.goto('/suites/mining');
    await expect(page.getByRole('checkbox', { name: /Include Business Asset Register/ })).toHaveCount(0);
    await page.getByRole('button', { name: 'Customise', exact: true }).click();
    await page.getByRole('checkbox', { name: /Include Business Asset Register/ }).uncheck();
    const login = await page.getByRole('link', { name: 'Sign in to review installation' }).getAttribute('href');
    const signup = await page.getByRole('link', { name: 'Create an account', exact: true }).getAttribute('href');
    const redirect = (url: string) => new URL(url, page.url()).searchParams.get('redirect');
    expect(redirect(login!)).toBe('/suites/mining?exclude=FL-243');
    expect(redirect(signup!)).toBe(redirect(login!));
    expect(guest.actions).toEqual([]);
    const owner = await fixtures(page, 'owner');
    await page.goto(redirect(login!)! + '&acknowledgeCustom=true');
    const agree = page.getByRole('checkbox', { name: /checked the missing apps/ });
    await expect(agree).not.toBeChecked();
    await expect(page.getByRole('button', { name: 'Install suite' })).toHaveCount(0);
    expect(owner.plans).toBe(0);
    const request = page.waitForRequest(req => req.url().endsWith('/suite-plans'));
    await agree.check();
    expect((await request).postDataJSON()).toMatchObject({
      selections: ['S12'], exclude: ['FL-243'], acknowledgeCustom: true,
    });
    await fits(page);
    expect(owner.actions).toEqual([]);
  });

  test('interrupted acknowledgement recovers the same job and history without resubmitting at ' + width, async ({ page }) => {
    const log = await fixtures(page, 'owner');
    await page.setViewportSize({ width, height: 900 });
    let posts = 0;
    const accepted = { ...job, planId: 'plan-1', action: 'install', createdAt: now(), updatedAt: now(),
      steps: [{ ...job.steps[0], name: applications[0].name }] };
    await page.route('**/api/suite-context', route => route.fulfill({ json: {
      businesses: [{ id: 'biz', name: 'Example Mine', sites: ['North'] }], installations: [],
      jobs: posts ? [accepted] : [], folders: [], installEnabled: true,
    } }));
    await page.route('**/api/suite-plans/*/install', route => {
      expect(route.request().headers()['idempotency-key']).toBe('suite-plan-1');
      posts++;
      return route.abort('failed');
    });
    await page.goto('/suites/mining');
    await page.getByRole('button', { name: 'Install suite', exact: true }).click();
    await expect(page).toHaveURL(/\/suite-jobs\/job$/);
    await page.goto('/suite-installations');
    await page.getByRole('link', { name: /Install · Mine operations/ }).click();
    await expect(page.getByRole('progressbar')).toHaveAttribute('value', '3');
    await fits(page);
    expect(posts).toBe(1);
    expect(log.plans).toBe(1);
  });

  test('restore uses only the previous job from the current installation at ' + width, async ({ page }) => {
    const log = await fixtures(page, 'owner');
    await page.setViewportSize({ width, height: 900 });
    const previous = { ...job, revision: 1, action: 'install', state: 'setup_required' };
    await page.route('**/api/suite-context', route => route.fulfill({ json: {
      businesses: [], installations: [home], installEnabled: true,
      jobs: [previous, { ...previous, jobId: 'other', installationId: 'other' }, { ...previous, jobId: 'new', revision: 2 }],
    } }));
    await page.route('**/api/suite-installations/home', route => route.fulfill({ json: { ...home, state: 'active' } }));
    const requests: unknown[] = [];
    await page.route('**/api/suite-installations/home/change-plan', route => {
      requests.push(route.request().postDataJSON());
      return route.fulfill({ json: { ...plan, expiresAt: now() + 900, planId: 'restore', digest: 'digest' } });
    });
    await page.goto('/suite-installations/home?restore=other');
    await expect(page.getByText(/This selection is unavailable/)).toBeVisible();
    await page.goto('/suite-installations/home?history=1');
    await page.getByRole('link', { name: 'Preview restore' }).click();
    const action = page.getByRole('button', { name: 'Restore selection' });
    await expect(action).toBeDisabled();
    await page.getByRole('checkbox', { name: /Restore this earlier/ }).check();
    await expect(action).toBeEnabled();
    await fits(page);
    expect(requests).toEqual([{ action: 'rollback', revision: 2, restoreJobId: 'job' }]);
    expect(log.actions).toEqual([]);
  });
}
