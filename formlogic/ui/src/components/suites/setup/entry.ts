import type { PlannedRoute } from '../../../lib/suites';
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
};

export function setupKind(homeState: string, route: SetupRoute) {
  const guide = guideFor(route.id);
  if (!guide || homeState !== 'active' || route.ready !== true || route.setupEnabled !== true ||
      !route.sourceId || !route.destinationId ||
      route.reason === 'access_required') return;
  if (!guide.target && route.requires === 'confirmedRelease') {
    if (['draft','read','active'].includes(route.state)) return 'authority';
    if (route.state === 'blocked' && ['grant_expired','outside_release','mapping_changed'].includes(route.reason ?? '')) {
      return 'withdraw';
    }
  }
  if (route.state !== 'draft' || !Object.hasOwn(permissions, route.id) || permissions[route.id] !== route.requires) return;
  return route.id === 'C442' ? 'lookup' : 'review';
}
