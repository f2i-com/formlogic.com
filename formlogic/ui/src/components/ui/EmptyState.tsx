import { cn } from '../../lib/utils';
import type { LucideIcon } from 'lucide-react';

interface EmptyStateProps {
  icon?: LucideIcon;
  title: string;
  description?: string;
  action?: React.ReactNode;
  className?: string;
  /** The title's level: h2 where this stands for the whole page, h3 inside a section. */
  heading?: 'h2' | 'h3';
}

export function EmptyState({
  icon: Icon,
  title,
  description,
  action,
  className,
  heading: Heading = 'h3',
}: EmptyStateProps) {
  return (
    <div
      className={cn(
        'flex flex-col items-center justify-center py-12 px-4 text-center',
        className
      )}
    >
      {Icon && (
        <div className="mb-4 p-3 bg-gray-100 dark:bg-slate-800 rounded-full">
          <Icon className="h-8 w-8 text-gray-400 dark:text-slate-400" />
        </div>
      )}
      <Heading className="text-lg font-medium text-gray-900 dark:text-white tracking-tight">{title}</Heading>
      {description && (
        <p className="mt-1 text-sm text-gray-500 dark:text-slate-400 max-w-sm">{description}</p>
      )}
      {action && <div className="mt-6">{action}</div>}
    </div>
  );
}
