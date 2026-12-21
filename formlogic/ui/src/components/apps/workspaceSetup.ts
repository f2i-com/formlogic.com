import type { Recipe } from './workspaceModel';
import { emptyDecision, ownerDecision } from './ownerDecisions';

export const dutyRequests = new Set(['C224','C227','C230','C236','C237','C405','C409']);

// Mirror WorkspaceService's setup checks. Existing links are still usable here.
// The original factory comparisons and ordinary request-desk workflows can
// also be set up directly, so the host's desk/lookup flags alone aren't enough.
export function needsInstalledSuite(id: string, recipe: Recipe) {
  if (id === 'X002' || recipe.requiresReviewer) return true;
  if (recipe.factoryLookup) return id !== 'C136' && id !== 'C137';
  return !!recipe.desk && (id === 'C002' || id === 'C303' ||
    dutyRequests.has(id) || ownerDecision(id, emptyDecision, recipe).request);
}
