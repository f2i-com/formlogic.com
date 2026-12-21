import { Bot, Loader2, Sparkles, X } from 'lucide-react';
import { useBotGuideStore } from '../../stores/botGuideStore';
import { cn } from '../../lib/utils';
import { isGuideHiddenPath } from './guideVisibility';

interface BotGuideToggleProps {
  /** Standalone setup pages use the header button without the workspace tour hint. */
  variant?: 'landing' | 'header' | 'standalone';
  className?: string;
}

export function BotGuideToggle({ variant = 'header', className }: BotGuideToggleProps) {
  const enabled = useBotGuideStore((s) => s.enabled);
  const status = useBotGuideStore((s) => s.status);
  const tourCalloutDismissed = useBotGuideStore((s) => s.tourCalloutDismissed);
  const toggleEnabled = useBotGuideStore((s) => s.toggleEnabled);
  const requestAsk = useBotGuideStore((s) => s.requestAsk);
  const dismissTourCallout = useBotGuideStore((s) => s.dismissTourCallout);

  const inIframe = typeof window !== 'undefined' && window.self !== window.top;
  const pathname = typeof window !== 'undefined' ? window.location.pathname : '/';
  const hiddenByRoute = isGuideHiddenPath(pathname) || pathname.startsWith('/login') || pathname.startsWith('/signup');
  // The landing page offers the tour alongside its interactive example.
  const showTourCallout = variant === 'header' && !enabled && !tourCalloutDismissed && !inIframe && !hiddenByRoute;

  const label = enabled
    ? 'Hide interactive guide (bot.computer)'
    : 'Show interactive guide (bot.computer)';

  if (variant === 'landing') {
    return (
      <div className="relative inline-flex items-center">
        <button
          type="button"
          onClick={toggleEnabled}
          aria-label={label}
          aria-pressed={enabled}
          title={label}
          className={cn(
            'lv2-nav__theme relative',
            enabled && '!border-[var(--fl-intro-accent)] !bg-[var(--fl-intro-accent-soft)] !text-[var(--fl-intro-accent)]',
            className,
          )}
        >
          {status === 'loading' ? (
            <Loader2 size={16} className="animate-spin" aria-hidden="true" />
          ) : (
            <Bot size={16} aria-hidden="true" />
          )}
          {enabled && (
            <span
              aria-hidden="true"
              className="absolute right-1 top-1 h-1.5 w-1.5 rounded-full bg-emerald-400"
            />
          )}
        </button>
      </div>
    );
  }

  return (
    <div className="relative inline-flex items-center">
      <button
        type="button"
        onClick={toggleEnabled}
        aria-label={label}
        aria-pressed={enabled}
        title={label}
        className={cn(
          'relative inline-flex h-10 w-10 items-center justify-center rounded-xl border transition-colors cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500',
          enabled
            ? 'border-primary-300 bg-primary-50 text-primary-700 hover:bg-primary-100 dark:border-primary-500/40 dark:bg-primary-500/15 dark:text-primary-300 dark:hover:bg-primary-500/25'
            : 'border-transparent text-gray-500 hover:border-gray-200 hover:bg-gray-100 hover:text-gray-700 dark:text-slate-400 dark:hover:border-slate-700 dark:hover:bg-slate-800 dark:hover:text-slate-200',
          variant === 'standalone' && 'size-11 gap-2 text-sm font-medium sm:w-auto sm:px-3',
          className,
        )}
      >
        {status === 'loading' ? (
          <Loader2 className="h-4.5 w-4.5 animate-spin" aria-hidden="true" />
        ) : (
          <Bot className="h-4.5 w-4.5" aria-hidden="true" />
        )}
        {variant === 'standalone' && <span className="hidden sm:inline">Guide</span>}
        {enabled && (
          <span
            aria-hidden="true"
            className="absolute right-1.5 top-1.5 h-2 w-2 rounded-full bg-emerald-500 ring-2 ring-white dark:ring-slate-900"
          />
        )}
      </button>
      {showTourCallout && (
        <div
          data-fl-tour-callout="1"
          className="hidden items-center rounded-lg border border-primary-200 bg-primary-50 text-xs font-semibold whitespace-nowrap text-primary-700 @5xl/header:flex @7xl/bar:flex dark:border-primary-400/20 dark:bg-primary-400/10 dark:text-primary-300"
        >
          <button
            type="button"
            onClick={() => requestAsk('Take me on a tour')}
            className="inline-flex h-9 cursor-pointer items-center gap-1.5 rounded-md pl-2.5 pr-1 hover:underline"
          >
            <Sparkles className="size-3.5" aria-hidden="true" /> Guided tour
          </button>
          <button
            type="button"
            onClick={dismissTourCallout}
            aria-label="Dismiss guided tour hint"
            className="inline-flex size-8 cursor-pointer items-center justify-center rounded-md hover:bg-primary-500/10"
          >
            <X className="size-3.5" aria-hidden="true" />
          </button>
        </div>
      )}
    </div>
  );
}
