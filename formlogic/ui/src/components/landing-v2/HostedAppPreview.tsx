import { useCallback, useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowUpRight, CalendarDays, Database, Loader2, Maximize2, Minimize2, RefreshCw } from 'lucide-react';
import { api, resolveFileUrl, type MarketplaceDemoSession } from '../../lib/api';
import { PreviewViewport } from '../marketplace/PreviewViewport';

const LANDING_DEMO_SLUG = 'landing-pottery-studio';

/**
 * Real embedded FormLogic SoftN app (Kiln & Wheel Pottery Studio) backed by an isolated
 * per-visitor SQLite database via MarketplaceSandboxService. Visitors can browse the live
 * timetable, book spots, add classes, and cancel bookings against a real SQLite backend.
 */
export function HostedAppPreview() {
  const [session, setSession] = useState<MarketplaceDemoSession | null>(null);
  const [loading, setLoading] = useState(true);
  const [resetting, setResetting] = useState(false);
  const [frameKey, setFrameKey] = useState(0);
  const [expanded, setExpanded] = useState(false);
  const preview = useRef<HTMLElement>(null);
  const startedRef = useRef(false);

  const launch = useCallback(async () => {
    setLoading(true);
    setSession(null);
    try {
      const res = await api.startMarketplaceDemo(LANDING_DEMO_SLUG);
      if (res.error || !res.data) return;
      setSession(res.data);
      setFrameKey((k) => k + 1);
    } catch {
      // With no session, offer a retry and the browser-only example.
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    // Provision a visitor database only when the example is close to view.
    const start = () => {
      if (startedRef.current) return;
      startedRef.current = true;
      void launch();
    };
    if (!preview.current || !('IntersectionObserver' in window)) return start();
    const observer = new IntersectionObserver(entries => {
      if (!entries.some(entry => entry.isIntersecting)) return;
      observer.disconnect();
      start();
    }, { rootMargin: '400px 0px' });
    observer.observe(preview.current);
    return () => observer.disconnect();
  }, [launch]);

  const handleReset = useCallback(async () => {
    if (resetting || !session) return;
    setResetting(true);
    try {
      const res = await api.resetMarketplaceDemo(LANDING_DEMO_SLUG, session.token);
      if (res.error) {
        await launch();
        return;
      }
      setFrameKey((k) => k + 1);
    } catch {
      await launch();
    } finally {
      setResetting(false);
    }
  }, [session, resetting, launch]);

  const frameUrl = session ? resolveFileUrl(session.framePath) : '';

  return (
    <figure ref={preview} className="lv2-hosted-example">
      <div className="lv2-hosted-example__bar @container">
        <div className="lv2-hosted-example__badges">
          <span className="lv2-hosted-live-pill">
            <CalendarDays size={14} aria-hidden="true" />
            Pottery Studio
          </span>
          <span className="hidden @min-[27rem]:contents">
            <span className="lv2-hosted-db-pill">
              <Database size={12} aria-hidden="true" />
              SQLite
            </span>
          </span>
        </div>
        {session && <div className="flex flex-wrap gap-2">
          <button
            type="button"
            className="lv2-hosted-reset-btn min-h-11 min-w-11 justify-center"
            onClick={() => void handleReset()}
            disabled={loading || resetting}
            title="Reset this visitor sandbox back to the initial SQLite seed"
          >
            <RefreshCw size={15} className={resetting ? 'animate-spin' : undefined} aria-hidden="true" />
            <span className="sr-only @min-[22rem]:not-sr-only">{resetting ? 'Resetting…' : 'Reset'}</span>
          </button>
          <button
            type="button"
            className="lv2-hosted-reset-btn min-h-11 min-w-11 justify-center"
            onClick={() => setExpanded(true)}
            disabled={resetting}
            aria-haspopup="dialog"
            title="Full screen"
          >
            <Maximize2 size={15} aria-hidden="true" />
            <span className="sr-only @min-[19rem]:not-sr-only">Full screen</span>
          </button>
        </div>}
      </div>

      <PreviewViewport active={expanded} onExit={() => setExpanded(false)}
        name="Pottery Studio" className="lv2-hosted-example__stage">
        {/* Focus the exit first. Keystrokes inside the opaque guest stay in the guest. */}
        {expanded && <button
          type="button"
          className="absolute right-[max(0.5rem,env(safe-area-inset-right))] top-1/2 z-10 inline-flex size-11 -translate-y-1/2 items-center justify-center rounded-full border border-slate-200 bg-white text-slate-800 shadow-lg hover:bg-slate-100 dark:border-slate-600 dark:bg-slate-900 dark:text-white dark:hover:bg-slate-800"
          aria-label="Exit full screen"
          title="Exit full screen"
          onClick={() => setExpanded(false)}
        >
          <Minimize2 size={18} aria-hidden="true" />
        </button>}
        {session ? (
          <iframe
            key={`${session.token}:${frameKey}`}
            title="Kiln & Wheel Pottery Studio — live FormLogic app backed by SQLite"
            src={frameUrl}
            sandbox="allow-scripts allow-forms"
            referrerPolicy="no-referrer"
            className="lv2-hosted-example__frame"
          />
        ) : loading ? (
          <div className="lv2-hosted-example__fallback" role="status" aria-live="polite">
            <Loader2 size={24} className="animate-spin" aria-hidden="true" />
            <p>Preparing your private demo…</p>
          </div>
        ) : (
          <div className="lv2-hosted-example__fallback">
            <CalendarDays size={36} aria-hidden="true" />
            <p role="status">The live booking demo is unavailable.</p>
            <button type="button" className="lv2-hosted-launch-btn" onClick={() => void launch()}>
              <RefreshCw size={14} aria-hidden="true" />
              Try again
            </button>
            <a href="#sample" className="lv2-guide-link">Try Field Ops in this tab</a>
          </div>
        )}
      </PreviewViewport>

      <figcaption>
        <div>
          <strong>Pottery class bookings</strong>
          <span>Each visitor gets a separate demo database.</span>
        </div>
        <Link to="/docs#javascript-apps">
          Hosting guide <ArrowUpRight size={15} aria-hidden="true" />
        </Link>
      </figcaption>
    </figure>
  );
}
