import { useEffect, useRef, useState } from 'react';
import { Link, NavLink } from 'react-router-dom';
import { ArrowRight, BookOpen, Boxes, Braces, ChevronDown, CreditCard, LayoutGrid, Menu, Monitor, Moon, PhoneCall, Play, Sun, X } from 'lucide-react';
import { FormLogicMark } from './shared';
import { GITHUB_URL } from './stats';
import { useUIStore } from '../../stores/uiStore';
import { useAuthStore } from '../../stores/authStore';
import { BotGuideToggle } from '../guide/BotGuideToggle';
import '../../styles/landing-hero.css';

/**
 * GitHub's mark (Primer Octicons `mark-github`, MIT). lucide 1.x dropped every
 * brand icon, so the nav carries the one it needs.
 */
function GithubMark({ size = 15 }: { size?: number }) {
  return (
    <svg width={size} height={size} viewBox="0 0 16 16" fill="currentColor" aria-hidden="true" focusable="false">
      <path d="M8 0C3.58 0 0 3.58 0 8c0 3.54 2.29 6.53 5.47 7.59.4.07.55-.17.55-.38 0-.19-.01-.82-.01-1.49-2.01.37-2.53-.49-2.69-.94-.09-.23-.48-.94-.82-1.13-.28-.15-.68-.52-.01-.53.63-.01 1.08.58 1.23.82.72 1.21 1.87.87 2.33.66.07-.52.28-.87.51-1.07-1.78-.2-3.64-.89-3.64-3.95 0-.87.31-1.59.82-2.15-.08-.2-.36-1.02.08-2.12 0 0 .67-.21 2.2.82.64-.18 1.32-.27 2-.27.68 0 1.36.09 2 .27 1.53-1.04 2.2-.82 2.2-.82.44 1.1.16 1.92.08 2.12.51.56.82 1.27.82 2.15 0 3.07-1.87 3.75-3.65 3.95.29.25.54.73.54 1.48 0 1.07-.01 1.93-.01 2.2 0 .21.15.46.55.38A8.013 8.013 0 0016 8c0-4.42-3.58-8-8-8z" />
    </svg>
  );
}

export function LandingNav({ onMenuOpen }: { onMenuOpen?: () => void } = {}) {
  const [menu, setMenu] = useState<'mobile' | 'explore' | null>(null);
  const open = menu === 'mobile';
  const menuButton = useRef<HTMLButtonElement>(null);
  const exploreButton = useRef<HTMLButtonElement>(null);
  const close = () => setMenu(null);
  useEffect(() => {
    const desktop = window.matchMedia('(min-width: 900px)');
    desktop.addEventListener('change', close);
    return () => desktop.removeEventListener('change', close);
  }, []);
  useEffect(() => {
    if (!menu) return;
    const trigger = menu === 'mobile' ? menuButton.current : exploreButton.current;
    const container = trigger?.closest(menu === 'mobile' ? 'nav' : '.fl-explore');
    // Move focus explicitly, including on systems where Tab skips links.
    const firstLink = menu === 'mobile' ? '#lv2-nav-links a' : '#fl-explore-links a';
    container?.querySelector<HTMLElement>(firstLink)?.focus({ preventScroll: true });
    const onKey = (event: KeyboardEvent) => {
      if (event.key === 'Escape') { close(); trigger?.focus(); }
    };
    document.addEventListener('keydown', onKey);
    const onOutside = (event: Event) => {
      if (event.target instanceof Node && !container?.contains(event.target)) close();
    };
    document.addEventListener('pointerdown', onOutside);
    document.addEventListener('focusin', onOutside);
    return () => { document.removeEventListener('keydown', onKey); document.removeEventListener('pointerdown', onOutside); document.removeEventListener('focusin', onOutside); };
  }, [menu]);
  // The same persisted theme the whole product uses (App syncs it onto <html>): the landing's
  // light bands, the docs page, and the app runtime all follow this toggle.
  const theme = useUIStore((s) => s.theme);
  const toggleTheme = useUIStore((s) => s.toggleTheme);
  // Someone already signed in reads the docs and the marketplace under this bar too: they are
  // offered the way back to their workspace, not "Sign in" and "Start free". The shared demo is
  // a visitor's look around, so it keeps both.
  const signedIn = useAuthStore((s) => !!s.user && !s.user.isDemo);

  return (
    <nav className="lv2-nav fl-public-nav" aria-label="FormLogic primary navigation">
      <div className="lv2-container lv2-nav__inner">
        <a href="/#top" className="lv2-nav__brand" aria-label="FormLogic home" onClick={close}>
          <FormLogicMark />
        </a>

        <div id="lv2-nav-links" className={`lv2-nav__links${open ? ' lv2-open' : ''}`}>
          <a href="/#platform" onClick={close}><LayoutGrid size={16} aria-hidden="true" />Product</a>
          <div className="fl-explore">
            <button
              type="button"
              ref={exploreButton}
              aria-expanded={menu === 'explore'}
              aria-controls="fl-explore-links"
              onClick={() => setMenu(menu === 'explore' ? null : 'explore')}
            >
              Explore <ChevronDown size={14} aria-hidden="true" />
            </button>
            <div id="fl-explore-links">
              <a href="/#sample" onClick={close}><Play size={16} aria-hidden="true" />Field Ops</a>
              <a href="/#live-demo" onClick={close}><LayoutGrid size={16} aria-hidden="true" />Demo apps</a>
              <a href="/#portable-apps" onClick={close}><Braces size={16} aria-hidden="true" />Build apps</a>
              <a href="/#aokie" onClick={close}><PhoneCall size={16} aria-hidden="true" />Aokie</a>
              <a href="/#desktop" onClick={close}><Monitor size={16} aria-hidden="true" />OAIY</a>
            </div>
          </div>
          <NavLink to="/packs" onClick={close}><Boxes size={16} aria-hidden="true" />Marketplace</NavLink>
          <a href="/#pricing" onClick={close}><CreditCard size={16} aria-hidden="true" />Pricing</a>
          <NavLink to="/docs" onClick={close}><BookOpen size={16} aria-hidden="true" />Docs</NavLink>
          {signedIn ? (
            <Link to="/" onClick={close} className="lv2-nav__mobile-start">
              Open your workspace <ArrowRight size={15} aria-hidden="true" />
            </Link>
          ) : (
            <>
              <Link to="/login" onClick={close} className="lv2-nav__mobile-signin">
                Sign in
              </Link>
              <Link to="/signup" onClick={close} className="lv2-nav__mobile-start">
                Start free <ArrowRight size={15} aria-hidden="true" />
              </Link>
            </>
          )}
        </div>

        <div className="lv2-nav__actions">
          <BotGuideToggle variant="landing" />
          <button
            type="button"
            className="lv2-nav__theme"
            onClick={toggleTheme}
            aria-label={theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode'}
            title={theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode'}
          >
            {theme === 'dark' ? <Sun size={16} /> : <Moon size={16} />}
          </button>
          <a
            href={GITHUB_URL}
            target="_blank"
            rel="noreferrer"
            aria-label="FormLogic on GitHub"
            title="FormLogic on GitHub"
            className="lv2-nav__star"
          >
            <GithubMark size={17} />
          </a>
          {signedIn ? (
            <Link to="/" className="lv2-nav__cta">
              Open your workspace <ArrowRight size={15} />
            </Link>
          ) : (
            <>
              <Link to="/login" className="lv2-nav__signin">
                Sign in
              </Link>
              <Link to="/signup" className="lv2-nav__cta">
                Start free <ArrowRight size={15} />
              </Link>
            </>
          )}
          <button
            type="button"
            className="lv2-nav__menu"
            ref={menuButton}
            aria-label={open ? 'Close navigation' : 'Open navigation'}
            aria-expanded={open}
            aria-controls="lv2-nav-links"
            onClick={() => { if (!open) onMenuOpen?.(); setMenu(open ? null : 'mobile'); }}
          >
            {open ? <X size={21} /> : <Menu size={21} />}
          </button>
        </div>
      </div>
    </nav>
  );
}
