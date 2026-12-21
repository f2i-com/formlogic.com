// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { TextDecoder, TextEncoder } from 'node:util';
import { runInNewContext } from 'node:vm';
import { describe, expect, it } from 'vitest';
import {
  buildFormLogicGuideContext,
  classifyGuideRoute,
  isGuideHiddenPath,
} from './formlogicAiml';

// Exercise the same pattern precedence, base vocabulary and speech markup as
// the deployed guide. No document is exposed to the SDK, so it cannot mount.
interface GuideEngine {
  quickChips: string[];
  lint(): unknown[];
  reply(text: string): {
    displayText: string;
    matchedPattern: string;
    matchedLayer: string;
    showcase: string;
    tour: Array<{ target: string }>;
  };
}
const sdk = runInNewContext(
  readFileSync('public/bot/bot-embed.js', 'utf8') + '\n;globalThis.BotComputer',
  { TextEncoder, TextDecoder },
) as {
  AIMLEngine: new (opts: { xml: string; baseXml: string }) => GuideEngine;
  BASE_AIML_XML: string;
};

function guide(path: string, signedIn = false, customAiml?: string) {
  const ctx = buildFormLogicGuideContext(path, signedIn, 'Aria', customAiml);
  const engine = new sdk.AIMLEngine({ xml: ctx.aimlXml, baseXml: sdk.BASE_AIML_XML });
  return { ...ctx, engine };
}

describe('formlogicAiml', () => {
  it('classifies public and workspace routes accurately', () => {
    expect(classifyGuideRoute('/', false)).toBe('landing');
    expect(classifyGuideRoute('/', true)).toBe('dashboard');
    expect(classifyGuideRoute('/dashboard', false)).toBe('dashboard');
    expect(classifyGuideRoute('/packs', false)).toBe('marketplace');
    expect(classifyGuideRoute('/packs/salon-studio', false)).toBe('marketplace');
    expect(classifyGuideRoute('/industries/hair', false)).toBe('industries');
    expect(classifyGuideRoute('/suites', false)).toBe('suites');
    expect(classifyGuideRoute('/suites/mine-operations', false)).toBe('suites');
    expect(classifyGuideRoute('/suite-installations/abc', true)).toBe('suite-setup');
    expect(classifyGuideRoute('/suite-jobs/abc', true)).toBe('suite-setup');
    expect(classifyGuideRoute('/suite-handoffs/abc', true)).toBe('suite-setup');
    expect(classifyGuideRoute('/apps/abc/review/xyz', true)).toBe('suite-setup');
    expect(classifyGuideRoute('/aokie', false)).toBe('aokie');
    expect(classifyGuideRoute('/ai-setup', false)).toBe('ai-setup');
    expect(classifyGuideRoute('/apps', true)).toBe('apps');
    expect(classifyGuideRoute('/apps/abc/settings', true)).toBe('app-settings');
    expect(classifyGuideRoute('/apps/abc/studio/data', true)).toBe('app-studio');
    expect(classifyGuideRoute('/apps/abc/web/edit', true)).toBe('softn-workspace');
    expect(classifyGuideRoute('/builder/form-1', true)).toBe('form-builder');
    expect(classifyGuideRoute('/responses/form-1', true)).toBe('responses');
    expect(classifyGuideRoute('/analytics/form-1', true)).toBe('responses');
    expect(classifyGuideRoute('/forms', true)).toBe('forms');
    expect(classifyGuideRoute('/flows', true)).toBe('flows');
    expect(classifyGuideRoute('/diagrams', true)).toBe('flows');
    expect(classifyGuideRoute('/settings', true)).toBe('settings');
  });

  it('hides the platform guide on customer-facing public forms and live app runtimes', () => {
    expect(isGuideHiddenPath('/form/xyz')).toBe(true);
    expect(isGuideHiddenPath('/app/my-crm')).toBe(true);
    expect(isGuideHiddenPath('/app/my-crm/records')).toBe(true);
    expect(isGuideHiddenPath('/preview/xyz')).toBe(true);
    expect(isGuideHiddenPath('/')).toBe(false);
    expect(isGuideHiddenPath('/packs')).toBe(false);
    expect(isGuideHiddenPath('/builder/form-1')).toBe(false);
    expect(isGuideHiddenPath('/apps/abc/settings')).toBe(false);
  });

  it('emits well-formed AIML 2.0 XML with route-aware tours across every FormLogic route', () => {
    const parser = new DOMParser();
    const cases: Array<[string, boolean, string]> = [
      ['/', false, 'hero'],
      ['/packs', false, 'marketplace-catalog'],
      ['/builder/form-1', true, 'builder-palette'],
      ['/apps/abc/studio/data', true, 'studio-nav'],
      ['/apps/abc/settings', true, 'app-icon-picker'],
      ['/flows', true, 'flows-canvas'],
      ['/settings', true, 'settings-guide'],
      ['/apps', true, 'apps-toolbar'],
      ['/dashboard', true, 'sidebar-nav'],
    ];

    for (const [path, signedIn, expectedTarget] of cases) {
      const ctx = buildFormLogicGuideContext(path, signedIn, 'Aria');
      const doc = parser.parseFromString(ctx.aimlXml, 'application/xml');
      expect(doc.querySelector('parsererror'), `XML parse error on ${path}`).toBeNull();
      expect(ctx.aimlXml).toContain(`<stop target="${expectedTarget}">`);
    }
  });

  it('resolves every suggested question through the shipped AIML engine', () => {
    const pages: Array<[string, boolean]> = [
      ['/', false], ['/industries', false], ['/packs', false], ['/suites', false],
      ['/aokie', false], ['/ai-setup', false], ['/docs', false], ['/dashboard', false],
      ['/', true], ['/apps', true], ['/apps/abc/settings', true], ['/apps/abc/web', true],
      ['/apps/abc/studio', true], ['/suite-installations', true], ['/forms', true],
      ['/builder/abc', true], ['/responses/abc', true], ['/flows', true], ['/import', true],
      ['/settings', true], ['/trash', true],
    ];
    const seen = new Set<string>();
    for (const [path, signedIn] of pages) {
      const { engine, aimlXml } = guide(path, signedIn);
      expect(engine.lint(), path).toEqual([]);
      expect(engine.quickChips).toHaveLength(4);
      expect(engine.reply('Take me on a tour').tour.length, path).toBeGreaterThan(0);
      const xml = new DOMParser().parseFromString(aimlXml, 'application/xml');
      expect(xml.querySelector('parsererror'), path).toBeNull();
      const followups = Array.from(xml.querySelectorAll('reply'), node => node.textContent || '');
      for (const text of [...engine.quickChips, ...followups]) {
        if (seen.has(text)) continue;
        seen.add(text);
        const result = engine.reply(text);
        expect(result.matchedLayer, text).toBe('custom');
        expect(result.matchedPattern, text).not.toBe('*');
        expect(result.displayText.trim(), text).not.toBe('');
      }
    }
  });

  it('distinguishes live previews, narration, booking and review in natural questions', () => {
    const { engine } = guide('/');
    for (const [question, target, content] of [
      ['How do I try a demo?', 'live-demo', 'Try live demo'],
      ['How do I pick the right app?', 'hero', 'Marketplace'],
      ['Can I use it without AI?', 'pricing', 'without AI'],
      ['How do I stop the tour?', '', 'Finish'],
      ['How do I try the voice demo?', 'aokie-demo', 'For review'],
      ['Can Aokie book a room?', 'aokie', 'waits for the caller to confirm'],
      ['Can I try the phone ordering demo?', 'aokie', 'Send for staff review'],
      ['Can I book a walk?', '', 'Use automatic bookings'],
      ['How much does it cost?', 'pricing', 'free workspace'],
      ['Show me Field Ops', 'preview', 'urgent job note'],
      ['What is OAIY Desktop?', 'desktop', 'local AI'],
    ]) {
      const result = engine.reply(question);
      expect(result.showcase, question).toBe(target);
      expect(result.displayText, question).toContain(content);
    }
    expect(engine.reply('Can I book a dog walk?').displayText).toContain('only after the caller confirms');
    expect(engine.reply('Can Aokie take food orders?').displayText).toContain('before it reaches the kitchen');
  });

  it('matches the demo catalogue and the signed-in workspace without mixing their controls', () => {
    const demo = guide('/dashboard');
    const account = guide('/', true);
    expect(demo.greeting).toContain('hairdressing');
    expect(demo.engine.reply('How do I find an app?')).toMatchObject({
      showcase: 'demo-search', displayText: expect.stringContaining('Try app'),
    });
    expect(demo.engine.reply('Can I change the colours and logo?').displayText).toContain('Apply preview');
    expect(account.engine.reply('Can I change the colours and logo?').displayText).toContain('Save app design');
    expect(account.engine.reply('Where are my apps?').showcase).toBe('home-apps');
    expect(account.engine.reply('How do I find an app?').showcase).not.toMatch(/^demo-/);
    expect(account.engine.reply('What is Aokie?').showcase).toBe('');
    expect(guide('/settings', true).engine.reply('How do I change your voice?')).toMatchObject({
      showcase: 'settings-guide', displayText: expect.stringContaining('Classic'),
    });
  });

  it('keeps suite discovery, installation, permission and review separate', () => {
    const { engine } = guide('/suites/salon');
    expect(engine.reply('Where do I find the suites?').displayText).toContain('Explore business suites');
    expect(engine.reply('Can I install a suite?')).toMatchObject({
      showcase: 'suite-target', displayText: expect.stringContaining('If it says suite installation is paused'),
    });
    expect(engine.reply('Who approves connections?')).toMatchObject({
      showcase: 'suite-connections', displayText: expect.stringContaining('no access to records'),
    });
    expect(engine.reply('Who reviews requests?').displayText).toContain('different authorised person');
    expect(guide('/apps/abc/review/link', true).engine.reply('Who reviews requests?').showcase).toBe('suite-independent');
  });

  it('covers comprehensive FormLogic topics and safely merges custom AIML', () => {
    const ctx = buildFormLogicGuideContext(
      '/builder/form-1',
      true,
      'Chloe',
      '<aiml version="2.0"><category><pattern>HELLO CUSTOM</pattern><template>Hi there!</template></category></aiml>',
    );
    expect(ctx.greeting).toContain('Form Builder');
    expect(ctx.aimlXml).toContain('<pattern>HELLO CUSTOM</pattern>');
    expect(ctx.aimlXml.match(/<aiml /g)?.length).toBe(1);
    expect(new sdk.AIMLEngine({ xml: ctx.aimlXml, baseXml: sdk.BASE_AIML_XML }).reply('Hello custom').displayText).toBe('Hi there!');
    for (const topic of ['ZIPP', 'AOKIE', 'OAIY', 'MCP', 'LIBSODIUM', 'BLUEPRINT', 'MODULAR PLUGIN', 'FIELD TYPES']) {
      expect(ctx.aimlXml).toContain(topic);
    }

    // Reject script injection inside custom AIML
    const blocked = buildFormLogicGuideContext('/settings', true, 'Aria', '<script>alert(1)</script>');
    expect(blocked.aimlXml).not.toContain('<script>');
  });
});
