import { useState } from 'react';
import { Button } from '../ui/Button';

export function requestTime(day: string, time: string, compact = false) {
  const date = day && new Date(day + 'T12:00:00');
  const label = date && !isNaN(date.getTime()) ? date.toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric', year: compact && date.getFullYear() === new Date().getFullYear() ? undefined : 'numeric' }) : 'Check date';
  return label + ' · ' + (time?.slice(0, 5) || 'Check time');
}

// Keep customer edits in memory while reviewing. Closing the dialog or returning
// to the inbox should never silently lose a partially entered ticket or booking.
export function useReviewExit(close: () => void, back: () => void, busy: boolean) {
  const [dirty, setDirty] = useState(false);
  const [leaving, setLeaving] = useState<'close' | 'back'>();
  function reset() { setLeaving(undefined); setDirty(false); }
  function exit(to: 'close' | 'back', discard = false) {
    if (busy) return;
    if (dirty && !discard) { setLeaving(to); return; }
    reset();
    if (to === 'close') close();
    else back();
  }
  return {
    reset,
    edit: () => { setLeaving(undefined); setDirty(true); },
    close: () => exit('close'),
    back: () => exit('back'),
    prompt: leaving && <div className="flex flex-wrap items-center justify-end gap-2">
      <p role="alert" className="mr-auto text-sm font-medium">Discard unsaved changes?</p>
      <Button variant="secondary" onClick={() => setLeaving(undefined)}>Keep editing</Button>
      <Button variant="danger" onClick={() => exit(leaving, true)}>Discard</Button>
    </div>,
  };
}
