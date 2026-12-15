// Browser captures for the repository and website. Use a locally served build
// with the demo catalogue provisioned. Database panels use browser-only fixtures.
import { chromium, expect } from '@playwright/test';
import assert from 'node:assert/strict';
import { copyFile, mkdir, readFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';

const origin = new URL(process.env.E2E_BASE_URL || 'http://127.0.0.1:5192').origin;
assert(['localhost', '127.0.0.1'].includes(new URL(origin).hostname), 'Use the local preview.');
const docs = new URL('../../../docs/images/', import.meta.url);
const site = new URL('../public/images/docs/', import.meta.url);
await Promise.all([docs, site].map(directory => mkdir(directory, { recursive: true })));
const browser = await chromium.launch();
const errors = [];

async function openPage() {
  const context = await browser.newContext({
    baseURL: origin, viewport: { width: 1440, height: 900 }, deviceScaleFactor: 2,
    colorScheme: 'dark', reducedMotion: 'reduce', serviceWorkers: 'block',
  });
  await context.route(/^https?:/, route => new URL(route.request().url()).origin === origin
    ? route.continue() : route.abort());
  const page = await context.newPage();
  page.on('pageerror', error => errors.push(error.message));
  return page;
}

async function capture(page, name) {
  await page.mouse.move(2, 2);
  await page.evaluate(() => document.fonts.ready);
  await expect(page.locator('body')).not.toContainText(/Something went wrong|Couldn't load this widget/);
  const path = fileURLToPath(new URL(name, docs));
  const png = name.endsWith('.png');
  await page.screenshot({ path, animations: 'disabled', ...(png ? {} : { type: 'jpeg', quality: 88 }) });
  if (!png) await copyFile(new URL(name, docs), new URL(name, site));
  console.log('Captured ' + name);
}

async function publicExamples() {
  const landing = await openPage();
  await landing.goto('/#portable-apps');
  const live = landing.frameLocator('#portable-apps iframe');
  await expect(live.getByText('Wheel Throwing Intro', { exact: true })).toBeVisible({ timeout: 30000 });
  await landing.locator('#portable-apps').evaluate(el => el.scrollIntoView({ block: 'start', behavior: 'instant' }));
  await capture(landing, 'pottery-live-home.jpg');
  await landing.context().close();

  const marketplace = await openPage();
  await marketplace.goto('/packs/property-maintenance-softn');
  const sandbox = marketplace.getByRole('region', { name: 'Interactive live sandbox' });
  await sandbox.getByRole('button', { name: 'Launch Live Sandbox' }).click();
  await expect(sandbox.frameLocator('iframe').getByText('Maintenance Triage', { exact: true })).toBeVisible({ timeout: 45000 });
  // The application shell renders before its SQLite-backed order totals.
  await expect(sandbox.frameLocator('iframe').locator('body')).toContainText(/5\/5 On-SLA/, { timeout: 30000 });
  await sandbox.evaluate(el => window.scrollBy({ top: el.getBoundingClientRect().top - 96, behavior: 'instant' }));
  await capture(marketplace, 'marketplace-sandbox.jpg');
  await marketplace.context().close();

  const runtime = await openPage();
  await runtime.goto('/demo');
  await runtime.waitForURL('**/dashboard**');
  const list = await (await runtime.request.get('/api/demo/apps')).json();
  const app = list.apps.find(item => item.catalogSlug === 'grillstack-burger-ops');
  assert(app, 'Provision the local demo packs first.');
  await runtime.goto('/app/' + app.slug);
  await expect(runtime.locator('svg.recharts-surface .recharts-bar-rectangle').first()).toBeVisible({ timeout: 30000 });
  const notice = runtime.getByRole('button', { name: 'Got it', exact: true });
  if (await notice.isVisible()) await notice.click();
  await runtime.mouse.move(2, 2);
  await runtime.waitForTimeout(1200); // let the chart transitions finish
  await capture(runtime, 'app-runtime.png');
  await runtime.context().close();
}

// Only the two management screens use fixtures. Each API response stays in this
// browser context. No account, projects or database records are written.
async function databaseExamples() {
  const p = await openPage();
  const app = { id: 'studio', ownerId: 'review', name: 'Studio CRM', slug: 'studio-crm', status: 'draft', formCount: 2,
    settings: { landingPage: 'dashboard' }, navConfig: [], theme: { primaryColor: '#7155d3' },
    createdAt: '2026-10-01T15:00:00Z', updatedAt: '2026-11-01T15:00:00Z' };
  const web = { ...app, id: 'maintenance', slug: 'property-maintenance', name: 'Property Maintenance', formCount: 0, settings: { softnApp: true } };
  const user = { id: 'review', name: 'Jordan Brooks', email: 'jordan@example.test' };
  const tables = ['business_settings', 'inspections', 'maintenance_requests', 'properties', 'team_members', 'tenants', 'work_orders']
    .map((name, i) => ({ name, columns: 2, rows: [1, 8, 14, 6, 4, 19, 12][i] }));
  const forms = ['Customers', 'Orders'].map((title, i) => ({
    id: title.toLowerCase(), title, status: 'draft', settings: {}, theme: {}, responseCount: i ? 18 : 12,
    fields: (i ? ['Order number', 'Customer', 'Total'] : ['Customer name', 'Contact email']).map((label, order) => ({
      id: 'f'+order, label, type: order === 1 && !i ? 'email' : 'short_text', order, required: true, properties: {},
    })),
    createdAt: app.createdAt, updatedAt: app.updatedAt,
  }));
  const attached = forms.map((form, i) => ({ id: 'ref' + i, formId: form.id, displayName: form.title, appId: app.id, settings: {}, isVisible: true, sortOrder: i, form }));
  const database = {
    appId: app.id, appName: app.name, databaseAppId: app.id, unifiedSqlite: true, hasDatabase: true, softnApp: false,
    linkedForms: forms.map(f => ({ id: f.id, title: f.title, table: f.id, status: 'draft', managedByForm: true })),
    tables: forms.map(f => ({ name: f.id, columns: ['id', 'created_at', ...f.fields.map(field => field.id)].map(name => ({ name, type: 'TEXT' })), rows: f.responseCount })),
    appForms: [], eligibleTargets: [], connectedApps: [], sharedDatabaseAppId: null, linkedSoftnApp: null,
  };
  const project = JSON.parse(await readFile(new URL('../../backend/resources/native-app-starter.json', import.meta.url), 'utf8'));
  project.version = 1;
  await p.route('**/api/**', async route => {
    const url = new URL(route.request().url());
    if (url.origin !== origin || route.request().method() !== 'GET') return route.abort();
    const path = url.pathname.slice(4);
    const data = {
      status: 'ok', available: true, user, apps: [app, web], app: path.startsWith('/apps/maintenance') ? web : app, count: forms.length,
      form: forms.find(f => path === '/forms/' + f.id), forms: path === '/apps/studio/studio-bundle' || path === '/apps/studio/forms' ? attached : forms, project,
      flows: [], roles: [], versions: [], domains: [], users: [], invitations: [], groups: [], notices: [], permissions: [], packs: [], items: [],
    };
    if (path === '/apps/studio/database') return route.fulfill({ json: database });
    if (path === '/apps/maintenance/native/database-link') return route.fulfill({ json: {
      appId: web.id, databaseAppId: web.id, sharedDatabaseAppId: null, connectedApps: [], eligibleTargets: [], linkedForms: [],
    } });
    if (path === '/apps/maintenance/native/records') return route.fulfill({ json: {
      tables: tables.map(t => t.name), summary: { tables, bytes: 102400, hiddenTables: 0 }, table: 'business_settings',
      columns: ['id', 'name'], matching: 1, limit: 25, installed: true, backend: true, offset: 0,
      rows: [{ id: 1, name: 'Greenridge Property Care' }], total: 1, primaryKey: ['id'],
    } });
    return route.fulfill({ json: data });
  });

  await p.setViewportSize({ width: 1440, height: 993 });
  await p.goto('/apps/studio/studio/data');
  await expect(p.getByText('Contact email', { exact: true }).first()).toBeVisible();
  await expect(p.getByText('SQLite Active (2 tables)')).toBeVisible();
  await capture(p, 'unified-sqlite-db.jpg');

  await p.setViewportSize({ width: 1440, height: 960 });
  await p.goto('/apps/maintenance/web/data?tool=admin');
  await expect(p.getByRole('checkbox', { checked: true })).toHaveCount(7);
  await expect(p.getByRole('button', { name: 'Build Admin Panel (7)' })).toBeVisible();
  await expect(p.locator('body')).not.toContainText('This server needs the app runtime');
  await capture(p, 'admin-crud-builder.jpg');
  await p.context().close();
}

try {
  await databaseExamples();
  await publicExamples();
  assert.deepEqual(errors, []);
} finally {
  await browser.close();
}
