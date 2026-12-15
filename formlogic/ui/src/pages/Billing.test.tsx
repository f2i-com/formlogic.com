// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { Billing } from './Billing';

const { getBillingStatus, loadPayPalSdk } = vi.hoisted(() => ({
  getBillingStatus: vi.fn(), loadPayPalSdk: vi.fn(),
}));
vi.mock('../lib/api', () => ({
  api: { getBillingStatus, getAiPreferences: async () => ({ data: { usage: { used: 5, limit: 20 } } }) },
  DEFAULT_PLATFORM_PLANS: { freeName: 'Free', freeDescription: 'Free workspace access' },
}));
vi.mock('../lib/paypalSdk', () => ({ loadPayPalSdk }));
vi.mock('../components/layout/Header', () => ({ Header: ({ title }: { title: string }) => <h1>{title}</h1> }));

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;
let root: Root;
let host: HTMLDivElement;

async function open() {
  await act(async () => root.render(<MemoryRouter><Billing /></MemoryRouter>));
}

describe('billing overview', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    host = document.createElement('div');
    root = createRoot(host);
  });
  afterEach(async () => {
    await act(async () => root.unmount());
  });

  it('shows existing credit and account links without checkout on a free site', async () => {
    getBillingStatus.mockResolvedValue({ data: { paypalEnabled: false, cloudUntil: '2027-02-10T12:00:00Z' } });
    await open();
    expect(host.textContent).toContain('Free access continues');
    expect(host.querySelector('a[href="/connect-ai"]')).toBeTruthy();
    expect(host.querySelector('a[href="/settings#profile"]')).toBeTruthy();
    expect(host.querySelector('#fl-paypal-buttons')).toBeNull();
    expect(loadPayPalSdk).not.toHaveBeenCalled();
  });

  it('exposes measured usage, leaves uncapped storage without a meter, and announces the selected total', async () => {
    getBillingStatus.mockResolvedValue({ data: {
      paypalEnabled: true, paypalClientId: null, currency: 'USD', pricePerMonthCents: 535, maxMonths: 2,
      plans: { freeName: 'Free', siteAiEnabled: true },
      usage: { enforced: true, plan: 'Free', forms: { used: 9, limit: 10 }, storage: { usedBytes: 2048, limitBytes: null } },
    } });
    await open();
    const meter = (label: string) => host.querySelector(`[role="meter"][aria-label="${label}"]`);
    expect(meter('Forms')?.getAttribute('aria-valuetext')).toBe('9 of 10');
    expect(meter('AI messages')?.getAttribute('aria-valuenow')).toBe('25');
    expect(meter('Storage')).toBeNull();
    expect(host.textContent).toContain('2 KB');
    const increase = host.querySelector<HTMLButtonElement>('button[aria-label="More 30-day periods"]')!;
    await act(async () => increase.click());
    expect(increase.disabled).toBe(true);
    expect(host.querySelector('[aria-live="polite"]')?.textContent).toContain('Total (60 days)$10.70');
    expect(host.textContent).toContain('Payments are unavailable');
    expect(loadPayPalSdk).not.toHaveBeenCalled();
  });

  it('shows a retryable error instead of displaying an assumed plan', async () => {
    getBillingStatus.mockResolvedValueOnce({ error: 'Offline' }).mockResolvedValueOnce({ data: { paypalEnabled: false } });
    await open();
    expect(host.querySelector('[role="alert"]')?.textContent).toContain("Couldn't load billing");
    expect(host.querySelector('#workspace-plan')).toBeNull();
    await act(async () => host.querySelector('button')!.click());
    expect(host.querySelector('#workspace-plan')?.textContent).toBe('Free workspace');
  });
});
