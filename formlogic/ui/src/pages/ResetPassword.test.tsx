// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const { resetPassword, requestPasswordReset, publicConfig } = vi.hoisted(() => ({
  resetPassword: vi.fn(), requestPasswordReset: vi.fn(), publicConfig: vi.fn(),
}));
vi.mock('../lib/api', () => ({ api: { resetPassword, requestPasswordReset } }));
vi.mock('../hooks/usePublicConfig', () => ({ usePublicConfig: publicConfig }));

import { ResetPassword } from './ResetPassword';
import { ForgotPassword } from './ForgotPassword';

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;
let root: Root;
let host: HTMLDivElement;

const type = (input: HTMLInputElement, value: string) => {
  Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value')!.set!.call(input, value);
  input.dispatchEvent(new Event('input', { bubbles: true }));
};

const reset = async () => {
  await act(async () => root.render(
    <MemoryRouter initialEntries={['/reset-password?token=abc']}><ResetPassword /></MemoryRouter>
  ));
  await act(async () => {
    for (const input of host.querySelectorAll<HTMLInputElement>('input')) type(input, 'a-strong-password-123');
  });
  await act(async () => { host.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })); });
};

describe('password recovery', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    vi.useFakeTimers({ shouldAdvanceTime: true });
    host = document.createElement('div');
    document.body.append(host);
    root = createRoot(host);
  });
  afterEach(async () => {
    await act(async () => root.unmount());
    host.remove();
    vi.useRealTimers();
  });

  it('offers support instead of a reset request when email is unavailable', async () => {
    publicConfig.mockReturnValue({ emailConfigured: false, supportEmail: 'support@example.test' });
    await act(async () => root.render(<MemoryRouter><ForgotPassword /></MemoryRouter>));
    expect(host.querySelector('form')).toBeNull();
    expect(host.querySelector('a[href^="mailto:support@example.test"]')).toBeTruthy();
    expect(host.querySelector('a[href="/login"]')).toBeTruthy();
  });

  it('distinguishes a failed request from confirmation and keeps the address for correction', async () => {
    publicConfig.mockReturnValue({ emailConfigured: true });
    requestPasswordReset.mockResolvedValueOnce({ error: 'Try again later' }).mockResolvedValueOnce({ data: {} });
    await act(async () => root.render(<MemoryRouter><ForgotPassword /></MemoryRouter>));
    const email = () => host.querySelector<HTMLInputElement>('input[type="email"]')!;
    const submit = async () => act(async () => host.querySelector<HTMLButtonElement>('button[type="submit"]')!.click());
    await act(async () => type(email(), 'review@example.test'));
    await submit();
    expect(host.querySelector('[role="alert"]')?.textContent).toBe('Try again later');
    expect(host.querySelector('h1')?.textContent).toBe('Forgot password?');
    await submit();
    expect(host.querySelector('h1')?.textContent).toBe('Check your email');
    expect(host.querySelector('[role="status"]')?.textContent).toContain('If an account exists');
    await act(async () => host.querySelector<HTMLButtonElement>('button')!.click());
    expect(email().value).toBe('review@example.test');
    expect(document.activeElement).toBe(email());
    expect(requestPasswordReset).toHaveBeenCalledTimes(2);
  });

  it('offers another link when the token is missing', async () => {
    await act(async () => root.render(<MemoryRouter><ResetPassword /></MemoryRouter>));
    expect(host.querySelector('form')).toBeNull();
    expect(host.querySelector('a[href="/forgot-password"]')?.textContent).toBe('Request a new link');
  });

  it('focuses a mismatched confirmation without sending the reset', async () => {
    await act(async () => root.render(<MemoryRouter initialEntries={['/reset-password?token=abc']}><ResetPassword /></MemoryRouter>));
    const [password, confirm] = host.querySelectorAll<HTMLInputElement>('input');
    await act(async () => { type(password, 'a-strong-password-123'); type(confirm, 'not-matching'); });
    await act(async () => host.querySelector<HTMLButtonElement>('button[type="submit"]')!.click());
    expect(document.activeElement).toBe(confirm);
    expect(host.querySelectorAll('[role="alert"]')).toHaveLength(1);
    expect(resetPassword).not.toHaveBeenCalled();
  });

  it('says what the reset ended, and leaves it on the screen to be read', async () => {
    resetPassword.mockResolvedValue({ data: { success: true } });
    await reset();
    expect(resetPassword).toHaveBeenCalledWith('abc', 'a-strong-password-123');

    const said = () => host.textContent ?? '';
    expect(said()).toContain('API keys were turned off');
    expect(said()).toContain('such as OAIY were signed out');
    await act(async () => { vi.advanceTimersByTime(60_000); });
    expect(said()).toContain('such as OAIY were signed out');
    expect(host.querySelector('a[href="/login"]')?.textContent).toBe('Sign in');
  });

  it('says nothing of the kind when the reset failed', async () => {
    resetPassword.mockResolvedValue({ error: 'This reset link is invalid or has expired.' });
    await reset();
    expect(host.textContent).toContain('invalid or has expired');
    expect(host.textContent).not.toContain('API keys');
    expect(host.querySelector('a[href="/forgot-password"]')).toBeTruthy();
  });
});
