import type { Preview } from '../components/apps/workspaceModel';

export interface Preset {
  id: string;
  name: string;
  apps: string[];
  routes: string[];
  kind: 'core' | 'extension' | 'alternative';
}

export interface Suite {
  id: string;
  slug: string;
  name: string;
  home: string;
  lead: string;
  public: { name: string; headline: string; workflows: string[]; listings: string[] };
  core: Pick<Preset, 'apps' | 'routes'>;
  options: Preset[];
  tiles: string[];
  acceptance: string;
  optional_proposals?: string[];
  availableProposals?: string[];
}

export interface SuiteApp {
  id: string;
  slug: string;
  name: string;
}

export interface SuiteRoute {
  id: string;
  source: string;
  destination: string;
  purpose: string;
  mode: string;
  fields: string[];
  policies: string[];
  trigger?: string;
  workflow?: string | null;
  limit: string;
  stage: string;
  requested_by?: string[];
  enabled: boolean;
}

export interface SuiteDirectory { suites: Suite[]; installEnabled: boolean }
export interface SuiteDetail { suite: Suite; apps: SuiteApp[]; routes: SuiteRoute[]; installEnabled: boolean }
export interface SuiteSummary {
  installationId: string;
  name: string;
  slug: string;
  state: string;
  businessName?: string;
  siteId?: string;
  instanceKey?: string;
}
export interface SuiteContext {
  businesses: { id: string; name: string; sites: string[] }[];
  folders: { id: string; name: string }[];
  jobs: SuiteJob[];
  installations: SuiteSummary[];
  installEnabled: boolean;
}
export type Change = 'update' | 'repair' | 'detach' | 'pause' | 'resume' | 'upgrade' | 'rollback';
// For a restore, the server retrieves the exact selection from the chosen job.
export interface PlanInput {
  selections?: string[];
  businessId?: string;
  businessName?: string;
  siteId?: string;
  siteName?: string;
  folderId?: string;
  instanceKey?: string;
  bindings?: Record<string, string>;
  exclude?: string[];
  acknowledgeCustom?: boolean;
  action?: Change;
  revision?: number;
  restoreJobId?: string;
}
export interface PlannedApp extends SuiteApp {
  action: 'create' | 'reuse' | 'choose' | 'blocked';
  version: string;
  appId?: string;
  launchSlug?: string;
  matches?: { appId: string; name: string; version: string; compatible: boolean }[];
  reason?: string;
}
export interface PlannedRoute extends SuiteRoute {
  state: string;
  reason?: string | null;
  recipe?: string;
  requires?: string | null;
  ready?: boolean;
  partial?: boolean;
  reviewOnly?: boolean;
  supportedFields?: string[];
  grantedFields?: string[];
  requiredVersions?: { source: string | null; destination: string | null };
  installedVersions?: { source: string | null; destination: string | null };
  releaseMatch?: boolean;
  operation?: string;
  reviewer?: string;
  grantStatus?: string;
  remedy?: string;
  setupEnabled?: boolean;
  withdrawEnabled?: boolean;
  pending?: number;
  failed?: number;
  expiresAt?: number;
  adapterRevision?: string;
  sourceId?: string;
  destinationId?: string;
  linkId?: string;
  linkRevision?: number;
  status?: string;
  candidates?: {
    id: string; revision: number; digest: string; fields: string[]; targetFields: string[];
    expiresAt: number; site: string; mapping: string; status: string;
  }[];
}
export interface SuitePlan {
  slug: string;
  planId: string;
  digest: string;
  expiresAt: number;
  businessName: string;
  siteId: string;
  folderId?: string;
  apps: PlannedApp[];
  connections: PlannedRoute[];
  blockers: string[];
  warnings: string[];
  charges: number;
  canInstallApps: boolean;
  requiresSetup: boolean;
  firstTask: string;
  limits: Record<string, string | number | boolean | null>;
}
export interface SuiteJob {
  slug: string;
  jobId: string;
  state: string;
  installationId?: string;
  name: string;
  completed: number;
  total: number;
  planId?: string;
  action?: Change | 'install';
  createdAt?: number;
  updatedAt?: number;
  cancelRequested?: boolean;
  steps?: { key: string; name?: string; state: string; reason?: string; appId?: string; created?: boolean; version?: string }[];
  reason?: string | null;
  revision?: number;
}
export interface SuiteHome extends SuiteSummary {
  businessId: string;
  businessName: string;
  siteId: string;
  folderId?: string;
  instanceKey: string;
  selections: string[];
  exclude?: string[];
  revision: number;
  apps: PlannedApp[];
  connections: PlannedRoute[];
  tiles: { label: string; value: string | number | null; scope?: string }[];
  firstTask: string;
  pendingReviews: number | null;
  failedDeliveries: number | null;
  home?: string;
  recent?: { id: string; time: number }[];
  installEnabled?: boolean;
  bindings?: Record<string, string>;
  fullyConnected: boolean;
  upcoming?: { appId: string; label: string; date: string }[];
  deliveryEnabled?: boolean;
  rolloutAllowed?: boolean;
  needsRepair?: boolean;
}
export interface SuiteDecision extends Record<string, unknown> {
  routeId: string;
  revision: number;
  operation: 'preview' | 'activate' | 'attach' | 'setupPickup';
}
export interface DecisionResult { id: string; success: boolean; code?: string; preview?: Preview; linkId?: string }

export function starts(suite: Suite): Preset[] {
  return [{ ...suite.core, id: suite.id, name: suite.name, kind: 'core' }, ...suite.options];
}

const unique = (ids: string[]) => [...new Set(ids)].sort();

// Only catalogue identifiers survive authentication. Context, matches, removals
// and authority always come from a fresh signed-in plan.
// An extension is never a standalone start. Require both the reviewed design
// and an explicit host capability, even for a deep link.
export function proposalIds(suite: Suite) {
  return suite.id === 'S08' && suite.availableProposals?.includes('X002') &&
    suite.optional_proposals?.includes('X002') ? ['X002'] : [];
}

export function selection(suite: Suite, query: string | null) {
  const ids = unique(query?.split(',') ?? []);
  const allowed = new Set(starts(suite).map(start => start.id));
  return ids.some(id => allowed.has(id)) && ids.every(id => allowed.has(id) || proposalIds(suite).includes(id))
    ? ids : [suite.id];
}

// Public selections may survive sign-in. Never trust a binding, acknowledgement
// or an exclusion that isn't in the current selection's app set.
export function exclusions(detail: SuiteDetail, ids: string[], query: string | null) {
  const projected = project(detail, ids, []);
  if (!projected || !query) return [];
  const values = unique(query.split(','));
  return values.every(id => projected.apps.some(app => app.id === id)) ? values : [];
}

export function suiteUrl(suite: Suite, ids: string[], exclude: string[] = []) {
  const presets = selection(suite, ids.join(','));
  const query = new URLSearchParams();
  if (presets.join() !== suite.id) query.set('presets', presets.join(','));
  if (exclude.length) query.set('exclude', unique(exclude).join(','));
  return '/suites/' + encodeURIComponent(suite.slug) + (query.size ? '?' + query : '');
}

// Preview only. The server resolves installs, policies, versions and costs.
export function project(detail: SuiteDetail, ids: string[], excluded: string[]) {
  const presets = starts(detail.suite).filter(start => ids.includes(start.id));
  const extra = proposalIds(detail.suite).filter(id => ids.includes(id));
  if (ids.some(id => !extra.includes(id) && !presets.some(start => start.id === id))) return null;
  const dependencies = detail.routes.filter(row => extra.includes(row.id));
  const apps = unique([...presets.flatMap(start => start.apps), ...dependencies.flatMap(row => [row.source, row.destination])]);
  const routes = unique([...presets.flatMap(start => start.routes), ...extra]);
  const byApp = new Map(detail.apps.map(app => [app.id, app]));
  const byRoute = new Map(detail.routes.map(row => [row.id, row]));
  if (!presets.length || apps.some(id => !byApp.has(id)) || routes.some(id => {
    const row = byRoute.get(id);
    return !row || !apps.includes(row.source) || !apps.includes(row.destination);
  })) return null;
  const links = routes.map(id => byRoute.get(id)!);
  const lost = links.filter(row => excluded.includes(row.source) || excluded.includes(row.destination));
  return {
    apps: apps.map(id => byApp.get(id)!),
    routes: links.filter(row => !lost.includes(row)),
    lost,
    presets,
  };
}

export function human(value: string) {
  return value.replace(/([a-z])([A-Z])/g, '$1 $2').replaceAll('_', ' ').replace(/^./, x => x.toUpperCase());
}

export function planError(status?: number, code?: string) {
  if (code === 'suite_rollout_restricted') return 'This selection is outside the current pilot. Check the business and site with your administrator.';
  if (code === 'job_in_progress') return 'An installation is already running for this site. Check installation history before trying again.';
  if (code === 'root_folder_only') return 'Choose the main workspace. Suite apps cannot be placed in a folder yet.';
  if (code === 'suite_not_found') return 'This suite is no longer listed. Browse individual apps or check with the workspace owner.';
  if (code === 'suite_install_paused') return 'Installation is paused on this server. Your existing apps remain available.';
  if (code === 'suite_delivery_paused') return 'The host has paused connections. No new access was granted.';
  if (code === 'use_change_plan') return 'This suite is already installed. Open it from All suites to change the workflow.';
  if (code === 'select_existing_business') return 'This business already exists. Select it in the Business menu.';
  if (code === 'invalid_instance') return 'Use only letters, digits, dots, hyphens or underscores in the instance key.';
  const next = status === 409 ? 'Your workspace changed. Refresh the plan to review the differences.'
    : status === 410 ? 'The plan expired. Refresh it to check current access and costs.'
    : status === 422 ? 'Check your selections, app versions and workspace limits.'
    : status === 403 || status === 404 ? 'Access required. Check your business, site and role.'
    : 'Unable to reach the suite service. Check your connection and try again.';
  return code ? human(code) + '. ' + next : next;
}
