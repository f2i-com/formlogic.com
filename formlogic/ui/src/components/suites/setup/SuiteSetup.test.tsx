// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import SuiteSetup from '../../../pages/apps/SuiteSetup';
import { bumpSessionGeneration } from '../../../lib/sessionGeneration';
import { SuiteHome } from '../SuiteWorkspace';
import type { Description, Field, History } from './client';

const { post, home, workspace, account } = vi.hoisted(() => ({
  post: vi.fn(), home: vi.fn(), workspace: vi.fn(),
  account: { user: { id: 'owner', isDemo: false }, storageMode: 'api' },
}));
vi.mock('../../../lib/api', () => ({ api: { suiteSetup: post, suiteHome: home, workspace } }));
vi.mock('../../../stores/authStore', () => ({ useAuthStore: (select: (s: unknown) => unknown) => select(account) }));
vi.mock('../../../stores/formStore', () => ({ useFormStore: (select: (s: unknown) => unknown) => select(account) }));
vi.mock('../../../stores/appStore', () => ({ useAppStore: vi.fn() }));
vi.mock('../SuiteBuilder', () => ({ SuiteBuilder: () => null }));
vi.mock('../ReceptionistReadiness', () => ({ ReceptionistReadiness: () => null }));
vi.mock('../../apps/WorkspaceConnections', () => ({ Wizard: () => <span>Standard wizard</span> }));

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;
const suite = 'suite';
const back = '/suite-installations/suite?view=review';
const expires = Math.floor(Date.now() / 1000) + 3600;
const id = 'a'.repeat(32);
const grant: History = { id, label: 'Shift to Sam', expires, status: 'granted', canSend: true, canRevoke: true };
const sent = { ...grant, status: 'sent', canSend: false, link: '/suite-handoffs/' + id };
const common: Description = {
  route: 'C036', kind: 'review', purpose: 'Allocate cleaning time', site: 'Test site', finance: true,
  sourceApp: 'Cleaning', destinationApp: 'Job costing', fields: ['duration_min'],
  sources: [{ id: 'src', label: 'Approved visit' }], targets: [{ id: 'dst', label: 'Hours entry' }],
  reviewers: [{ id: 'member', label: 'Sam Reviewer' }], history: [],
};
const authority: Description = { ...common, route: 'C260', kind: 'authority', purpose: 'Print proof',
  finance: false, targets: [], reviewers: [], fields: [] };
const lookup: Description = { ...common, route: 'C442', kind: 'lookup', purpose: 'Read role',
  finance: false, fields: ['role_ref', 'skill_ref'] };
const form = (fields: Field[]) => ({ revision: 'revision', summary: ['Selected record'], fields });
const approval = { confirm: 'private-token', fields: { duration_min: 45 }, summary: ['Matched record'] };
const typed: Field[] = [
  { key: 'approved_minutes', label: 'Approved minutes', type: 'integer', min: 1, max: 1440 },
  { key: 'approved_at', label: 'Approved at', type: 'instant' },
  { key: 'waiting_excluded', label: 'Exclude waiting', type: 'check' },
];
const container = document.createElement('div');
let root: Root;
function get<T extends HTMLElement = HTMLButtonElement>(name: string) {
  return container.querySelector<T>('[data-testid="' + name + '"]')!;
}
function reply(...values: unknown[]) {
  for (const data of values) post.mockResolvedValueOnce({ data });
}
async function open(info = common) {
  reply(info);
  await act(async () => root.render(<MemoryRouter>
    <SuiteSetup suite={suite} back={back} route={info.route}/>
  </MemoryRouter>));
}
async function click(name: string) {
  expect(get(name), name).toBeTruthy();
  await act(async () => get(name).click());
}
async function fill(name: string, value: string) {
  const input = get<HTMLInputElement | HTMLSelectElement>(name);
  expect(input, name).toBeTruthy();
  const select = input.tagName === 'SELECT';
  const proto = select ? HTMLSelectElement.prototype : HTMLInputElement.prototype;
  await act(async () => {
    Object.getOwnPropertyDescriptor(proto, 'value')!.set!.call(input, value);
    input.dispatchEvent(new Event(select ? 'change' : 'input', { bubbles: true }));
  });
}
async function pick(info: Description, fields: Field[] = []) {
  reply(form(fields));
  await fill('setup-source', 'src');
  if (info.kind !== 'authority') {
    await fill('setup-target', 'dst');
    await fill('setup-reviewer', 'member');
  }
  await click('setup-form');
  expect(get('setup-site')).toBeTruthy();
}
async function attest(finance = false) {
  await fill('setup-evidence', 'DOC-01');
  if (finance) {
    await fill('setup-period', '2026-12-31');
    await click('setup-open-period');
    await click('setup-no-duplicate');
  }
  await click('setup-site');
  await click('setup-confirm-evidence');
}
beforeEach(() => {
  post.mockReset();
  home.mockReset();
  workspace.mockReset();
  account.user.isDemo = false;
  account.storageMode = 'api';
  document.body.append(container);
  root = createRoot(container);
});
afterEach(() => {
  act(() => root.unmount());
  container.remove();
});

describe('owner setup', () => {
  it('separates preview, approval, delivery and revocation for an independently checked finance record', async () => {
    await open();
    expect(post).toHaveBeenCalledWith(suite, { route: 'C036', operation: 'describe' });
    expect(get('setup-form').disabled).toBe(true);
    await pick(common, typed);
    expect(post).toHaveBeenLastCalledWith(suite, { route: 'C036', operation: 'form', source: 'src', target: 'dst' });
    expect(get('setup-preview').disabled).toBe(true);
    await fill('setup-answer-approved_minutes', '45');
    await fill('setup-answer-approved_at', '2026-10-01T12:30:45');
    await click('setup-answer-waiting_excluded');
    await attest(true);
    reply(approval, grant, sent, { ...grant, status: 'revoked', canSend: false, canRevoke: false });
    await click('setup-preview');
    const preview = post.mock.calls[2][1];
    expect(preview).toEqual({
      route: 'C036', operation: 'preview', source: 'src', target: 'dst', reviewer: 'member',
      answers: { approved_minutes: 45, approved_at: '2026-10-01T12:30:45Z', waiting_excluded: true },
      evidence: 'DOC-01', period: '2026-12-31', revision: 'revision', expires: expect.any(Number),
      confirmSite: true, confirmEvidence: true, confirmNoDuplicate: true, confirmOpenPeriod: true,
    });
    expect(container.textContent).not.toContain('private-token');
    expect(get('setup-grant').disabled).toBe(true);
    await click('setup-approve');
    await act(async () => { get('setup-grant').click(); get('setup-grant').click(); });
    expect(post).toHaveBeenCalledTimes(4);
    expect(post).toHaveBeenLastCalledWith(suite, { ...preview, operation: 'grant', confirm: 'private-token', manual: true });
    expect(get('setup-link')).toBeNull();
    await click('setup-send');
    expect(post).toHaveBeenLastCalledWith(suite, { operation: 'send', id, route: common.route, manual: true });
    expect(get<HTMLInputElement>('setup-link').value).toBe(window.location.origin + sent.link);
    await click('setup-revoke');
    expect(post).toHaveBeenCalledTimes(5);
    await click('setup-confirm-revoke');
    expect(post).toHaveBeenLastCalledWith(suite, { operation: 'revoke', id, route: common.route, manual: true });
    expect(get('setup-link')).toBeNull();
    expect(container.textContent).toContain('Revoked');
  });

  it('records source authority only and returns to the standard wizard', async () => {
    await open(authority);
    expect(get('setup-reviewer')).toBeNull();
    expect(get('setup-target')).toBeNull();
    await pick(authority, [{ type: 'text', key: 'proof_ref', label: 'Proof code' }]);
    expect(get<HTMLSelectElement>('setup-expiry').value).toBe('2880');
    await fill('setup-answer-proof_ref', 'PROOF-01');
    await attest();
    reply({ ...approval, fields: {} }, { ...sent, status: 'active', link: '/suite-installations/suite' });
    await click('setup-preview');
    const request = post.mock.calls[2][1];
    expect(request.reviewer).toBeUndefined();
    expect(request.target).toBeUndefined();
    expect(request.period).toBeUndefined();
    await click('setup-approve');
    await click('setup-grant');
    expect(get('setup-link').getAttribute('href')).toBe(back);
    expect(get('setup-send')).toBeNull();
  });

  it('clears old approval after editing, keeps lookup read only and never sends it', async () => {
    await open(lookup);
    await pick(lookup, [{ key: 'role', label: 'Verified role', type: 'select', options: [{ id: 'role', label: 'Welder' }] }]);
    await fill('setup-answer-role', 'role');
    await attest();
    const fields = { role_ref: 'role-alias', skill_ref: 'skill-alias' };
    reply({ ...approval, fields }, { ...approval, fields, confirm: 'new' }, sent);
    await click('setup-preview');
    await click('setup-approve');
    const edit = [...container.querySelectorAll('button')].find(el => el.textContent === 'Edit evidence')!;
    await act(async () => edit.click());
    expect(get('setup-grant')).toBeNull();
    expect(get('setup-preview').disabled).toBe(true);
    await attest();
    await click('setup-preview');
    expect(get('setup-grant').disabled).toBe(true);
    await click('setup-approve');
    await click('setup-grant');
    expect(post.mock.calls.at(-1)![1].confirm).toBe('new');
    expect(get('setup-link')).toBeTruthy();
    expect(get('setup-send')).toBeNull();
  });

  it('blocks a stale or overbroad preview and masks internal errors', async () => {
    await open();
    await pick(common);
    await attest(true);
    reply({ ...approval, fields: { ...approval.fields, private: 'sensitive details' } });
    await click('setup-preview');
    expect(get('setup-grant')).toBeNull();
    expect(container.textContent).not.toContain('sensitive details');
    post.mockResolvedValueOnce({ status: 409, code: 'mapping_changed', error: 'private API error' });
    await attest(true);
    await click('setup-preview');
    expect(container.textContent).toContain('records, permissions or time limit changed');
    expect(container.textContent).not.toContain('private API error');
  });

  it('requires a new status check after a lost grant response', async () => {
    await open();
    await pick(common);
    await attest(true);
    reply(approval);
    post.mockRejectedValueOnce(new Error('sensitive data'));
    await click('setup-preview');
    await click('setup-approve');
    await click('setup-grant');
    expect(post).toHaveBeenCalledTimes(4);
    expect(get('setup-grant')).toBeNull();
    expect(container.textContent).toContain('Check the history');
    expect(container.textContent).not.toContain('sensitive data');
  });

  it('permits revocation from history even if no reviewer is eligible and suppresses unsafe links', async () => {
    await open({ ...common, reviewers: [], history: [{ ...sent, link: 'https://example.invalid/' + id }] });
    expect(get('setup-form').disabled).toBe(true);
    expect(get('setup-link')).toBeNull();
    expect(get('setup-revoke')).toBeTruthy();
    expect(container.textContent).toContain('No eligible members');
  });

  it('removes private answers and stale grants when the account changes', async () => {
    await open();
    await pick(common);
    await attest(true);
    post.mockResolvedValueOnce({ status: 403, error: 'private' });
    await act(async () => bumpSessionGeneration());
    expect(get('setup-evidence')).toBeNull();
    expect(container.textContent).toContain('suite owner account');
  });

  it.each(['demo', 'local'])('blocks %s without fetching setup', async mode => {
    account.user.isDemo = mode === 'demo';
    if (mode === 'local') account.storageMode = mode;
    await open();
    expect(post).not.toHaveBeenCalled();
  });
});

describe('suite entry', () => {
  const route = { id: 'C026', ready: true, setupEnabled: true, state: 'draft', requires: 'time.site', sourceId: 'a', destinationId: 'b',
    source: 'FL-013', destination: 'FL-234', purpose: 'Draft time', policies: ['private'], fields: ['work_date'] };
  const base = { state: 'active', installationId: suite, name: 'Mine', apps: [], connections: [route] };
  async function mount(path: string, value: object) {
    home.mockResolvedValueOnce({ data: value });
    await act(async () => root.render(<MemoryRouter initialEntries={[path]}><SuiteHome id={suite}/></MemoryRouter>));
  }
  it('opens a ready private handoff from connection review', async () => {
    await mount(back, base);
    reply({ ...common, route: 'C026', finance: false });
    await click('suite-setup-C026');
    expect(post).toHaveBeenCalledWith(suite, { route: 'C026', operation: 'describe' });
    expect(get('setup-source')).toBeTruthy();
  });
  it('keeps the ordinary wizard beside the five approval types', async () => {
    const ids = ['C075', 'C176', 'C253', 'C260', 'C281'];
    await mount(back, { ...base, connections: ids.map(id => ({ ...route, id, requires: 'confirmedRelease', recipe: id,
      workflow: 'review', reviewOnly: true })) });
    expect(ids.every(id => !!get('suite-setup-' + id))).toBe(true);
    workspace.mockResolvedValueOnce({ data: { enabled: true } });
    const normal = [...container.querySelectorAll('button')].find(el => el.textContent === 'Review a new mapping')!;
    await act(async () => normal.click());
    expect(container.textContent).toContain('Standard wizard');
  });
  it('offers only withdrawal for stale authority grants', async () => {
    reply({ ...authority, history: [{ ...sent, link: '/suite-installations/suite' }] });
    await mount('?setup=C260', { ...base, connections: [{ ...route, id: 'C260', requires: 'confirmedRelease',
      state: 'blocked', reason: 'mapping_changed' }] });
    expect(get('setup-form')).toBeNull();
    expect(get('setup-link')).toBeNull();
    await click('setup-revoke');
    reply({ ...sent, status: 'revoked', canRevoke: false });
    await click('setup-confirm-revoke');
    expect(post).toHaveBeenLastCalledWith(suite, { operation: 'revoke', manual: true, id, route: 'C260' });
  });
  it('denies a disabled setup URL before sending any request', async () => {
    await mount('?setup=C026', { ...base, connections: [{ ...route, ready: false }] });
    expect(container.textContent).toContain('setup is unavailable');
    expect(post).not.toHaveBeenCalled();
  });
});
