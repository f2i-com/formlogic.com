import { afterEach, describe, expect, it, vi } from 'vitest';
import { readCsrfToken } from './csrf';

describe('session CSRF cookie', () => {
  afterEach(() => {
    vi.unstubAllEnvs();
    vi.unstubAllGlobals();
  });

  it('keeps the default selection with another local installation signed in', () => {
    vi.stubEnv('VITE_SESSION_COOKIE_PREFIX', '');
    vi.stubGlobal('document', { cookie: 'narrator_formlogic_csrf=other; formlogic_csrf=default%40123' });
    expect(readCsrfToken()).toBe('default@123');
  });

  it('reads only the configured installation and observes changes between requests', () => {
    vi.stubEnv('VITE_SESSION_COOKIE_PREFIX', 'narrator_formlogic');
    const page = { cookie: 'formlogic_csrf=other; old_narrator_formlogic_csrf=old' };
    vi.stubGlobal('document', page);
    expect(readCsrfToken()).toBeNull();
    page.cookie += '; narrator_formlogic_csrf=renewed';
    expect(readCsrfToken()).toBe('renewed');
  });

  it('rejects invalid prefix configuration', () => {
    vi.stubEnv('VITE_SESSION_COOKIE_PREFIX', 'bad;name');
    expect(() => readCsrfToken()).toThrow('Invalid VITE_SESSION_COOKIE_PREFIX');
  });
});
