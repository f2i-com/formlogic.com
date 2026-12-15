import { useCallback, useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowUpRight, CalendarDays, Database, Loader2, RefreshCw } from 'lucide-react';
import { api, resolveFileUrl, type MarketplaceDemoSession } from '../../lib/api';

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
      <div className="lv2-hosted-example__bar">
        <div className="lv2-hosted-example__badges">
          <span className="lv2-hosted-live-pill">
            <CalendarDays size={14} aria-hidden="true" />
            Pottery Studio
          </span>
          <span className="lv2-hosted-db-pill">
            <Database size={12} aria-hidden="true" />
            SQLite
          </span>
        </div>
        {session && <button
          type="button"
          className="lv2-hosted-reset-btn"
          onClick={() => void handleReset()}
          disabled={loading || resetting}
          title="Reset this visitor sandbox back to the initial SQLite seed"
        >
          <RefreshCw size={13} className={resetting ? 'animate-spin' : undefined} aria-hidden="true" />
          {resetting ? 'Resetting…' : 'Reset'}
        </button>}
      </div>

      <div className="lv2-hosted-example__stage">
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
      </div>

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
