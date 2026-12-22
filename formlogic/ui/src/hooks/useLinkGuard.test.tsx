// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { Link, MemoryRouter, useLocation } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { useLinkGuard } from './useLinkGuard';

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;
let root: Root; let host: HTMLElement; let at = '';
const ask = vi.fn();
function Page({ active }: { active: boolean }) {
  useLinkGuard(active, ask);
  const { pathname } = useLocation();
  return <>
    <output>{pathname}</output>
    <Link to="/forms?tab=drafts#top"><span>Forms</span></Link>
    <a href="/file.csv" download>Download</a>
    <a href="/help" target="_blank" rel="noreferrer">Help</a>
    <a href="https://example.com/">Elsewhere</a>
  </>;
}
const render = (active: boolean) => act(async () => root.render(<MemoryRouter><Page active={active} /></MemoryRouter>));
/** Whether the page let the click through to the link. jsdom follows no link, so the last listener stops it. */
const click = async (text: string, init: MouseEventInit = {}) => {
  let reached = false;
  const last = (event: Event) => { reached = !event.defaultPrevented; event.preventDefault(); };
  window.addEventListener('click', last);
  const target = [...host.querySelectorAll('a')].find((a) => a.textContent === text)!;
  await act(async () => { (target.firstElementChild ?? target).dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, ...init })); });
  window.removeEventListener('click', last);
  at = host.querySelector('output')!.textContent!;
  return reached;
};
beforeEach(() => { ask.mockClear(); host = document.createElement('div'); document.body.appendChild(host); root = createRoot(host); });
afterEach(async () => { await act(async () => root.unmount()); host.remove(); });

describe('a link clicked while an edit is unsaved', () => {
  it('is held, and the page is told where it goes', async () => {
    await render(true);
    await click('Forms');
    expect(ask).toHaveBeenCalledExactlyOnceWith('/forms?tab=drafts#top');
    expect(at).toBe('/');
  });
  it('goes ahead when it leaves nothing behind', async () => {
    await render(true);
    expect(await click('Download')).toBe(true);
    expect(await click('Help')).toBe(true);
    expect(await click('Elsewhere')).toBe(true);
    expect(await click('Forms', { ctrlKey: true })).toBe(true);
    expect(ask).not.toHaveBeenCalled();
  });
  it('goes ahead when there is no edit', async () => {
    await render(false);
    await click('Forms');
    expect(ask).not.toHaveBeenCalled();
    expect(at).toBe('/forms');
  });
});
