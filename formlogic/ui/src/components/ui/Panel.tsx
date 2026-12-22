// One group of settings or facts on a management page: a bordered box with a small title.
// Panels are laid out by the page (`PANEL_COLUMNS`, or a grid), never centred one by one.
import type { ReactNode } from 'react';
import { cn } from '../../lib/utils';
import './Panel.css';

export const PANEL_ANCHOR = 'scroll-mt-[calc(var(--fl-workspace-header-h,4rem)+var(--fl-nav-top,0px)+var(--fl-system-top,0px)+var(--fl-demo-banner-h,0px)+.75rem)]';

export function Panel({ id, title, icon, description, actions, children, className }: {
  /** A panel a link can land on (…/settings#settings-look); it stops below the sticky header. */
  id?: string;
  title: ReactNode;
  icon?: ReactNode;
  /** One line under the title saying what the panel is for. */
  description?: ReactNode;
  /** What stands at the title's right: a link to the full page, a small button. */
  actions?: ReactNode;
  children: ReactNode;
  className?: string;
}) {
  return (
    <section id={id} tabIndex={id ? -1 : undefined} className={cn(PANEL_ANCHOR, 'min-w-0 rounded-2xl border border-gray-200 bg-white p-4 shadow-sm focus-visible:outline-2 focus-visible:outline-primary-500 dark:border-slate-700 dark:bg-slate-900', className)}>
      {/* The title keeps its room: on a phone the actions go under it rather than squeeze it to a
          word a line. */}
      <div className="mb-3 flex flex-wrap items-start justify-between gap-x-3 gap-y-2">
        <div className="min-w-0 flex-1 basis-40">
          <h2 className="flex items-center gap-2 text-sm font-semibold text-gray-900 dark:text-white">
            {icon && <span className="text-primary-600 dark:text-primary-400" aria-hidden="true">{icon}</span>}
            {title}
          </h2>
          {description && <p className="mt-1 text-xs leading-5 text-gray-500 dark:text-slate-400">{description}</p>}
        </div>
        {actions && <div className="flex max-w-full flex-wrap items-center gap-2">{actions}</div>}
      </div>
      {children}
    </section>
  );
}

/** Panels in as many columns as fit, each as tall as what it holds: one column on a phone, two
    on a laptop, three on a wide screen. Put on the element that holds the panels. */
export const PANEL_COLUMNS = 'fl-panel-columns';
