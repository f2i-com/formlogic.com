import { useEffect, useRef } from 'react';
import { Check, Clock } from 'lucide-react';
import { readableForegroundColor } from '../../lib/color';
import type { FormField } from '../../types/form';

export function FormCompletion({ title, primaryColor, textColor, thankYou, queued, redirecting, preview }: {
  title: string;
  primaryColor: string;
  textColor: string;
  thankYou?: FormField;
  queued?: boolean;
  redirecting?: boolean;
  preview?: boolean;
}) {
  const heading = useRef<HTMLHeadingElement>(null);
  useEffect(() => { heading.current?.focus(); }, []);
  const Icon = queued ? Clock : Check;
  const media = thankYou?.properties;
  return (
    <section className="mx-auto w-full max-w-xl text-center [overflow-wrap:anywhere]" style={{ color: textColor }}>
      <div className="mx-auto mb-5 grid size-16 place-items-center rounded-full motion-safe:animate-in motion-safe:zoom-in-75"
        style={{ backgroundColor: primaryColor, color: readableForegroundColor(primaryColor) }}>
        <Icon aria-hidden="true" className="size-8" />
      </div>
      <p className="mb-2 text-sm font-medium opacity-80">{title}</p>
      {preview && <p className="mb-4 rounded-lg border border-current/20 px-3 py-2 text-sm font-medium">Preview only. No response was submitted.</p>}
      {!queued && media?.mediaUrl && (media.mediaType === 'video'
        ? <video src={media.mediaUrl} controls className="mx-auto mb-5 max-h-64 w-full rounded-xl" />
        : <img src={media.mediaUrl} alt={media.mediaAlt || thankYou?.label || ''} className="mx-auto mb-5 max-h-64 w-full rounded-xl object-contain" />
      )}
      <h1 ref={heading} tabIndex={-1} className="text-3xl font-semibold tracking-tight outline-none sm:text-4xl">
        {queued ? 'Offline response' : thankYou?.label?.trim() || 'Thank you!'}
      </h1>
      {!queued && <p className="mt-3 whitespace-pre-line text-base leading-relaxed opacity-80 sm:text-lg">
        {thankYou?.description?.trim() || (preview
          ? 'You’ve reached the end of this form.'
          : 'Your response has been submitted successfully.')}
      </p>}
      {redirecting && <p role="status" className="mt-4 text-sm opacity-80">Redirecting…</p>}
    </section>
  );
}
