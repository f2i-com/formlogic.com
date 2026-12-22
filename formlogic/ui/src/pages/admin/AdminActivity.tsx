import { useCallback, useEffect, useRef, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { Search, ShieldCheck } from 'lucide-react';
import { Button } from '../../components/ui/Button';
import { api, type AdminAuditEvent } from '../../lib/api';
import { deferEffect } from '../../lib/deferredEffect';
import { formatDateTimeInZone, useAdminTimezone } from '../../lib/timezone';
import { cn } from '../../lib/utils';
import { toast } from '../../stores/toastStore';
import { LIST_BODY, LIST_BOX, LIST_CELL, LIST_HEAD, LIST_LABEL, LIST_ROW, LIST_TABLE, LIST_TH } from '../../components/ui/listLook';
import { AdminError, AdminSpinner } from './adminUi';
import { ACTIVITY_AREAS, activityDetails, activityWords } from './adminActivityText';

const control = 'h-10 rounded-lg border border-gray-300 bg-white text-sm text-gray-900 focus:border-transparent focus:outline-none focus:ring-2 focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800 dark:text-slate-100 max-sm:h-11';

/** An account named in the log: a link to its page while it exists, its id once it is gone. */
function Account({ id, email }: { id: string; email: string | null }) {
  return email
    ? <Link to={`/admin/users/${id}`} className="text-gray-900 [overflow-wrap:anywhere] hover:text-primary-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 dark:text-white dark:hover:text-primary-300">{email}</Link>
    : <span className="font-mono text-xs text-gray-500 [overflow-wrap:anywhere] dark:text-slate-400" title="This account no longer exists">{id}</span>;
}

/**
 * /admin/activity — the audit log, newest first: who did what, to which account, and when. It is
 * read only. Each row is chained to the one before it, and "Check the log" says whether the chain
 * still holds.
 */
export function AdminActivity() {
  const tz = useAdminTimezone();
  const [params, setParams] = useSearchParams();
  const area = ACTIVITY_AREAS.some((a) => a.value === params.get('area')) ? params.get('area')! : '';
  const who = params.get('who') ?? '';
  const [text, setText] = useState(who);
  const [events, setEvents] = useState<AdminAuditEvent[] | null>(null);
  const [next, setNext] = useState<number | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [checking, setChecking] = useState(false);
  const [checked, setChecked] = useState<{ ok: boolean; text: string } | null>(null);
  // Answers can arrive out of order while someone types: only the latest question's is shown.
  const asked = useRef(0);

  const set = useCallback((name: 'area' | 'who', value: string) => {
    setParams((now) => {
      const to = new URLSearchParams(now);
      if (value) to.set(name, value); else to.delete(name);
      return to;
    }, { replace: true });
  }, [setParams]);

  useEffect(() => {
    if (text.trim() === who) return;
    const timer = setTimeout(() => set('who', text.trim()), 250);
    return () => clearTimeout(timer);
  }, [text, who, set]);

  const load = useCallback(async (before?: number) => {
    const ticket = ++asked.current;
    setLoading(true);
    setError(null);
    const result = await api.adminAuditLog({ area, who, before });
    if (ticket !== asked.current) return;
    setLoading(false);
    if (result.error || !result.data) { setError(result.error ?? 'Could not read the activity log.'); return; }
    const page = result.data;
    setEvents((shown) => (before === undefined ? page.events : [...(shown ?? []), ...page.events]));
    setNext(page.next);
  }, [area, who]);
  useEffect(() => deferEffect(() => void load()), [load]);

  const check = async () => {
    setChecking(true);
    const result = await api.verifyAuditIntegrity();
    setChecking(false);
    if (result.error || !result.data) { toast.error('Could not check the log', result.error); return; }
    setChecked(result.data.intact
      ? { ok: true, text: `Nothing in the log has been changed or removed: all ${result.data.verified.toLocaleString()} entries check out.` }
      : { ok: false, text: `An entry does not match the one before it. ${result.data.verified.toLocaleString()} of ${result.data.total.toLocaleString()} entries were good before that. Someone may have changed the database directly.` });
  };

  return (
    <div className="@container/list space-y-3">
      <div className="flex flex-wrap items-center gap-2">
        <div className="relative w-full sm:max-w-xs">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400 dark:text-slate-500" aria-hidden="true" />
          <input type="search" value={text} onChange={(e) => setText(e.target.value)} placeholder="Email or id…" aria-label="Account, by email or id" className={cn(control, 'w-full pl-9 pr-3 placeholder:text-gray-400 dark:placeholder:text-slate-500')} />
        </div>
        <select value={area} onChange={(e) => set('area', e.target.value)} aria-label="Kind of activity" className={cn(control, 'px-3 max-sm:w-full')}>
          {ACTIVITY_AREAS.map((a) => <option key={a.value} value={a.value}>{a.label}</option>)}
        </select>
        <Button size="sm" variant="outline" className="sm:ml-auto" isLoading={checking} onClick={() => void check()} leftIcon={<ShieldCheck className="h-4 w-4" />}>Check the log</Button>
      </div>
      {checked && (
        <p role="status" className={cn('rounded-xl border px-3 py-2 text-sm', checked.ok
          ? 'border-emerald-300 bg-emerald-50/60 text-emerald-900 dark:border-emerald-500/40 dark:bg-emerald-500/10 dark:text-emerald-200'
          : 'border-red-300 bg-red-50/60 text-red-800 dark:border-red-500/40 dark:bg-red-500/10 dark:text-red-200')}>{checked.text}</p>
      )}
      {error && <AdminError message={error} onRetry={() => void load()} />}

      {events === null ? (!error && <AdminSpinner label="Loading activity" />) : (
        <div className={LIST_BOX}>
          <table className={LIST_TABLE} aria-busy={loading}>
            <caption className="sr-only">Activity, newest first</caption>
            <thead className={LIST_HEAD}>
              <tr>
                <th scope="col" className={cn(LIST_TH, 'w-44 pl-3')}>When</th>
                <th scope="col" className={LIST_TH}>What</th>
                <th scope="col" className={cn(LIST_TH, 'w-1/4')}>Who</th>
                <th scope="col" className={cn(LIST_TH, 'w-1/4 pr-3')}>Account</th>
              </tr>
            </thead>
            <tbody className={LIST_BODY}>
              {events.length === 0 ? (
                <tr className="block @xl/list:table-row"><td colSpan={4} className="block px-3 py-3 text-sm text-gray-500 dark:text-slate-400 @xl/list:table-cell">
                  {area || who ? 'Nothing recorded matches.' : 'Nothing has been recorded yet.'}
                </td></tr>
              ) : events.map((e) => {
                const details = activityDetails(e.details);
                return (
                  <tr key={e.id} className={cn(LIST_ROW, 'grid grid-cols-2 items-start gap-x-3 gap-y-1.5')}>
                    <td className={cn(LIST_CELL, 'text-xs tabular-nums text-gray-600 dark:text-slate-300 @xl/list:py-2 @xl/list:pl-3 @xl/list:align-top max-xl:order-2')}>
                      <span className={LIST_LABEL}>When</span>{formatDateTimeInZone(e.at, tz)}
                      {e.ip && <span className="block font-mono text-[11px] leading-4 text-gray-500 [overflow-wrap:anywhere] dark:text-slate-400">{e.ip}</span>}
                    </td>
                    <th scope="row" className={cn(LIST_CELL, 'order-first col-span-2 font-normal @xl/list:py-2 @xl/list:align-top')}>
                      <span className="block font-medium text-gray-900 dark:text-white" title={e.action}>{activityWords(e.action)}</span>
                      {details.length > 0 && <span className="line-clamp-2 text-xs leading-5 text-gray-500 [overflow-wrap:anywhere] dark:text-slate-400" title={details.join('\n')}>{details.join(' · ')}</span>}
                    </th>
                    <td className={cn(LIST_CELL, 'order-3 text-xs @xl/list:py-2 @xl/list:align-top')}>
                      <span className={LIST_LABEL}>Who</span>{e.actor ? <Account id={e.actor.id} email={e.actor.email} /> : <span className="text-gray-500 dark:text-slate-400">Nobody signed in</span>}
                    </td>
                    <td className={cn(LIST_CELL, 'order-4 col-span-2 text-xs @xl/list:py-2 @xl/list:pr-3 @xl/list:align-top')}>
                      <span className={LIST_LABEL}>Account</span>
                      {e.subjectEmail && e.resourceId
                        ? <Account id={e.resourceId} email={e.subjectEmail} />
                        : <span className="text-gray-500 [overflow-wrap:anywhere] dark:text-slate-400">{e.resourceId ? `${e.resourceType} ${e.resourceId}` : '—'}</span>}
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      )}
      {next !== null && events !== null && (
        <Button size="sm" variant="outline" isLoading={loading} onClick={() => void load(next)}>Show older</Button>
      )}
    </div>
  );
}
