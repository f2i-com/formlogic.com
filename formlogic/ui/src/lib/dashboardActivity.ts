import { api, type FormAnalytics } from './api';
import { mapConcurrent } from './mapConcurrent';

/** `lastResponseId` names the newest response. A server from before it, or a single form's analytics, has none. */
export type Activity = Pick<FormAnalytics, 'totalResponses' | 'lastResponseAt' | 'responsesByDate'> & { lastResponseId?: string | null };

// Stay below the server's 32-file limit and common request-line size limits.
const BATCH_SIZE = 32;

/** Return results in form order. A missing form leaves a hole for the cached value. */
export async function readDashboardActivity(ids: string[], offset: number, signal: AbortSignal): Promise<(Activity | undefined)[]> {
  const cancelled = () => signal.aborted;
  if (cancelled()) return [];
  const individual = async () => {
    const results = await mapConcurrent(ids, async id => {
      const result = await api.getFormAnalytics(id, offset).catch(() => undefined);
      return result?.data?.analytics;
    }, cancelled);
    return cancelled() ? [] : results;
  };

  if (ids.length < 3) return individual();
  const groups: string[][] = [];
  for (let start = 0; start < ids.length; start += BATCH_SIZE) groups.push(ids.slice(start, start + BATCH_SIZE));

  // Only probe once when the UI is newer than the API. A transient failure must
  // not turn one failed request into hundreds of retries.
  const first = await api.getDashboardActivity(groups[0], offset, signal);
  if (cancelled()) return [];
  if (first.status === 404 || first.status === 405) return individual();
  const rest = await mapConcurrent(groups.slice(1), group => api.getDashboardActivity(group, offset, signal), cancelled);
  if (cancelled()) return [];
  const results = [first, ...rest];
  return groups.flatMap((group, i) => {
    const values = results[i].data?.activity;
    return group.map(id => values && Object.hasOwn(values, id) ? values[id] : undefined);
  });
}
