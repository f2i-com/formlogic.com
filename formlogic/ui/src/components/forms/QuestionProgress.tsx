export function QuestionProgress({ current, total, color, showBar, busy }: {
  current: number; total: number; color: string; showBar: boolean; busy: boolean;
}) {
  const label = `Question ${current} of ${total}`;
  return (
    <div className="mb-5 flex items-center gap-4 text-sm font-medium tabular-nums">
      <span className="shrink-0 opacity-80" aria-live="polite">{label}{busy && '…'}</span>
      {showBar && (
        <div role="progressbar" aria-label={label} aria-valuenow={current} aria-valuemin={1} aria-valuemax={total}
          className="h-1.5 flex-1 overflow-hidden rounded-full bg-current/10">
          <div className="h-full rounded-full motion-safe:transition-[width]" style={{ width: `${100 * current / total}%`, backgroundColor: color }} />
        </div>
      )}
    </div>
  );
}
