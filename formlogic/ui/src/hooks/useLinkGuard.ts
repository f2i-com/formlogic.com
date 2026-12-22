import { useEffect, useRef } from 'react';
import { useLocation } from 'react-router-dom';

/**
 * While a page holds an edit that is not saved, asks before a link anywhere on the screen leaves it:
 * the sidebar's and the header's links are not the page's own, so it cannot ask in their handlers.
 * `ask` gets the address the link goes to. A link opened in a new tab or window leaves nothing.
 */
export function useLinkGuard(active: boolean, ask: (to: string) => void) {
  const { pathname } = useLocation();
  const latest = useRef(ask);
  useEffect(() => { latest.current = ask; }, [ask]);
  useEffect(() => {
    if (!active) return;
    const hold = (event: MouseEvent) => {
      if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
      const link = event.target instanceof Element ? event.target.closest<HTMLAnchorElement>('a[href]') : null;
      if (!link || (link.target && link.target !== '_self') || link.hasAttribute('download')) return;
      const to = new URL(link.href, window.location.href);
      if (to.origin !== window.location.origin) return; // leaving the site: `beforeunload` asks
      if (to.pathname === pathname) return; // a tab of the same page, which keeps the edit
      event.preventDefault();
      event.stopPropagation();
      latest.current(to.pathname + to.search + to.hash);
    };
    // Before the router's own handler, which runs as the click comes back up.
    document.addEventListener('click', hold, true);
    return () => document.removeEventListener('click', hold, true);
  }, [active, pathname]);
}
