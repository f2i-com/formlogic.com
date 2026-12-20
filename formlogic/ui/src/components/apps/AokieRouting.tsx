import { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowUpRight, CircleCheck, CircleAlert, Radio } from 'lucide-react';
import { api, type ConnectorAssignment, type ConnectorAssignments } from '../../lib/api';
import { parseServerDate } from '../../lib/utils';
import type { App } from '../../types/app';
import { Button } from '../ui/Button';

type Result = {
  sourceId: string; app: string; desktop: ReturnType<typeof desktopRoute>; checked: string;
  assigned?: ConnectorAssignment; candidates: string[]; verified: boolean;
};
type Connection = { id: string; aiOnly?: boolean };

async function readRouting() {
  const { data, error } = await api.getConnectorAssignments();
  if (error || !data) throw new Error();
  const assigned = data.assignments.find(a => a.connectorId === 'aokie');
  const candidates = (data.candidates.aokie ?? []).map(a => a.appId).sort();
  return { data, assigned, candidates };
}

// A changing heartbeat is expected. A different app, pin or set of eligible apps needs a fresh review.
function unchanged(previous: Result, current: Awaited<ReturnType<typeof readRouting>>) {
  return previous.assigned?.appId === current.assigned?.appId
    && previous.assigned?.desktopConnectionId === current.assigned?.desktopConnectionId
    && previous.candidates.length === current.candidates.length
    && previous.candidates.every((id, i) => id === current.candidates[i]);
}

// Event delivery follows the receptionist app. The business app only shares its forms.
function appRoute(source: App, data: ConnectorAssignments, assigned?: ConnectorAssignment) {
  const candidates = data.candidates.aokie ?? [];
  const eligible = candidates.some(candidate => candidate.appId === source.id);
  const permissions = `Check connector permissions for ${source.name}.`;
  if (assigned?.appId === source.id) {
    return `Aokie events are assigned to ${source.name}.${eligible ? '' : ' ' + permissions}`;
  }
  if (assigned) {
    const next = eligible ? `Review the assignment before using ${source.name} (/${source.slug}).` : permissions;
    return `Aokie events go to a different app, ${assigned.appName} (/${assigned.appSlug}). ${next}`;
  }
  if (!candidates.length) return 'Aokie is unassigned and no eligible app is listed. Check the receptionist app’s connector permissions.';
  if (candidates.length > 1) {
    const next = eligible ? `Assign the connector to ${source.name} before taking calls.` : permissions;
    return `Aokie is unassigned. Routing is ambiguous with ${candidates.length} eligible apps. ${next}`;
  }
  return eligible
    ? `Aokie is unassigned. ${source.name} is the only eligible app, so OAIY can select it automatically.`
    : `Aokie is unassigned. Only ${candidates[0].appName} is eligible. ${permissions}`;
}

function desktopRoute(data: ConnectorAssignments, assigned: ConnectorAssignment | undefined, links: Connection[] | undefined, now: number) {
  const warn = (message: string) => ({ message, freshUntil: 0 });
  if (!data.desktops.length) return warn('No linked desktops. In OAIY Desktop, open Connections and link this FormLogic account.');
  // The assignments endpoint omits the AI-only flag. Those servers cannot run connector commands.
  if (!links) return warn('Could not verify which linked desktops can run commands. Check Linked desktops and try again.');
  const eligible = new Set(links.filter(link => !link.aiOnly).map(link => link.id));
  const desktops = data.desktops.map(item => ({
    ...item, freshUntil: item.lastSeenAt ? parseServerDate(item.lastSeenAt).getTime() + 90_000 : 0,
  }));
  if (assigned?.desktopConnectionId) {
    const pinned = desktops.find(d => d.id === assigned.desktopConnectionId);
    if (!pinned || !eligible.has(pinned.id)) return warn('The pinned desktop is missing or linked for AI only. Choose a linked OAIY Desktop under Connector routing.');
    return pinned.freshUntil > now
      ? { message: `Commands are pinned to ${pinned.deviceName}. Its heartbeat is recent.`, freshUntil: pinned.freshUntil }
      : warn(`The pinned desktop ${pinned.deviceName} is offline. Open OAIY there or change the pin in Connector routing.`);
  }
  const online = desktops.filter(d => eligible.has(d.id) && d.freshUntil > now);
  if (!online.length) return warn('No desktop is online for commands. Open OAIY Desktop and link this account. AI-only connections cannot run Aokie.');
  if (online.length > 1) return warn(`${online.length} desktops are online. Command routing is ambiguous. ${assigned
    ? 'Pin the machine running Aokie in Connector routing.'
    : 'Assign the Aokie connector to an app, then pin the machine in Connector routing.'}`);
  return {
    message: `Commands can route automatically to ${online[0].deviceName}, the only desktop online for commands.`,
    freshUntil: online[0].freshUntil,
  };
}

function CheckResult({ ok, title, message }: { ok: boolean; title: string; message: string }) {
  return <div className="flex items-start gap-2">
    {ok ? <CircleCheck className="mt-0.5 size-4 shrink-0 text-emerald-700 dark:text-emerald-300" aria-hidden="true" />
      : <CircleAlert className="mt-0.5 size-4 shrink-0 text-amber-700 dark:text-amber-300" aria-hidden="true" />}
    <div className="min-w-0">
      <p className="font-semibold text-slate-900 dark:text-white">{title}</p>
      <p>{message}</p>
    </div>
  </div>;
}

export function AokieRouting({ source, busy, setBusy }: {
  source: App; busy: boolean; setBusy: (busy: boolean) => void;
}) {
  const [result, setResult] = useState<Result>();
  const [error, setError] = useState('');
  const [review, setReview] = useState(false);
  const [operation, setOperation] = useState<'check' | 'assign'>();
  const panel = useRef<HTMLDivElement>(null);
  useEffect(() => {
    panel.current?.scrollIntoView?.({ block: 'nearest' });
  }, [result?.checked]);

  useEffect(() => {
    if (!result?.desktop.freshUntil) return;
    // A check is a snapshot. After the heartbeat ages out, ask for a new reading.
    const timeout = window.setTimeout(() => setResult(previous => previous === result ? {
      ...previous, desktop: { message: 'The heartbeat check has expired. Check OAIY routing again.', freshUntil: 0 },
    } : previous), Math.max(0, Math.min(result.desktop.freshUntil - Date.now(), 90_000)));
    return () => window.clearTimeout(timeout);
  }, [result]);

  const canAssign = result?.sourceId === source.id && result.assigned?.appId !== source.id
    && result.candidates.includes(source.id);

  async function run(action: 'check' | 'assign') {
    if (busy || operation || (action === 'assign' && (!review || !canAssign))) return;
    setBusy(true);
    setOperation(action);
    setError('');
    if (action === 'check') {
      setReview(false);
      setResult(undefined);
    }
    let failure = 'Could not check routing. Check your connection and try again.';
    try {
      let current = await readRouting();
      let verified = false;
      if (action === 'assign' && result) {
        if (!unchanged(result, current)) {
          setError('Routing changed while you were reviewing it. Nothing was saved. Review the latest details below.');
        } else {
          failure = 'Could not verify the assignment and desktop pin. Check OAIY routing again before retrying.';
          // The server preserves the desktop pin only when desktopConnectionId is omitted.
          const saved = await api.putConnectorAssignment({ connectorId: 'aokie', appId: source.id });
          if (saved.error || !saved.data) throw new Error();
          current = await readRouting();
          if (current.assigned?.appId !== source.id ||
              current.assigned.desktopConnectionId !== (result.assigned?.desktopConnectionId ?? null)) throw new Error();
          verified = true;
        }
      }
      const { data, assigned, candidates } = current;
      const links = data.desktops.length ? await api.getDesktopConnections().catch(() => null) : null;
      const now = new Date();
      setResult({
        sourceId: source.id, assigned, candidates, verified,
        app: appRoute(source, data, assigned),
        desktop: desktopRoute(data, assigned, links?.error ? undefined : links?.data?.connections, now.getTime()),
        checked: now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
      });
    } catch {
      setResult(undefined);
      setError(failure);
    } finally {
      setOperation(undefined);
      setReview(false);
      setBusy(false);
    }
  }

  return <div className="space-y-2">
    <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
      <Button type="button" variant="outline" size="sm" disabled={busy} leftIcon={<Radio className="size-4" aria-hidden="true" />} isLoading={operation === 'check'} onClick={() => void run('check')}>
        Check OAIY routing
      </Button>
      <Link className="inline-flex min-h-9 items-center gap-1 font-medium text-primary-700 hover:underline max-sm:min-h-11 dark:text-primary-300"
        to="/settings#linked-desktops" target="_blank" rel="noopener noreferrer">
        Linked desktops <ArrowUpRight className="size-4" aria-hidden="true" />
      </Link>
    </div>
    {error && <p role="alert" className="text-red-700 dark:text-red-300">{error}</p>}
    {result?.sourceId === source.id && <div ref={panel} className="space-y-3 break-words rounded-xl border border-slate-200 bg-slate-50 p-3 dark:border-slate-700 dark:bg-slate-800">
      <div role="status" className="space-y-3">
        {result.verified && <p className="font-semibold text-emerald-800 dark:text-emerald-300">Assignment verified</p>}
        <CheckResult ok={result.candidates.includes(source.id) && (result.assigned ? result.assigned.appId === source.id : result.candidates.length === 1)}
          title="Aokie events" message={result.app} />
        <CheckResult ok={!!result.desktop.freshUntil} title="OAIY desktop" message={result.desktop.message} />
        <p className="text-xs text-slate-600 dark:text-slate-400">Checked at {result.checked}. Verify Aokie in OAIY and phone pairing in Device Setup. Live audio needs a separate test.</p>
      </div>
      {canAssign && (review ? <div className="space-y-2 border-t border-slate-200 pt-3 dark:border-slate-700">
        <h4 className="font-semibold">Change Aokie routing for this account?</h4>
        <dl className="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1">
          <dt>Current app</dt>
          <dd>{result.assigned ? `${result.assigned.appName} (/${result.assigned.appSlug})` : 'Unassigned'}</dd>
          <dt>Proposed app</dt>
          <dd>{source.name} (/{source.slug})</dd>
        </dl>
        <p>Only the proposed app will receive future Aokie call and message events. This affects every app on this account. Existing records and desktop pins stay in place.</p>
        <div className="flex flex-wrap gap-2">
          <Button type="button" size="sm" variant="outline" disabled={busy} onClick={() => setReview(false)}>Cancel</Button>
          <Button type="button" size="sm" disabled={busy} isLoading={operation === 'assign'} onClick={() => void run('assign')}>Confirm assignment</Button>
        </div>
      </div> : <Button type="button" variant="outline" size="sm" disabled={busy} onClick={() => setReview(true)}>Review assignment</Button>)}
    </div>}
  </div>;
}
