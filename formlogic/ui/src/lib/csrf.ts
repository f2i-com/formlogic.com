/** Read the token paired with this deployment's session, including on shared localhost hosts. */
export function readCsrfToken(): string | null {
  const prefix = import.meta.env.VITE_SESSION_COOKIE_PREFIX || 'formlogic';
  if (!/^[a-z][a-z0-9_]{0,47}$/.test(prefix)) throw new Error('Invalid VITE_SESSION_COOKIE_PREFIX');
  if (typeof document === 'undefined') return null;

  const name = prefix + '_csrf=';
  const cookie = document.cookie.split(';').map(part => part.trimStart()).find(part => part.startsWith(name));
  if (!cookie) return null;
  try {
    return decodeURIComponent(cookie.slice(name.length));
  } catch {
    return null;
  }
}
