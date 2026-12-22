import { useCallback, useEffect, useState } from 'react';
import { deferEffect } from '../../lib/deferredEffect';

type Fetcher<T> = () => Promise<{ data?: T; error?: string }>;

/**
 * Keep refresh failures visible and discard responses from an obsolete query. `keepWhileLoading`
 * leaves the last answer up while the next question is asked (a search being typed), and drops it
 * if that question fails: it was never the answer to it.
 */
export function useAdminQuery<T>(fetcher: Fetcher<T>, { keepWhileLoading = false }: { keepWhileLoading?: boolean } = {}) {
  const [tick, setTick] = useState(0);
  const [state, setState] = useState<{
    source: Fetcher<T>; data?: T; error?: string; loading: boolean;
    /** The question `data` answers: another than `source` while the last answer is kept up. */
    answers?: Fetcher<T>;
  }>({ source: fetcher, loading: true });
  useEffect(() => {
    let cancelled = false;
    const stop = deferEffect(() => {
      setState(previous => ({ source: fetcher, answers: previous.answers, loading: true,
        data: keepWhileLoading || previous.answers === fetcher ? previous.data : undefined }));
      void fetcher().then(result => {
        if (cancelled) return;
        setState(previous => ({ source: fetcher, answers: fetcher, loading: false,
          data: result.data ?? (previous.answers === fetcher ? previous.data : undefined),
          error: result.data ? undefined : result.error || 'Could not load this section. Please try again.',
        }));
      }).catch(() => {
        if (!cancelled) setState(previous => ({ source: fetcher, answers: fetcher, loading: false,
          data: previous.answers === fetcher ? previous.data : undefined, error: 'Could not connect. Please try again.' }));
      });
    });
    return () => { cancelled = true; stop(); };
  }, [fetcher, tick, keepWhileLoading]);
  const refresh = useCallback(() => {
    setState(previous => ({ ...previous, loading: true, error: undefined }));
    setTick(value => value + 1);
  }, []);
  // Hide the previous account/search immediately, before effects have run.
  return { ...(state.source === fetcher ? state : { loading: true, data: keepWhileLoading ? state.data : undefined, error: undefined }), refresh };
}
