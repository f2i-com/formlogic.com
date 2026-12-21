// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter } from 'react-router-dom';
import { describe, expect, it } from 'vitest';
import type { Suite, SuiteApp, SuiteRoute } from '../../lib/suites';
import { Landing } from '../../pages/Landing';
import { AokieGuidePage } from '../../pages/AokieGuidePage';
import AiSetupPage from '../../pages/AiSetupPage';
import Suites from '../../pages/Suites';
import { DemoCatalogue, DemoNavigation } from '../demo/DemoCatalogue';
import { MobileNav } from '../layout/MobileNav';
import { SuiteBuilder } from '../suites/SuiteBuilder';
import { classifyGuideRoute } from './formlogicAiml';
import { tourStopsForSection } from './formlogicTour';

function targets(path: string, signedIn = false) {
  const stops = tourStopsForSection(classifyGuideRoute(path, signedIn), path);
  const xml = new DOMParser().parseFromString(`<tour>${stops}</tour>`, 'application/xml');
  expect(xml.querySelector('parsererror')).toBeNull();
  const names = Array.from(xml.querySelectorAll('stop'), el => el.getAttribute('target')!);
  expect(names.length).toBeGreaterThan(0);
  expect(new Set(names).size).toBe(names.length);
  return names;
}

// Render real components without starting network requests. Match SDK priority
// when a small control and its containing section use the same fragment name.
function renderPage(path: string, contents: ReactNode) {
  const html = renderToStaticMarkup(<MemoryRouter initialEntries={[path]}>{contents}</MemoryRouter>);
  return new DOMParser().parseFromString(html, 'text/html');
}

function renderedStops(path: string, contents: ReactNode) {
  const doc = renderPage(path, contents);
  return targets(path).flatMap(name => {
    const element = doc.querySelector(`[data-bot-showcase="${name}"]`) ?? doc.getElementById(name);
    return element ? [{ name, element }] : [];
  });
}

describe('FormLogic guided tours', () => {
  it('offers one inactive guide on direct public setup and suite visits without a workspace hint', () => {
    for (const [path, page] of [['/aokie', <AokieGuidePage />], ['/ai-setup', <AiSetupPage />], ['/suites', <Suites />]] as const) {
      const doc = renderPage(path, page);
      const toggles = doc.querySelectorAll('button[aria-label="Show interactive guide (bot.computer)"]');
      expect(toggles, path).toHaveLength(1);
      expect(toggles[0].getAttribute('aria-pressed')).toBe('false');
      expect(doc.querySelector('[data-fl-tour-callout]')).toBeNull();
    }
  });

  it('follows the homepage in reading order, including the separate audio and interactive examples', () => {
    const stops = renderedStops('/', <Landing />);
    expect(stops.map(stop => stop.name)).toEqual([
      'hero', 'aokie-demo', 'platform', 'aokie', 'preview', 'live-demo', 'portable-apps', 'desktop', 'pricing',
    ]);
    for (const [i, stop] of stops.entries()) {
      if (i) expect(stops[i - 1].element.compareDocumentPosition(stop.element) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    }
    expect(stops[1].element.querySelector('audio')?.getAttribute('preload')).toBe('none');
    expect(stops[2].element.getAttribute('aria-label')).toBe('Product tour');
    expect(stops[3].element.querySelector('[aria-label="Choose a sample call"]')).not.toBeNull();
    expect(stops[4].element.querySelector('[aria-label="Field Ops views"]')).not.toBeNull();
  });

  it('points at the actual setup guides instead of the docs menu', () => {
    for (const [path, page] of [['/aokie', <AokieGuidePage />], ['/ai-setup', <AiSetupPage />]] as const) {
      expect(renderedStops(path, page).map(stop => stop.name)).toEqual(targets(path));
    }
    expect(targets('/connect-ai', true)).toEqual(['ai-progress', 'ai-step']);
    expect(targets('/docs')).toContain('docs-menu-toggle');
  });

  it('finds the demo tools and bottom navigation without a desktop sidebar', () => {
    const stops = renderedStops('/dashboard', <><DemoNavigation installed={false} /><DemoCatalogue /><MobileNav /></>);
    expect(stops.map(stop => stop.name)).toEqual(['demo-nav', 'demo-search', 'demo-apps', 'sidebar-nav']);
    expect(stops[1].element.querySelector('input[type="search"]')).not.toBeNull();
    expect(stops[3].element.querySelector('a[href="/apps"]')).not.toBeNull();
  });

  it('follows each published suite preview when installation is paused', () => {
    const catalogue = JSON.parse(readFileSync(resolve(import.meta.dirname, '../../../../backend/resources/suites/catalogue.v1.json'), 'utf8')) as {
      suites: Record<string, Suite>; apps: Record<string, SuiteApp>; routes: Record<string, SuiteRoute>;
    };
    expect(Object.keys(catalogue.suites).length).toBeGreaterThanOrEqual(25);
    for (const suite of Object.values(catalogue.suites)) {
      const detail = { suite, apps: Object.values(catalogue.apps), routes: Object.values(catalogue.routes), installEnabled: false };
      const path = '/suites/' + suite.slug;
      const stops = renderedStops(path, <SuiteBuilder detail={detail} member={false} signedIn={false} />);
      expect(stops.map(stop => stop.name), path).toEqual(['suite-workflow', 'suite-apps', 'suite-connections', 'suite-target']);
      expect(stops[3].element.textContent).toContain('installation is paused');
    }
  });

  it.each([
    ['/industries', 'industry-list', 'industry-workflow'],
    ['/industries/mining', 'industry-workflow', 'industry-list'],
    ['/suites', 'suite-search', 'suite-target'],
    ['/suite-jobs/job', 'suite-progress', 'suite-permissions'],
    ['/suite-installations/mine', 'suite-permissions', 'suite-progress'],
    ['/suite-handoffs/request', 'suite-handoff', 'suite-permissions'],
    ['/apps/salon/review/abc', 'suite-independent', 'suite-permissions'],
    ['/packs', 'marketplace-catalog', 'install-app'],
    ['/packs/salon', 'pack-overview', 'marketplace-catalog'],
    ['/apps/new', 'app-methods', 'apps-toolbar'],
    ['/diagrams/all', 'diagram-search', 'flows-canvas'],
  ])('distinguishes the controls available on %s', (path, present, absent) => {
    const names = targets(path, true);
    expect(names).toContain(present);
    expect(names).not.toContain(absent);
  });
});
