import type { Connection, Delivery, Inspection, Overview, Preview } from '../../src/components/apps/workspaceModel';

export const site = 'Granite Ridge';
export const product = { id: 'product-07', code: 'BAS-20' };
export const pile = { id: 'pile-01', code: 'BASALT-01' };
export const holding = { id: 'pile-02', code: 'OUTBOUND' };
const map = { source: product, destination: { ...pile, holding } };
export const config: Connection = {
  id: 'link-01', source: 'quarry', destination: 'stock', recipe: 'stockpile', revision: 3,
  status: 'commands', approvedAt: 1797296400, approvedBy: 'Site supervisor', syncedAt: null,
};
export const dispatch: Delivery = {
  id: 'event-18', resource_id: 'doc-1048', code: 'WB-1048', quantityKg: 18000, date: '2026-12-16',
  kind: 'docket.issued', status: 'review', attempts: 0, receipt: null, retry_at: null, failure_code: null,
};
export function overview(): Overview {
  const common = { site, version: '1.0', owner: 'supervisor', business: null };
  return {
    enabled: true, owner: true, flags: { read: true, write: true, events: true },
    businesses: [{ id: 'business-a', label: 'Granite Ridge Quarry' }], links: [config],
    recipes: { stockpile: {
      source: 'FL-112', destination: 'FL-115', key: 'product', targetKey: 'stockpile',
      provides: 'dispatch', consumes: 'balance', actions: ['transfer'], events: ['docket.issued'],
      effect: 'Review each outbound docket before moving material into the holding pile.',
      fields: ['docket', 'product', 'net_kg'], targetFields: ['pile', 'quantity_kg'],
    } },
    instances: [
      { ...common, id: 'quarry', type: 'FL-112', name: 'Quarry Weighbridge', installation: 'install-112' },
      { ...common, id: 'stock', type: 'FL-115', name: 'Stockpile Register', installation: 'install-115' },
      { ...common, id: 'other', type: 'FL-115', name: 'East Depot', site: 'East', installation: 'install-east' },
      { ...common, id: 'private', type: 'FL-115', name: 'South Quarry', business: 'business-b', installation: 'install-south' },
    ],
  };
}
export function preview(): Preview {
  const recipe = overview().recipes.stockpile;
  return { ...recipe, site, map, digest: 'preview-03', revision: 3, matched: 1, new: 0, skipped: 0, ambiguous: 0, incompatible: 0, unit: 'kg' };
}
export function inspection(): Inspection {
  return {
    map, digest: 'enable-03', site, owner: true, canPropose: true, asOf: 1797396000,
    next: null, rows: [{ id: dispatch.resource_id, code: dispatch.code, version: 2, dispatch_date: dispatch.date!, net_kg: 18000, status: 'issued' }],
    state: { actualKg: 100000 }, events: [{ ...dispatch }],
    audit: [{ action: 'Link approved', actor: 'Site supervisor', trace_id: 'trace-03', occurred_at: config.approvedAt }],
  };
}
export function reply(data: Record<string, unknown> = {}) {
  if (!data.operation) return overview();
  if (data.operation === 'choices') {
    const rows = data.instance === config.source ? [{ ...product, label: '20 mm basalt' }]
      : [{ ...pile, label: 'Basalt stock' }, { ...holding, label: 'Outbound holding' }];
    return { rows, next: null };
  }
  if (data.operation === 'preview') return preview();
  if (data.operation === 'inspect') return inspection();
  throw new Error('Unexpected operation ' + String(data.operation));
}
