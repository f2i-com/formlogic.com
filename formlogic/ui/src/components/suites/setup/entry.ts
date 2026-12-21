import type { PlannedRoute, SuiteHome } from '../../../lib/suites';
import { guideFor } from './guidance';

const permissions: Record<string, string> = {
  C026: 'time.site', C356: 'time.production', C388: 'time.care', C389: 'time.interpreter', C402: 'time.apprentice',
  C088: 'custody.key', C285: 'custody.uniform', C434: 'custody.accessory', C444: 'custody.starter',
  C218: 'learning.signoff', C220: 'learning.course', C282: 'induction.task',
  C442: 'requirements.read', C447: 'vacancy.request',
  C145: 'transfer.horse', C165: 'transfer.seal',
  C036: 'finance.cleaning', C127: 'finance.options', C168: 'finance.standby', C440: 'finance.expense',
};

type SetupRoute = Pick<PlannedRoute, 'id' | 'state' | 'sourceId' | 'destinationId' | 'requires' | 'reason' | 'ready'> & {
  setupEnabled?: boolean;
  withdrawEnabled?: boolean;
};

export function setupKind(homeState: string, route: SetupRoute) {
  const guide = guideFor(route.id);
  if (!guide || !route.sourceId || !route.destinationId || route.reason === 'access_required') return;
  if (route.withdrawEnabled === true && ['active', 'paused'].includes(homeState) &&
      (homeState === 'paused' || route.ready !== true || route.setupEnabled !== true || route.state === 'blocked')) {
    return 'withdraw';
  }
  if (homeState !== 'active' || route.ready !== true || route.setupEnabled !== true) return;
  if (!guide.target && route.requires === 'confirmedRelease') {
    if (['draft','read','active'].includes(route.state)) return 'authority';
    if (route.state === 'blocked' && ['grant_expired','outside_release','mapping_changed'].includes(route.reason ?? '')) {
      return 'withdraw';
    }
  }
  if (route.state !== 'draft' || !Object.hasOwn(permissions, route.id) || permissions[route.id] !== route.requires) return;
  return route.id === 'C442' ? 'lookup' : 'review';
}

// The paused response omits delivery IDs. Only the authenticated home's
// current app bindings can identify the pair for withdrawal.
export function homeSetup(home: SuiteHome, route: PlannedRoute) {
  const direct = setupKind(home.state, route);
  if (direct || route.withdrawEnabled !== true) return direct;
  const verified = { ...route, sourceId: home.bindings?.[route.source], destinationId: home.bindings?.[route.destination] };
  return setupKind(home.state, verified) === 'withdraw' ? 'withdraw' : undefined;
}
