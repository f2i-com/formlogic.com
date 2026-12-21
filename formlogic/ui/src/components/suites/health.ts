import type { PlannedRoute, SuiteHome } from '../../lib/suites';

type Snapshot = Pick<SuiteHome, 'state' | 'deliveryEnabled' | 'needsRepair' | 'rolloutAllowed' | 'fullyConnected' |
  'connections' | 'pendingReviews' | 'failedDeliveries'>;

export function isLive(route: PlannedRoute) {
  return route.state === 'active' && route.enabled && !route.failed && route.releaseMatch !== false;
}

export function nextStep(route: PlannedRoute) {
  if (route.remedy) return route.remedy;
  if (route.failed) return 'Check delivery in the sending app before trying again.';
  if (route.pending) return 'The recipient needs to review this request.';
  if (route.releaseMatch === false || route.reason === 'adapter_version_unavailable')
    return 'Check the installed versions and preview an upgrade.';
  if (route.reason === 'access_required') return 'Check access to both apps at this site.';
  if (route.reason === 'enable_commands') return 'Open the sending app to review delivery permissions.';
  if (route.state === 'draft') return 'Review which records and fields can be shared.';
  if (!isLive(route)) return 'Check permissions, app versions and availability with your administrator.';
  return '';
}

export function health(home: Snapshot) {
  if (home.state === 'detached') return { label: 'Detached', action: 'Resume this suite to use the retained apps together again.' };
  if (home.state === 'installing') return { label: 'Installing', action: 'Track progress in installation history. You can close this tab.' };
  if (home.state === 'paused') return { label: 'Paused', action: 'Resume the suite and review any expired permissions.' };
  if (home.needsRepair || home.failedDeliveries)
    return { label: 'Requires repair', action: 'Check the affected app and connection details before previewing a repair.' };
  if (home.rolloutAllowed === false)
    return { label: 'Paused', action: 'Ask your administrator to check pilot access for this business, site and selection.' };
  if (!home.connections.length) return { label: 'Installed', action: 'Open an app to get started. This selection has no connections.' };
  if (home.deliveryEnabled === false)
    return { label: 'Sharing paused', action: 'You can use your apps separately. Ask the host when sharing can resume.' };
  if (home.pendingReviews)
    return { label: 'Waiting for reviewer', action: 'Open the pending requests below to check who needs to decide.' };
  const live = home.connections.filter(isLive);
  if (home.fullyConnected && live.length === home.connections.length && !live.some(r => r.partial || r.reviewOnly))
    return { label: 'Operational', action: 'All selected connections are active. Business decisions still require their usual approvals.' };
  if (live.length)
    return { label: 'Partially operational', action: 'Check what each active connection supports and finish the remaining setup.' };
  if (home.connections.some(r => r.state === 'draft' && r.ready))
    return { label: 'Awaiting permission', action: 'Review each connection to choose what it can share and for how long.' };
  return { label: 'Setup required', action: 'Check the requirements for each connection below. You can use your apps separately.' };
}
