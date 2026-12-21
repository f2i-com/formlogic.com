import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { emptyDecision, ownerDecision } from '../components/apps/ownerDecisions';
import { workspaceManifests } from '../components/apps/workspaceManifests.generated';
import { project, selection, starts, suiteUrl, type Suite, type SuiteApp, type SuiteRoute } from './suites';

const catalogue = JSON.parse(readFileSync(new URL('../../../backend/resources/suites/catalogue.v1.json', import.meta.url), 'utf8')) as {
  suites: Record<string, Suite>; apps: Record<string, SuiteApp>; routes: Record<string, SuiteRoute>;
};
const detail = (suite: Suite) => ({
  suite, apps: Object.values(catalogue.apps), routes: Object.values(catalogue.routes), installEnabled: true,
});
const mine = catalogue.suites.mining;

describe('published suite previews', () => {
  it('starts the exact preset across all 25 industries without implicit modules or grants', () => {
    const all = new Set<string>();
    const presets = new Set<string>();
    expect(Object.keys(catalogue.suites)).toHaveLength(25);
    for (const suite of Object.values(catalogue.suites)) {
      for (const preset of starts(suite)) {
        const value = project(detail(suite), [preset.id], [])!;
        expect(value.apps.map(app => app.id)).toEqual([...preset.apps].sort());
        expect(value.routes.map(route => route.id)).toEqual([...preset.routes].sort());
        expect(value.routes.every(route => !route.enabled && /^C\d{3}$/.test(route.id))).toBe(true);
        value.routes.forEach(route => all.add(route.id));
        presets.add(preset.id);
      }
    }
    expect(presets.size).toBe(200);
    expect(all.size).toBe(450);
  });

  it('lists both endpoint manifests of every supported workflow and opt-in trial without granting access', () => {
    const trials = new Set([
      'C002', 'C041', 'C121', 'C138', 'C142', 'C180', 'C224', 'C227', 'C229', 'C230',
      'C236', 'C237', 'C303', 'C315', 'C345', 'C358', 'C363', 'C405', 'C409', 'X002',
    ]);
    const requireOwner = Object.keys(catalogue.routes).filter(id => ownerDecision(id, emptyDecision).active);
    expect(requireOwner).toHaveLength(195);
    for (const id of requireOwner) {
      expect(ownerDecision(id, emptyDecision).blocked).toBe(true);
      trials.add(id);
    }
    expect(ownerDecision('C252', emptyDecision, { media:true }).blocked).toBe(true);
    expect(ownerDecision('C252', emptyDecision).active).toBe(false);
    const slugs = new Set<string>(workspaceManifests.map(([slug]) => slug));
    for (const route of Object.values(catalogue.routes)) {
      if (!route.workflow && !trials.has(route.id)) continue;
      expect(route.enabled).toBeFalsy();
      for (const endpoint of [route.source, route.destination]) {
        expect(slugs.has(catalogue.apps[endpoint]?.slug ?? endpoint), route.id + ' ' + endpoint).toBe(true);
      }
      trials.delete(route.id);
    }
    expect([...trials]).toEqual([]);
  });

  it('retains only validated selections across auth and rejects mixed or unreviewed IDs', () => {
    expect(suiteUrl(mine, ['S12-M01', 'S12', 'S12'])).toBe('/suites/mining?presets=S12%2CS12-M01');
    for (const input of [null, '', 'S01', 'G12', 'X001', 'S12-M01,other', '../../login']) {
      expect(selection(mine, input)).toEqual(['S12']);
    }
    expect(selection(mine, 'S12-M01')).toEqual(['S12-M01']);
  });

  it('only includes the qualified X002 trial by explicit choice alongside a hospitality workflow', () => {
    const published = catalogue.suites.hospitality;
    const trial = { ...published, availableProposals: ['X002'] };
    expect(selection(published, 'S08,X002')).toEqual(['S08']);
    expect(selection(trial, 'X002')).toEqual(['S08']);
    expect(selection(trial, 'S08,X002')).toEqual(['S08', 'X002']);
    const scope = project(detail(trial), ['S08', 'X002'], [])!;
    expect(scope.apps.some(app => app.id === 'food-orders')).toBe(true);
    expect(scope.apps.some(app => app.id === 'FL-244')).toBe(true);
    expect(scope.routes.some(route => route.id === 'X002')).toBe(true);
    expect(project(detail(published), ['S08', 'X002'], [])).toBeNull();
  });

  it('deduplicates shared routes, attributes removed edges, and restores the original mining plan', () => {
    const data = detail(mine);
    const result = project(data, ['S12', 'S12-M05', 'S12-M01'], [])!;
    expect(result.apps).toHaveLength(9);
    expect(result.routes).toHaveLength(15);
    expect(result.routes.filter(row => row.id === 'C170')).toHaveLength(1);
    const custom = project(data, ['S12'], ['FL-243'])!;
    expect(custom.lost.map(r => r.id)).toEqual(['C153', 'C154', 'C155']);
    expect(project(data, ['S12'], [])!.routes).toHaveLength(9);
    expect(project({ ...data, apps: [] }, ['S12'], [])).toBeNull();
    expect(project({ ...data, routes: [] }, ['S12'], [])).toBeNull();
  });
})
