// Browser-only sample workspace for the documentation screenshots.
import { readFile } from 'node:fs/promises';

export const user = { id: 'studio-preview', name: 'Alex Morgan', email: 'alex@example.test', mfaEnabled: true };
export const now = Date.parse('2026-12-15T16:30:00Z');
const ago = days => new Date(now - days * 86400000).toISOString();
const options = labels => labels.map((label, i) => ({ id: 'choice-' + i, label, value: label }));
const services = ['Brand identity', 'Website design', 'Print design', 'Illustration'];
const schedules = ['This month', 'Next month', 'Flexible'];
const questions = [
  { id: 'service', type: 'multiple_choice', label: 'Project type', description: 'What would you like us to design?', properties: { options: options(services) } },
  { id: 'name', type: 'short_text', label: 'Your name' },
  { id: 'business', type: 'short_text', label: 'Business' },
  { id: 'schedule', type: 'dropdown', label: 'Timing', description: 'When would you like to start?', properties: { options: options(schedules) } },
  { id: 'email', type: 'email', label: 'Email address' },
  { id: 'website', type: 'url', label: 'Current website', required: false },
  { id: 'brief', type: 'long_text', label: 'Project brief', description: 'Tell us about your goals and audience.' },
  { id: 'thanks', type: 'thank_you', label: 'Thanks for getting in touch!', description: 'Our studio will reply within two working days.', required: false },
].map((question, order) => ({ required: true, order, properties: {}, ...question }));

// Daily submissions, newest day first. Home, Analytics and Responses all use the same records.
const counts = [
  [4, 5, 2, 3, 6, 2, 4, 1, 3, 2, 4, 1, 2, 3, 1, 0, 1, 2, 0, 1, 1],
  [2, 0, 1, 3, 1, 2, 1, 0, 2, 1, 3, 0, 1, 2, 1, 1, 0, 1, 2],
  [1, 3, 2, 1, 4, 1, 2, 3, 0, 2, 1, 1, 3, 1, 2, 1],
];
export const forms = [
  ['Customer enquiries', 'Tell us a little about your project so we can suggest the right next step.', questions],
  ['Project feedback', 'Keep feedback connected to the work.', [
    questions[1], { id: 'rating', type: 'rating', label: 'How did we do?', properties: { maxStars: 5 } },
    { id: 'notes', type: 'long_text', label: 'Comments' }, questions[7],
  ]],
  ['Consultation bookings', 'Arrange a time to talk through your next project.', [
    questions[1], questions[4], { id: 'day', type: 'date', label: 'Preferred day' },
    { id: 'time', type: 'time', label: 'Preferred time' }, questions[7],
  ]],
].map(([title, description, fields], i) => ({
  id: 'studio-form-' + i, title, description, responseCount: counts[i].reduce((a, b) => a + b), status: 'published',
  fields: fields.map((field, order) => ({ properties: {}, ...field, order })),
  settings: { showNigoDashboard: true, showProgressBar: true, presentationMode: 'both', defaultPresentationMode: 'focused', allowBackNavigation: true, submitButtonText: 'Send enquiry' },
  theme: { primaryColor: '#5946cf', backgroundColor: '#f5f6fe', textColor: '#18233a', cardColor: '#ffffff', fontFamily: 'DM Sans', borderRadius: 'large', surfaceStyle: 'card', backgroundPattern: 'gradient' },
  createdAt: ago(35), updatedAt: ago(i + 2),
}));

const names = ['Maya Chen', 'Leo Brooks', 'Sofia Patel', 'Noah Reed', 'Priya Shah', 'Theo Park', 'Ella Foster', 'Luca Cruz', 'Ava Ellis', 'Owen Lin', 'Iris Dean', 'Liam Adler', 'Emma Wood', 'Sam Ali', 'Nina Hart', 'Jules Page'];
const businesses = ['Juniper Studio', 'Harbour Press', 'Field & Finch', 'Northline', 'Terra Ceramics', 'Fern Books', 'Cedar & Co.', 'Salt Workshop', 'Brightwell', 'Pine Coffee', 'Arc Gallery', 'Loft Gardens', 'Opal Arts', 'River Bakery', 'Hill & Vale', 'Dune Design'];
const briefs = ['A visual identity for our new studio.', 'A website for our spring collection.', 'A small printed catalogue.', 'Illustrations for our launch.'];
const activity = {};
const records = {};
forms.forEach((form, index) => {
  const rows = [];
  counts[index].forEach((count, day) => {
    for (let n = 0; n < count; n++) {
      const i = rows.length;
      const service = [1, 0, 2, 1, 3, 0, 1, 0, 2, 0][i % 10];
      const name = names[i % names.length];
      const email = name.split(' ')[0].toLowerCase() + '@example.test';
      const answers = index === 0 ? {
        name, email, service: services[service], business: businesses[i % businesses.length],
        schedule: schedules[[1, 0, 2, 0, 1, 0][i % 6]], brief: briefs[service],
      } : index === 1 ? { name, rating: 5 - i % 2 } : { name, email, day: ago(-7).slice(0, 10), time: '14:00' };
      rows.push({
        id: 'c' + String(7400000 - i), formId: form.id, answers, status: ['submitted', 'reviewed', 'approved', 'submitted', 'reviewed', 'approved'][i % 6],
        submittedAt: ago(day + (12 + index * 64 + n * 79 + i % 8 * 7) / 1440),
        metadata: { completionTime: (67 + (i * 29) % 88) * 1000 },
      });
    }
  });
  records[form.id] = rows;
  const totalStarts = rows.length + 8;
  activity[form.id] = {
    totalViews: rows.length * 2 + 30, totalStarts, totalResponses: rows.length, lastResponseAt: rows[0].submittedAt,
    completionRate: rows.length * 100 / totalStarts,
    averageCompletionTime: rows.reduce((sum, row) => sum + row.metadata.completionTime, 0) / rows.length,
    responsesByDate: counts[index].map((count, day) => ({ date: ago(day).slice(0, 10), count })).reverse(),
  };
});

// Two apps made of forms and one hosted app with a backend of its own, as the apps list tells them apart.
const apps = [
  ['Client portal', 'client-portal', '#6366f1', { appKind: 'client' }, [0, 1]],
  ['Studio bookings', 'studio-bookings', '#0d9488', { appKind: 'public' }, [2]],
  ['Pottery classes', 'pottery-classes', '#b4532a', { softnApp: true }, []],
].map(([name, slug, primaryColor, settings, attached], i) => ({
  id: `studio-app-${i}`, name, slug, ownerId: user.id,
  role: 'owner', isOwner: true, status: 'published', formCount: attached.length,
  theme: { primaryColor }, settings, navConfig: [], attached,
  createdAt: ago(30), updatedAt: ago(i),
}));
// What GET /api/apps/summary adds to each row: who can use the app and what it holds.
const formsApp = (members) => ({ softn: false, installed: false, version: null, access: null, backend: false, tables: null, bytes: null, domain: null, members });
const summaries = {
  'studio-app-0': formsApp(6),
  'studio-app-1': formsApp(2),
  'studio-app-2': { softn: true, installed: true, version: 3, access: 'application', backend: true, tables: 2, bytes: 28672, domain: null, members: 0 },
};

const flow = {
  id: 'enquiry-routing', slug: 'enquiry-routing', name: 'Route new enquiries', ownerUserId: user.id, appId: null,
  description: 'Prepare a reply based on the requested start date.', enabled: true, engine: 'f2i', version: 1,
  createdAt: ago(14), updatedAt: ago(1), nodeCapabilities: [],
  flowJson: {
    nodes: [
      { id: 'trigger', type: 'input', position: { x: 0, y: 220 }, data: { inputs: [{ name: 'answers', example: records[forms[0].id][0].answers }] } },
      { id: 'timeline', type: 'condition', position: { x: 280, y: 220 }, data: { expr: "inputs.answers.schedule == 'This month'" } },
      { id: 'priority', type: 'template', position: { x: 570, y: 20 }, data: { template: 'Book a call with {{inputs.answers.name}}' } },
      { id: 'standard', type: 'template', position: { x: 570, y: 420 }, data: { template: 'Send a brief to {{inputs.answers.name}}' } },
      { id: 'out', type: 'output', position: { x: 850, y: 220 }, data: {} },
    ],
    edges: [
      { source: 'trigger', target: 'timeline' },
      { source: 'timeline', sourceHandle: 'true', target: 'priority' },
      { source: 'timeline', sourceHandle: 'false', target: 'standard' },
      { source: 'priority', target: 'out' },
      { source: 'standard', target: 'out' },
    ],
  },
};

const binding = {
  id: 'studio-enquiry', flowDefinitionId: flow.id, flow: flow.slug, appId: null, formId: forms[0].id,
  event: 'form.submitted', mode: 'async', enabled: true, inputMap: { answers: '$event.answers' },
};

const catalog = JSON.parse(await readFile(new URL('../../src/data/starter-catalog.json', import.meta.url), 'utf8'));
const first = ['event-management', 'customer-service', 'hr-people', 'brewdesk-cafe-ops', 'fitstudio-coaching', 'plumbing-field-service'];
const packs = [...first.map(slug => catalog.find(pack => pack.slug === slug)), ...catalog.filter(pack => !first.includes(pack.slug))];

export function fixture(url) {
  const path = url.pathname.slice('/api'.length);
  if (path === '/health') return { status: 'ok', plans: { paymentsEnabled: false, siteAiEnabled: false } };
  if (path === '/ai/preferences') return { aiSource: 'desktop', desktopProviderId: null };
  if (path === '/ai/status') return { available: false, message: 'No provider connected.' };
  if (path === '/auth/me') return { user };
  if (path === '/notices') return { notices: [], maintenance: false };
  if (path === '/forms') return { forms, count: forms.length };
  if (path === '/apps') return { apps, count: apps.length };
  if (path === '/apps/summary') return { apps: summaries };
  if (path === '/dashboard/activity') return { activity };
  if (path === '/apps/form-usage') return { apps: apps.map(app => ({
    appId: app.id, forms: app.attached.map(index => ({ formId: forms[index].id })),
  })) };
  if (path === '/flows') return { flows: [flow], scope: 'all', bindings: [binding] };
  if (path === '/flows/' + flow.id + '/bindings' || path === '/forms/' + forms[0].id + '/flow-bindings') return { bindings: [binding] };
  if (path === '/packs/catalog') {
    const limit = Number(url.searchParams.get('limit')) || 12;
    return { packs: packs.slice(0, limit), total: packs.length, totalPages: Math.ceil(packs.length / limit) };
  }
  if (path === '/packs/catalog/facets') return { categories: [], tags: [...new Set(packs.flatMap(p => p.tags))].map(name => ({ name, count: packs.filter(p => p.tags.includes(name)).length })) };
  const form = forms.find(f => path.split('/').includes(f.id));
  if (form) {
    if (path.endsWith('/analytics')) return { analytics: activity[form.id] };
    if (path.endsWith('/responses')) return { responses: records[form.id].slice(0, Number(url.searchParams.get('limit')) || undefined), count: form.responseCount };
    if (path.endsWith('/' + form.id)) return { form };
  }
  return { bindings: [], contexts: [], connections: [], definitions: [], runs: [], total: 0, installations: [], providers: [] };
}
