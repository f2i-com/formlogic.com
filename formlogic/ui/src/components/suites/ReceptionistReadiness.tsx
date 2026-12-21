import { useEffect, useState } from 'react';
import { api } from '../../lib/api';
import { desktopRoute } from '../../lib/desktopRoute';
import type { PlannedApp } from '../../lib/suites';

interface Snapshot {
  desktop: string;
  phone: string;
  routing: string;
  freshUntil?: number;
}

async function readiness(apps: PlannedApp[]): Promise<Snapshot> {
  const { data } = await api.getConnectorAssignments();
  if (!data) throw new Error();
  const assignment = data.assignments.find(item => item.connectorId === 'aokie');
  const candidates = data.candidates.aokie ?? [];
  const route = assignment ?? (candidates.length === 1 ? candidates[0] : undefined);
  const app = route && candidates.some(item => item.appId === route.appId)
    ? apps.find(item => item.appId === route.appId) : undefined;
  const [hosts, registry] = await Promise.all([
    data.desktops.length ? api.getDesktopConnections() : undefined,
    app?.appId ? api.getAokieCompanionDevices(app.appId) : undefined,
  ]);
  const desktop = desktopRoute(data, assignment, hosts?.data?.connections, Date.now());
  const devices = registry?.data?.devices;
  const paired = devices?.some(row => row.appId === app?.appId && row.role === 'mobile' && row.approvedAt && !row.revokedAt);
  return {
    routing: app ? 'Routing candidate · ' + app.name : 'No unambiguous receptionist in this suite. Check connector routing.',
    desktop: desktop.message,
    freshUntil: desktop.freshUntil,
    phone: !app ? 'Check routing first' : !devices ? 'Pairing status unavailable'
      : paired ? 'Companion paired. Call service unverified.' : 'No approved companion phone',
  };
}

export function ReceptionistReadiness({ apps }: { apps: PlannedApp[] }) {
  const [busy, setBusy] = useState(false);
  const [snapshot, setSnapshot] = useState<Snapshot>();
  const [stale, setStale] = useState(false);
  useEffect(() => {
    if (!snapshot?.freshUntil) return;
    const timer = window.setTimeout(() => setStale(true), Math.max(0, snapshot.freshUntil - Date.now()));
    return () => window.clearTimeout(timer);
  }, [snapshot]);
  async function check() {
    setBusy(true);
    try {
      setSnapshot(await readiness(apps));
    } catch {
      setSnapshot({ routing: 'Unable to verify connector routing.', desktop: 'Unavailable', phone: 'Unavailable' });
    }
    setStale(false);
    setBusy(false);
  }
  return <>
    <div role="status">
      {snapshot && <p>{snapshot.routing}</p>}
      <dl className="su-facts">
        <dt>OAIY Desktop</dt><dd>{stale ? 'Heartbeat expired. Check again.' : snapshot?.desktop ?? 'Readiness not checked'}</dd>
        <dt>Phone</dt><dd>{snapshot?.phone ?? 'Pairing not checked'}</dd>
      </dl>
    </div>
    <button type="button" className="su-btn" disabled={busy || !apps.length} onClick={() => void check()}>
      {busy ? 'Checking…' : 'Check receptionist readiness'}
    </button>
  </>;
}
