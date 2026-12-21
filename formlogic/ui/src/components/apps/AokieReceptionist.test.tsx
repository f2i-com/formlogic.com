// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { App } from '../../types/app';
import { AokieReceptionist } from './AokieReceptionist';
import { menuInfo } from './foodMenu';

const api = vi.hoisted(() => ({
  getApps: vi.fn(), getAppForms: vi.fn(), getAppForm: vi.fn(), getAppResponses: vi.fn(),
  composeApps: vi.fn(), updateAppResponse: vi.fn(), runNativeContainerRequest: vi.fn(),
}));
vi.mock('../../lib/api', () => ({ api }));

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;
const container = document.createElement('div');
let root: Root;
const app = { id: 'cafe', name: 'Corner Café', slug: 'cafe' } as App;
const source = { id: 'phone', name: 'Cafe phone', slug: 'cafe-phone', canManage: true, settings: { aokieWorkspace: true } };
const forms = ['calls', 'appointments', 'hardware-events', 'receptionist-settings', 'orders'].map(key => ({
  formId: 'id-' + key, settings: { packFormId: key },
}));
const settings = (answers: Record<string, string>) => ({ data: { scope: 'all', responses: [{ id: 's1', answers }] } });
const dish = { id: 1, name: 'Soup', price_cents: 800, active: 1, is_demo: 0 };
const menu = (price_cents: number) => ({ data: { result: {
  status: 200, bodyBase64: btoa(JSON.stringify({ items: [{ ...dish, price_cents }] })),
} } });
const button = (name: string) => [...document.querySelectorAll('button')].find(el => el.textContent === name);
async function click(name: string) {
  await act(async () => button(name)!.click());
}
async function mount(count: number, pack = 'food-orders') {
  await act(async () => root.render(<MemoryRouter>
    <AokieReceptionist app={app} formCount={count} manifest={JSON.stringify({ id: pack })} />
  </MemoryRouter>));
}

async function review() {
  await mount(3);
  await click('Manage Aokie');
  await click('Review Aokie settings');
}

async function approveAccess() {
  await click('Set up Aokie');
  await act(async () => document.querySelector<HTMLInputElement>('[role=dialog] [type=checkbox]')!.click());
}

beforeEach(() => {
  document.body.append(container);
  root = createRoot(container);
  api.getApps.mockResolvedValue({ data: { apps: [source] } });
  api.getAppForms.mockResolvedValue({ data: { forms } });
  api.getAppForm.mockResolvedValue({ data: { form: { fields: [{ id: 'order_app_id' }, { id: 'order_items' }] } } });
  api.getAppResponses.mockResolvedValue(settings({ greeting: 'Welcome' }));
  api.runNativeContainerRequest.mockResolvedValue(menu(800));
});
afterEach(async () => {
  await act(async () => root.unmount());
  container.remove();
  vi.resetAllMocks();
});

describe('shared front desk state', () => {
  it('withdraws the review action if the app no longer has shared forms', async () => {
    await mount(3);
    expect(button('Review food orders')).toBeTruthy();
    await mount(1);
    expect(button('Review food orders')).toBeUndefined();
    expect(button('Set up Aokie')).toBeTruthy();
  });

  it('keeps a newer setup result when a slow overview request arrives last', async () => {
    let resolve!: (response: unknown) => void;
    api.getAppForms.mockReturnValueOnce(new Promise(done => { resolve = done; }));
    await mount(3);
    await click('Set up Aokie');
    await act(async () => { resolve({ data: { forms: [] } }); });
    expect(button('Manage Aokie')).toBeTruthy();
  });

  it('rechecks access if another app attached its calls after the initial review', async () => {
    api.getAppForms.mockResolvedValueOnce({ data: { forms: [] } })
      .mockResolvedValueOnce({ data: { forms } })
      .mockResolvedValueOnce({ data: { forms: [{ ...forms[0], formId: 'changed' }] } });
    await mount(0);
    await approveAccess();
    await click('Share calls, appointments and orders');
    expect(document.body.textContent).toContain('another source');
    expect(api.composeApps).not.toHaveBeenCalled();
  });

  it('rechecks permission after the user reviews sharing', async () => {
    api.getAppForms.mockImplementation(async id => ({ data: { forms: id === source.id ? forms : [] } }));
    await mount(0, 'fl-112-quarry-weighbridge-dockets');
    await approveAccess();
    api.getApps.mockResolvedValueOnce({ data: { apps: [{ ...source, canManage: false }] } });
    await click('Share calls and appointments');
    expect(document.body.textContent).toContain('Aokie access or forms changed');
    expect(api.composeApps).not.toHaveBeenCalled();
  });

  it('refuses a reviewed brief if the shared forms have since been removed', async () => {
    await review();
    api.getAppForms.mockImplementation(async id => ({ data: { forms: id === source.id ? forms : [] } }));
    await click('Save reviewed settings');
    expect(document.body.textContent).toContain('Aokie access or forms changed');
    expect(api.updateAppResponse).not.toHaveBeenCalled();
  });

  it('keeps another business’s order desk out of a booking workspace', async () => {
    api.getAppForms.mockImplementation(async id => ({ data: { forms: id === source.id ? forms : [] } }));
    api.getAppResponses.mockResolvedValue(settings({ order_app_id: 'other' }));
    await mount(0, 'dog-walking');
    await approveAccess();
    await click('Share calls and appointments');
    expect(document.body.textContent).toContain('another app');
    expect(api.composeApps).not.toHaveBeenCalled();
  });
});

describe('reviewed receptionist settings', () => {
  it('keeps checking the live price when hours change outside a copied menu', async () => {
    await review();
    await click('Use current menu');
    const field = document.querySelectorAll('textarea')[1];
    const set = Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype, 'value')!.set!;
    await act(async () => {
      set.call(field, 'Open Saturday\n' + field.value);
      field.dispatchEvent(new Event('input', { bubbles: true }));
    });
    api.runNativeContainerRequest.mockResolvedValue(menu(1000));
    await click('Save reviewed settings');
    expect(document.body.textContent).toContain('menu changed');
    expect(api.updateAppResponse).not.toHaveBeenCalled();
    await click('Remove copied menu');
    expect(field.value).toBe('Open Saturday');
  });

  it('rechecks a saved snapshot when enabling orders on an existing brief', async () => {
    api.getAppResponses.mockResolvedValue(settings({ business_info: menuInfo('', [dish]) }));
    api.runNativeContainerRequest.mockResolvedValue(menu(1200));
    await review();
    await click('Save reviewed settings');
    expect(document.body.textContent).toContain('menu changed');
    expect(api.updateAppResponse).not.toHaveBeenCalled();
  });

  it('shows an inactive route and requires a new review if its state changes', async () => {
    api.getAppResponses.mockResolvedValueOnce(settings({ active: 'no', call_route: 'realtime' }))
      .mockResolvedValue(settings({ active: 'yes', call_route: 'realtime' }));
    await review();
    expect(document.body.textContent).toContain('record is inactive');
    expect(document.body.textContent).toContain('existing call route');
    await click('Save reviewed settings');
    expect(document.body.textContent).toContain('settings changed');
    expect(api.updateAppResponse).not.toHaveBeenCalled();
  });
});
