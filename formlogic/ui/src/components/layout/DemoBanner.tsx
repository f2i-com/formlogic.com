import { useEffect, useRef, type ReactNode } from 'react';
import { useNavigate } from 'react-router-dom';
import { FlaskConical, ArrowLeft } from 'lucide-react';
import { useAuthStore } from '../../stores/authStore';

/**
 * Slim banner shown across the top of the content area while the visitor is exploring as the shared
 * public "Demo" account. Both actions end the demo session (signup + the marketing site are
 * logged-out routes) and take the visitor where they asked. Renders nothing for real accounts.
 */
export function DemoBanner({ connection }: { connection?: ReactNode }) {
  const navigate = useNavigate();
  const user = useAuthStore((s) => s.user);
  const logout = useAuthStore((s) => s.logout);
  const bannerRef = useRef<HTMLDivElement | null>(null);
  const isDemo = !!user?.isDemo;

  useEffect(() => {
    const root = document.documentElement;
    if (!isDemo) {
      root.style.setProperty('--fl-demo-banner-h', '0px');
      return;
    }

    const update = () => {
      const height = bannerRef.current?.getBoundingClientRect().height ?? 0;
      root.style.setProperty('--fl-demo-banner-h', `${Math.ceil(height)}px`);
    };
    update();

    if (typeof ResizeObserver === 'undefined' || !bannerRef.current) {
      window.addEventListener('resize', update);
      return () => {
        window.removeEventListener('resize', update);
        root.style.setProperty('--fl-demo-banner-h', '0px');
      };
    }

    const observer = new ResizeObserver(update);
    observer.observe(bannerRef.current);
    return () => {
      observer.disconnect();
      root.style.setProperty('--fl-demo-banner-h', '0px');
    };
  }, [isDemo]);

  if (!isDemo) return null;

  // Signup and the marketing landing are logged-out routes, so leave the demo first.
  const go = async (path: string) => {
    await logout();
    navigate(path);
  };

  return (
    <div ref={bannerRef} className="@container/demo sticky top-[calc(var(--fl-nav-top,0px)+var(--fl-system-top,0px))] z-40 border-b border-indigo-200 bg-indigo-50 text-indigo-950 dark:border-violet-300/20 dark:bg-[#201d3d] dark:text-violet-100">
      <div className="flex min-h-10 flex-wrap items-center justify-between gap-x-2 px-3 text-xs font-medium @sm/demo:px-6">
        <div className="flex items-center gap-2">
          {connection || <FlaskConical className="size-4 shrink-0 text-indigo-700 dark:text-violet-300" aria-hidden="true" />}
          <strong className="font-semibold">Live demo</strong>
          <span className="hidden border-l border-indigo-200 pl-2 text-indigo-800 @min-[680px]/demo:inline dark:border-violet-300/30 dark:text-violet-200">
            Changes stay in this browser and reset periodically.
          </span>
          <span className="sr-only text-indigo-800 @min-[500px]/demo:not-sr-only @min-[680px]/demo:hidden dark:text-violet-200">Changes are temporary.</span>
        </div>
        <div className="flex items-center gap-3 @sm/demo:gap-5">
          <button
            type="button"
            onClick={() => go('/')}
            className="inline-flex min-h-11 cursor-pointer items-center gap-1 hover:underline @2xl/demo:min-h-10"
          >
            <ArrowLeft className="size-3.5" aria-hidden="true" />
            Back to site
          </button>
          <button
            type="button"
            onClick={() => go('/signup')}
            className="min-h-11 cursor-pointer font-semibold text-indigo-700 underline-offset-4 hover:underline @2xl/demo:min-h-10 dark:text-violet-300"
          >
            Sign up free
          </button>
        </div>
      </div>
    </div>
  );
}
