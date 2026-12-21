export type PilotEvent =
  | 'industry' | 'listing' | 'sandbox_ready' | 'sample'
  | 'install_started' | 'install_completed' | 'connection_enabled' | 'first_linked_task';

const measured = new Set<string>();

/** The local key only deduplicates this page lifetime. No identifiers go on the wire. */
export function measurePilot(event: PilotEvent, key: string): void {
  if (import.meta.env.VITE_PILOT_METRICS !== '1' || typeof navigator === 'undefined'
    || navigator.doNotTrack === '1' || ('globalPrivacyControl' in navigator && navigator.globalPrivacyControl)) return;
  const token = event + '\n' + key;
  if (measured.has(token)) return;
  measured.add(token);
  void import('./api').then(({ api }) => api.pilotEvent(event)).catch(() => undefined);
}
