import { useEffect, useRef, useState } from 'react';
import { Link, useLocation } from 'react-router-dom';
import {
  ArrowRight, X, BookOpen, Rocket, LayoutGrid, ListChecks, Keyboard, MessageSquare, FolderOpen,
  GitBranch, Palette, Code2, Share2, Inbox, Download, BarChart3, Boxes,
  Package, Server, Shield, Lightbulb, Check, Terminal, Cloud, Plug, Workflow, Search, Phone, LifeBuoy, Bot,
} from 'lucide-react';
import { LandingNav } from '../components/landing-v2/LandingNav';
import { LandingFooter } from '../components/landing-v2/LandingFooter';
import { useLandingFonts } from '../components/landing-v2/hooks';
import { useDocumentTitle } from '../hooks/useDocumentTitle';
import { productScreenshot } from '../lib/productScreenshots';
import '../components/landing-v2/styles';
import '../styles/docs.css';

// Shares the landing page's display/mono/gradient chrome so docs feel part of the brand.
function useDocsChrome() {
  useEffect(() => {
    if (!document.getElementById('fl-landing-fonts')) {
      const link = document.createElement('link');
      link.id = 'fl-landing-fonts';
      link.rel = 'stylesheet';
      link.href = 'https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,600;12..96,700;12..96,800&family=JetBrains+Mono:wght@400;500;600&display=swap';
      document.head.appendChild(link);
    }
    if (!document.getElementById('fl-landing-styles')) {
      const style = document.createElement('style');
      style.id = 'fl-landing-styles';
      style.textContent = `
        .fl-display{font-family:'Bricolage Grotesque','Plus Jakarta Sans',system-ui,sans-serif;font-weight:800;letter-spacing:-0.035em;line-height:1.04;}
        .fl-mono{font-family:'JetBrains Mono',ui-monospace,SFMono-Regular,Menlo,monospace;}
        .fl-grad{background-image:linear-gradient(102deg,rgb(var(--primary-700)),rgb(var(--primary-500)) 52%,rgb(var(--primary-700)));-webkit-background-clip:text;background-clip:text;color:transparent;}
        :root.dark .fl-grad{background-image:linear-gradient(102deg,rgb(var(--primary-300)),rgb(var(--primary-400)) 48%,rgb(var(--primary-200)));}
      `;
      document.head.appendChild(style);
    }
  }, []);
}

const SECTIONS = [
  { id: 'introduction', title: 'Introduction', icon: BookOpen },
  { id: 'quick-start', title: 'Quick start', icon: Rocket },
  { id: 'workspace', title: 'Workspace & shortcuts', icon: Keyboard },
  { id: 'connect-ai', title: 'Connect your AI', icon: Plug },
  { id: 'workspace-chat', title: 'Workspace chat', icon: MessageSquare },
  { id: 'manage-forms', title: 'Manage forms', icon: FolderOpen },
  { id: 'builder', title: 'The form builder', icon: LayoutGrid },
  { id: 'field-types', title: 'Field types', icon: ListChecks },
  { id: 'logic', title: 'Validation & logic', icon: GitBranch },
  { id: 'theming', title: 'Theming', icon: Palette },
  { id: 'scripts', title: 'Backend scripts', icon: Code2 },
  { id: 'publishing', title: 'Publishing & sharing', icon: Share2 },
  { id: 'responses', title: 'Viewing responses', icon: Inbox },
  { id: 'exporting', title: 'Importing & exporting', icon: Download },
  { id: 'analytics', title: 'Analytics', icon: BarChart3 },
  { id: 'api', title: 'API access', icon: Terminal },
  { id: 'mcp', title: 'Build with your AI (MCP)', icon: Plug },
  { id: 'cloud', title: 'Free access & support', icon: Cloud },
  { id: 'apps', title: 'Apps & permissions', icon: Boxes },
  { id: 'hosted-apps', title: 'Host an editable app', icon: Code2 },
  { id: 'native-records', title: 'Manage app database records', icon: Inbox },
  { id: 'aokie', title: 'Aokie calls & appointments', icon: Phone },
  { id: 'packs', title: 'Marketplace & packs', icon: Package },
  { id: 'flows', title: 'Automations & OAIY', icon: Workflow },
  { id: 'interactive-guide', title: 'Interactive guide', icon: Bot },
  { id: 'self-hosting', title: 'Self-hosting', icon: Server },
  { id: 'security', title: 'Security', icon: Shield },
  { id: 'troubleshooting', title: 'Troubleshooting & guides', icon: LifeBuoy },
];

const START_PATHS = [
  { id: 'quick-start', title: 'Create a form', description: 'Publish and collect your first response.', icon: Rocket },
  { id: 'apps', title: 'Build an app', description: 'Start with forms, code or a ZIP file.', icon: Boxes },
  { id: 'responses', title: 'Review responses', description: 'Find, edit and export submissions.', icon: Inbox },
  { id: 'analytics', title: 'Explore analytics', description: 'See trends and open the records behind them.', icon: BarChart3 },
  { id: 'flows', title: 'Automate a task', description: 'Set up a trigger and check its run history.', icon: Workflow },
  { id: 'connect-ai', title: 'Connect your AI', description: 'Set up OAIY, a provider or an AI client.', icon: Plug },
];

const TOPICS: Record<string, string> = {
  introduction: 'Getting started',
  'manage-forms': 'Building forms',
  responses: 'Data and integrations',
  apps: 'Apps and automation',
  'self-hosting': 'Hosting and help',
};

type DocsPassage = { text: string; target: string; heading: boolean };

// Index the article itself once, on first search. A passage belongs to the
// closest preceding linked heading, including subheadings in the longer guides.
function readPassages() {
  const passages = new Map<string, DocsPassage[]>();
  for (const { id } of SECTIONS) {
    const section = document.getElementById(id)?.closest('section');
    if (!section) continue;
    let target = id;
    const content = Array.from(section.children, element => {
      const heading = element.matches('h3[id]');
      if (heading) target = element.id;
      return { target, heading, text: (element as HTMLElement).innerText.replace(/\s+/g, ' ').trim() };
    });
    passages.set(id, content.sort((a, b) => Number(b.heading) - Number(a.heading)));
  }
  return passages;
}

function matchesTerms(text: string, terms: string[]) {
  // A short acronym like AI should not pull in every mention of email.
  return terms.every(term => term === 'ai' ? /\bai\b/.test(text) : text.includes(term));
}

function findPassage(terms: string[], passages: DocsPassage[]) {
  for (const passage of passages) {
    const text = passage.text.toLowerCase();
    if (!matchesTerms(text, terms)) continue;
    const position = text.indexOf(terms[0]);
    const offset = position <= 30 ? 0 : text.lastIndexOf(' ', position - 24) + 1;
    return {
      target: passage.target,
      priority: passage.heading ? 1 : 2,
      preview: (offset ? '…' : '') + passage.text.slice(offset, offset + 100).trim() + (text.length > offset + 100 ? '…' : ''),
    };
  }
}

function DocsSections({ activeId, mobileNav, onClose }: { activeId: string; mobileNav: boolean; onClose: () => void }) {
  const [query, setQuery] = useState('');
  const search = useRef<HTMLInputElement>(null);
  const menu = useRef<HTMLElement>(null);
  const index = useRef<ReturnType<typeof readPassages> | null>(null);
  const [results, setResults] = useState(() => SECTIONS.map(section => ({ ...section, target: section.id, preview: '', priority: 0 })));
  const filtering = !!query.trim();

  function updateQuery(value: string) {
    setQuery(value);
    const terms = value.trim().toLowerCase().split(/\s+/);
    if (value.trim()) index.current ??= readPassages();
    const matches = SECTIONS.flatMap(section => {
      const inTitle = matchesTerms(section.title.toLowerCase(), terms);
      const passages = index.current?.get(section.id) ?? [];
      // "Analytics data table" can mention the section by name and a feature in its text.
      const details = terms.filter(term => !matchesTerms(section.title.toLowerCase(), [term]));
      const match = inTitle ? { target: section.id, preview: '', priority: 0 }
        : findPassage(terms, passages) ?? findPassage(details, passages);
      return match ? [{ ...section, ...match }] : [];
    });
    // Heading hits come first, then article hits in their reading order.
    setResults(matches.sort((a, b) => a.priority - b.priority));
    if (menu.current) menu.current.scrollTop = 0;
  }

  useEffect(() => {
    const list = menu.current;
    const current = list?.querySelector('[aria-current]');
    if (!list || !current || filtering || list.contains(document.activeElement)) return;
    const bounds = list.getBoundingClientRect();
    const row = current.getBoundingClientRect();
    // Scroll only this list. scrollIntoView would also move the reader's page.
    if (row.top < bounds.top || row.bottom > bounds.bottom) list.scrollTop += row.top - bounds.top - bounds.height / 2;
  }, [activeId, filtering, mobileNav]);

  return (
    <aside id="docs-sections" data-bot-showcase="docs-toc" aria-label="Table of contents" className={`fl-docs__sections ${mobileNav ? 'fl-docs__sections--open' : ''}`}
      onKeyDown={event => {
        if (event.nativeEvent.isComposing || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
        const links = Array.from(menu.current?.querySelectorAll('a') ?? []);
        const position = links.indexOf(event.target as HTMLAnchorElement);
        if (event.key === 'Escape' && query) {
          event.preventDefault();
          event.stopPropagation();
          updateQuery('');
          search.current?.focus();
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
          event.preventDefault();
          const next = event.key === 'ArrowDown' ? links[position + 1] : position < 0 ? links.at(-1) : links[position - 1];
          (next ?? search.current)?.focus();
        } else if (event.key === 'Enter' && event.target === search.current && filtering) {
          event.preventDefault();
          links[0]?.click();
        }
      }}>
      <div className="px-1 pb-3">
        <div className="flex items-center gap-2 rounded-xl border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-900 px-3 focus-within:ring-2 focus-within:ring-primary-500/50">
          <Search className="size-4 shrink-0 text-gray-500 dark:text-slate-400" aria-hidden="true" />
          <input ref={search} id="docs-search" type="search" value={query} onChange={event => updateQuery(event.target.value)} aria-label="Find a docs section" placeholder="Search guides…" aria-keyshortcuts="/" className="min-w-0 w-full bg-transparent py-3 text-base lg:text-sm text-gray-900 dark:text-slate-100 outline-none" />
          {!filtering && <kbd aria-hidden="true" className="hidden rounded border border-gray-200 px-1.5 text-xs text-gray-500 dark:border-slate-700 dark:text-slate-400 lg:block">/</kbd>}
        </div>
        <p role="status" className={filtering ? 'mt-3 px-1 text-xs text-gray-600 dark:text-slate-300' : 'sr-only'}>
          {filtering && (results.length ? `${results.length} matching ${results.length === 1 ? 'section' : 'sections'}` : 'No matching section. Try “AI”, “app” or “form”.')}
          {filtering && <button type="button" className="ml-2 cursor-pointer font-semibold text-primary-700 dark:text-primary-300" onClick={() => { updateQuery(''); search.current?.focus(); }}>Clear</button>}
        </p>
      </div>
      <nav ref={menu} className="min-h-0 flex-1 space-y-0.5 overflow-y-auto overscroll-contain px-1 pb-6" aria-label="Docs sections">
        {results.map(section => {
          const isActive = activeId === section.id;
          return <div key={section.id}>
            {!filtering && TOPICS[section.id] && <p className="fl-mono mb-1 px-3 pt-4 text-[11px] font-semibold uppercase tracking-wider text-gray-500 dark:text-slate-400">{TOPICS[section.id]}</p>}
            <a href={`#${section.target}`} onClick={event => {
              if (event.altKey || event.ctrlKey || event.shiftKey || event.metaKey) return;
              event.preventDefault();
              // Commit the deep match before clearing the search changes this link's href.
              // A delayed clear could erase the next query when using / in quick succession.
              window.location.hash = section.target;
              updateQuery('');
              onClose();
              requestAnimationFrame(() => {
                const heading = document.getElementById(section.target);
                if (!heading || heading.closest('[inert]') || search.current?.value) return;
                heading.scrollIntoView({ behavior: 'instant' });
                heading.focus({ preventScroll: true });
              });
            }}
              aria-current={isActive ? 'true' : undefined}
              className={`flex min-h-11 items-center gap-2.5 px-3 py-2 lg:min-h-9 rounded-lg text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary-500 motion-safe:transition-colors ${
                isActive
                  ? 'bg-primary-50/80 dark:bg-primary-500/[0.12] text-primary-700 dark:text-primary-300 font-medium'
                  : 'text-gray-600 dark:text-slate-400 hover:text-primary-700 dark:hover:text-primary-300 hover:bg-primary-50/70 dark:hover:bg-primary-500/[0.08]'
              }`}>
              <section.icon aria-hidden="true" className={`h-4 w-4 shrink-0 ${isActive ? 'opacity-100' : 'opacity-70'}`} />
              <span className="min-w-0 [overflow-wrap:anywhere]">{section.title}
                {section.preview && <span aria-hidden="true" className="mt-1 block text-xs font-normal leading-5 text-gray-500 dark:text-slate-400">{section.preview}</span>}
              </span>
            </a>
          </div>;
        })}
      </nav>
    </aside>
  );
}

function GuideLink({ file, children }: { file: string; children: React.ReactNode }) {
  return <a href={`https://github.com/f2i-com/formlogic.com/blob/main/${file}`} className="text-primary-700 dark:text-primary-300 underline decoration-primary-300/50 underline-offset-4 hover:decoration-current">{children}</a>;
}

function H2({ id, icon: Icon, children }: { id: string; icon: React.ElementType; children: React.ReactNode }) {
  return (
    <h2 id={id} tabIndex={-1} className="fl-display scroll-mt-24 text-2xl sm:text-3xl text-gray-900 dark:text-white flex items-center gap-3 mb-5 mt-2 outline-none">
      <span className="inline-flex h-9 w-9 items-center justify-center rounded-xl bg-primary-50 dark:bg-primary-500/10 text-primary-600 dark:text-primary-400 shrink-0">
        <Icon className="h-5 w-5" />
      </span>
      {children}
    </h2>
  );
}

function P({ children }: { children: React.ReactNode }) {
  return <p className="text-[15px] leading-relaxed text-gray-600 dark:text-slate-300 mb-4">{children}</p>;
}

function H3({ id, children }: { id: string; children: React.ReactNode }) {
  return <h3 id={id} tabIndex={-1} className="mt-7 mb-3 text-lg font-semibold text-gray-900 dark:text-white">{children}</h3>;
}

function C({ children }: { children: React.ReactNode }) {
  return <code className="fl-mono text-[0.85em] bg-gray-100 dark:bg-slate-800 text-primary-700 dark:text-primary-300 px-1.5 py-0.5 rounded">{children}</code>;
}

function CodeBlock({ title, children }: { title?: string; children: React.ReactNode }) {
  return (
    <div className="rounded-xl overflow-hidden border border-slate-800 dark:border-slate-700/60 bg-slate-950 dark:bg-slate-900/60 my-5 shadow-lg shadow-black/20">
      {title && (
        <div className="h-9 bg-slate-900 dark:bg-slate-800/60 flex items-center gap-2 px-4 border-b border-slate-800 dark:border-slate-700/50 min-w-0">
          <Terminal className="h-3.5 w-3.5 text-slate-500 shrink-0" />
          <span className="fl-mono text-xs text-slate-400 truncate">{title}</span>
        </div>
      )}
      <pre tabIndex={0} role="region" aria-label={title ?? 'Code example'} className="fl-mono text-[12.5px] leading-[1.7] text-slate-200 p-4 sm:p-5 overflow-x-auto focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary-400"><code>{children}</code></pre>
    </div>
  );
}

const SCREENSHOT_SIZES: Record<string, [number, number]> = {
  '/images/dashboard-demo/desktop-dark.jpg': [2880, 2000],
  '/images/hosted-app/desktop-dark.jpg': [1776, 1350],
  '/images/docs/connect-ai.jpg': [2880, 2000],
  '/images/docs/builder.png': [1440, 900],
  '/images/docs/public-form.png': [1440, 900],
  '/images/docs/responses.jpg': [1440, 900],
  '/images/docs/analytics.jpg': [1440, 900],
  '/images/docs/flows.jpg': [1440, 900],
  '/images/docs/aokie-front-desk.png': [1440, 1000],
  '/images/docs/starter-apps.jpg': [2880, 1800],
  '/images/docs/marketplace-sandbox.jpg': [2880, 1800],
  '/images/docs/unified-sqlite-db.jpg': [2880, 1986],
  '/images/docs/admin-crud-builder.jpg': [2880, 1920],
  '/images/docs/pottery-live-home.jpg': [2880, 1800],
  '/images/docs/app-studio-steps.jpg': [1136, 200],
  '/images/docs/softn-app-page.jpg': [1184, 900],
  '/images/docs/softn-source-editor.jpg': [1376, 756],
  '/images/docs/javascript-app-create.jpg': [1184, 900],
  '/images/docs/javascript-app-visitor.jpg': [780, 1440],
  '/images/docs/native-backend.jpg': [896, 990],
  '/images/docs/native-screens.jpg': [896, 990],
  '/images/docs/native-records.jpg': [1024, 970],
  '/images/docs/native-record-editor.jpg': [1024, 552],
  '/images/docs/native-record-editor-mobile.jpg': [358, 576],
};

function Figure({ src, alt, caption }: { src: string; alt: string; caption: string }) {
  const url = productScreenshot(src);
  return (
    <figure className="my-6">
      <div className="rounded-xl overflow-hidden border border-gray-200/80 dark:border-slate-800 shadow-xl shadow-gray-900/[0.06] dark:shadow-black/30 bg-gray-50 dark:bg-slate-900">
        <a href={url} target="_blank" rel="noopener noreferrer" aria-label={`Open full-size screenshot: ${alt}`} className="block focus-visible:outline focus-visible:-outline-offset-2 focus-visible:outline-2 focus-visible:outline-primary-500">
          <img src={url} alt={alt} width={SCREENSHOT_SIZES[src]?.[0]} height={SCREENSHOT_SIZES[src]?.[1]} loading="lazy" decoding="async" className="w-full h-auto block" />
        </a>
      </div>
      <figcaption className="fl-mono text-xs text-gray-500 dark:text-slate-400 mt-2.5 text-center">{caption}</figcaption>
    </figure>
  );
}

function Steps({ items }: { items: React.ReactNode[] }) {
  return (
    <ol className="space-y-3 my-5">
      {items.map((item, i) => (
        <li key={i} className="flex gap-3.5">
          <span className="fl-mono shrink-0 h-6 w-6 rounded-full bg-primary-600 text-primary-foreground text-xs font-semibold flex items-center justify-center mt-0.5">{i + 1}</span>
          <div className="min-w-0 flex-1 text-[15px] leading-relaxed text-gray-600 dark:text-slate-300 pt-0.5">{item}</div>
        </li>
      ))}
    </ol>
  );
}

function Tip({ children }: { children: React.ReactNode }) {
  return (
    <div className="my-5 flex gap-3 rounded-xl border border-primary-200/70 dark:border-primary-500/25 bg-primary-50/60 dark:bg-primary-500/[0.07] p-4">
      <Lightbulb className="h-5 w-5 text-primary-600 dark:text-primary-400 shrink-0 mt-0.5" />
      <div className="min-w-0 flex-1 text-[14px] leading-relaxed text-gray-700 dark:text-slate-300">{children}</div>
    </div>
  );
}

function Bullets({ items }: { items: React.ReactNode[] }) {
  return (
    <ul className="space-y-2.5 my-4">
      {items.map((item, i) => (
        <li key={i} className="flex items-start gap-3 text-[15px] leading-relaxed text-gray-600 dark:text-slate-300">
          <Check className="h-4 w-4 text-primary-600 dark:text-primary-400 shrink-0 mt-1" />
          <span className="min-w-0 flex-1">{item}</span>
        </li>
      ))}
    </ul>
  );
}

const FIELD_TYPES: Array<[string, string]> = [
  ['Short / Long text', 'Single-line and multi-line free text, with optional length limits.'],
  ['Email · Phone · URL', 'Text inputs with format validation built in.'],
  ['Number', 'Numeric input with optional min / max / step.'],
  ['Date · Time · Date & Time', 'Native pickers for scheduling and deadlines.'],
  ['Dropdown · Multiple choice · Checkboxes', 'Single- and multi-select from your options.'],
  ['Rating · Scale', 'Star ratings and linear scales (e.g. 1–10) for satisfaction.'],
  ['File upload', 'Accept documents and images, with type and size limits.'],
  ['Signature', 'Draw-or-type signature capture.'],
  ['Calculated', 'A read-only value computed from an expression over other fields.'],
  ['Linked record', 'Reference a response from another form in an authenticated app or owner context. The picker is unavailable to anonymous standalone visitors.'],
  ['Location', 'Capture latitude / longitude.'],
  ['Hidden', 'Stores a default, computed, or script-set value that respondents never see — saved with the response and shown in exports.'],
  ['Section', 'Group large forms (up to 500 fields — such as hospital patient intake packets) into navigable sections with a sticky progress outline, Previous/Next section paging, and portable .json save & resume.'],
  ['Statement · Welcome · Thank you', 'Display-only content and intro / completion screens.'],
];

export function Docs() {
  useDocsChrome();
  useLandingFonts();
  useDocumentTitle('Documentation');
  const { hash } = useLocation();
  const [mobileNav, setMobileNav] = useState(false);
  const [activeId, setActiveId] = useState('');
  const currentTitle = SECTIONS.find(section => section.id === activeId)?.title ?? 'Documentation';

  useEffect(() => {
    const desktop = window.matchMedia('(min-width: 1024px)');
    const closeOverlay = () => setMobileNav(false);
    const focusSearch = (event: KeyboardEvent) => {
      if (event.key !== '/' || event.defaultPrevented || event.ctrlKey || event.altKey || event.metaKey || event.isComposing ||
        (event.target as HTMLElement)?.closest?.('input, textarea, select, [contenteditable]') ||
        document.querySelector('[aria-modal="true"]')) return;
      event.preventDefault();
      if (!desktop.matches) setMobileNav(true);
      requestAnimationFrame(() => document.getElementById('docs-search')?.focus({ preventScroll: true }));
    };
    desktop.addEventListener('change', closeOverlay);
    document.addEventListener('keydown', focusSearch);
    return () => {
      desktop.removeEventListener('change', closeOverlay);
      document.removeEventListener('keydown', focusSearch);
    };
  }, []);

  useEffect(() => {
    if (!mobileNav) return;
    document.getElementById('docs-search')?.focus({ preventScroll: true });
    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        setMobileNav(false);
        document.getElementById('docs-menu-toggle')?.focus();
      }
    };
    document.addEventListener('keydown', onKeyDown);
    return () => document.removeEventListener('keydown', onKeyDown);
  }, [mobileNav]);

  // Handle initial deep-links (/docs#javascript-apps) AND in-app React Router hash changes.
  useEffect(() => {
    let id = '';
    try { id = decodeURIComponent(hash.slice(1)); } catch { /* Not an address this page gave out. */ }
    if (id) document.getElementById(id)?.scrollIntoView({ behavior: 'instant' });
  }, [hash]);

  // Keep the preceding section active through long content and gaps between headings.
  useEffect(() => {
    let frame = 0;
    const update = () => {
      frame = 0;
      const current = [...SECTIONS].reverse().find((section) => {
        const heading = document.getElementById(section.id);
        return heading && heading.getBoundingClientRect().top <= 180;
      });
      setActiveId(current?.id ?? '');
    };
    const schedule = () => { if (!frame) frame = requestAnimationFrame(update); };
    window.addEventListener('scroll', schedule, { passive: true });
    window.addEventListener('resize', schedule);
    schedule();
    return () => {
      cancelAnimationFrame(frame);
      window.removeEventListener('scroll', schedule);
      window.removeEventListener('resize', schedule);
    };
  }, []);

  return (
    <div className="lv2 fl-docs min-h-screen selection:bg-primary-500/20">
      <a href="#docs-content" onClick={() => setMobileNav(false)} className="fl-skip">Skip to documentation</a>
      <LandingNav onMenuOpen={() => setMobileNav(false)} />
      <div role="region" aria-label="Documentation tools" className="fl-docs__toolbar lg:hidden">
        <a href="#docs-content" onClick={() => setMobileNav(false)} aria-label="Back to documentation start" className="flex min-h-11 min-w-0 items-center gap-2 rounded-lg text-sm font-semibold focus-visible:outline-2 focus-visible:outline-primary-500">
          <BookOpen className="size-4 shrink-0 text-primary-600 dark:text-primary-300" aria-hidden="true" />
          <span className="truncate">{currentTitle}</span>
        </a>
        <button id="docs-menu-toggle" type="button" onClick={() => setMobileNav((v) => !v)} aria-label={mobileNav ? 'Close docs sections' : 'Search docs and browse sections'} aria-controls="docs-sections" aria-expanded={mobileNav} className="inline-flex min-h-11 shrink-0 items-center gap-2 rounded-lg px-2 text-sm font-medium text-primary-700 dark:text-primary-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500/50 cursor-pointer">
          {mobileNav ? <X className="h-4 w-4" /> : <Search className="h-4 w-4" />}
          <span>{mobileNav ? 'Close' : 'Search docs'}</span>
        </button>
      </div>

      <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <div className="lg:grid lg:grid-cols-[16rem_minmax(0,1fr)] lg:gap-10">
          <DocsSections activeId={activeId} mobileNav={mobileNav} onClose={() => setMobileNav(false)} />

          {/* Content */}
          <main id="docs-content" inert={mobileNav} data-bot-showcase="docs-content" tabIndex={-1} className="min-w-0 py-6 lg:py-12 max-w-3xl scroll-mt-24 outline-none [overflow-wrap:anywhere]">
            <div className="fl-docs__start">
              <h1 className="fl-display text-[clamp(2rem,4.4vw,3rem)] text-gray-900 dark:text-white">FormLogic documentation</h1>
              <p className="mt-3 text-base leading-relaxed text-gray-600 dark:text-slate-300">
                Start with a task or <button type="button" className="fl-docs__inline" onClick={() => {
                  if (window.matchMedia('(min-width: 1024px)').matches) document.getElementById('docs-search')?.focus();
                  else setMobileNav(true);
                }}>search all guides</button>.
              </p>
              <nav aria-label="Popular guides" className="fl-docs__paths">
                {START_PATHS.map((path) => <a key={path.id} href={`#${path.id}`} className="group">
                  <span className="fl-docs__path-icon"><path.icon aria-hidden="true" /></span>
                  <strong>{path.title}</strong>
                  <ArrowRight className="size-4 text-gray-400 group-hover:text-primary-500" aria-hidden="true" />
                  <span className="fl-docs__path-detail">{path.description}</span>
                </a>)}
              </nav>
              <p className="mt-5 flex flex-wrap items-center gap-x-5 gap-y-2 text-sm font-medium">
                <a href="#shortcuts">Keyboard shortcuts</a>
                <a href="#interactive-guide">Guided tour</a>
                <a href="#troubleshooting">Troubleshooting</a>
              </p>
            </div>

            {/* Introduction */}
            <section className="mb-14">
              <H2 id="introduction" icon={BookOpen}>Introduction</H2>
              <P>Use a form to collect information, an app to give people access to it, and an automation to act on a submission. A single form can appear in several apps. Each app has its own permissions, and all of them use the same records.</P>
              <P>You can build a form or a forms app without AI. You can also <a href="#hosted-apps">host a web app</a>, <a href="#native-records">manage its database</a> or <a href="#aokie">connect a phone with Aokie</a>. For a working example, <Link to="/packs?tab=browse">browse the Marketplace</Link>.</P>
            </section>

            {/* Quick start */}
            <section className="mb-14">
              <H2 id="quick-start" icon={Rocket}>Quick start</H2>
              <P>Collect one test response before you send a form to anyone else. Use a signed-in account for a public link. A form stored only in your browser stays on that device.</P>
              <Steps items={[
                <><Link to="/signup">Create an account</Link> or <Link to="/login">sign in</Link>. On Home choose <strong>Create a form</strong> (shown as <strong>Form</strong> on small screens). You can also open <Link to="/forms">Forms</Link> and use <strong>New form</strong> in the header.</>,
                <>Choose <strong>Blank form</strong> or search the templates. Give it a name, choose a style and select <strong>Create form</strong>.</>,
                <>Select <strong>Add field</strong>. For a feedback form, add a rating and a long text question. Select each field to set its label and decide whether an answer is required.</>,
                <>Check the layout in <strong>Preview</strong>. Once the form is saved to your account, choose <strong>Publish</strong>, then <strong>Share</strong> to copy the link.</>,
                <>Open that link in a private window and submit a sample answer. In <strong>Forms</strong>, open <a href="#responses">Responses</a> for the same form and check the answer arrived.</>,
              ]} />
            </section>

            <section className="mb-14">
              <H2 id="workspace" icon={Keyboard}>Workspace &amp; shortcuts</H2>
              <P>Home shows recent activity and shortcuts to your work. Use <strong>Apps</strong> to open an app, <strong>Forms</strong> to manage individual forms, and <strong>Automations</strong> to build or review flows. In the sidebar, <strong>More tools</strong> includes Import database, Diagrams and the Recycle bin.</P>
              <P>On a phone, the centre <strong>+</strong> in the bottom bar opens <strong>Create app</strong>. To create an individual form, choose <strong>Forms</strong> and use the plus in its header. The top menu opens the rest of the workspace.</P>
              <Figure src="/images/dashboard-demo/desktop-dark.jpg" alt="Home with apps, forms and recent activity" caption="Home in a sample workspace." />
              <H3 id="shortcuts">Keyboard shortcuts</H3>
              <P>On Mac, use Command in place of Ctrl. For navigation shortcuts, move focus out of any text box first.</P>
              <dl className="fl-docs__keys">
                <div><dt><kbd>Ctrl</kbd> + <kbd>K</kbd></dt><dd>Search workspace pages, apps and forms from the main workspace. Use the arrow keys to move, Enter to open and Esc to close.</dd></div>
                <div><dt><kbd>/</kbd></dt><dd>Search these docs, Apps, Forms, Responses or App Studio. In the docs, Enter opens the first result and Esc clears the search.</dd></div>
                <div><dt><kbd>Alt</kbd> + <kbd>1</kbd> to <kbd>6</kbd></dt><dd>Jump between App Studio sections, from Overview to Review &amp; publish. Use Option on Mac.</dd></div>
                <div><dt><kbd>Ctrl</kbd> + <kbd>/</kbd></dt><dd>Show all keyboard shortcuts in the form builder.</dd></div>
                <div><dt><kbd>Ctrl</kbd> + <kbd>S</kbd> or <kbd>P</kbd></dt><dd>Save the form with Ctrl + S or open its preview with Ctrl + P.</dd></div>
                <div><dt><kbd>↑</kbd> <kbd>↓</kbd></dt><dd>Select a field in the builder. Hold Ctrl to move the selected field up or down.</dd></div>
                <div><dt><kbd>Ctrl</kbd> + <kbd>Z</kbd></dt><dd>Undo a builder change. Add Shift to redo it.</dd></div>
              </dl>
            </section>

            <section className="mb-14">
              <H2 id="connect-ai" icon={Plug}>Connect your AI</H2>
              <P>Open <Link to="/connect-ai" className="text-primary-700 dark:text-primary-300 underline underline-offset-4">Connect your AI</Link>. The wizard walks through choosing a connection, testing it and making it your default. You can explore the <Link to="/ai-setup" className="text-primary-700 dark:text-primary-300 underline underline-offset-4">public setup guide</Link> before signing in; the connection wizard requires sign-in.</P>
              <Steps items={[
                <><strong className="text-gray-900 dark:text-white">Choose OAIY or a direct API.</strong> OAIY can connect a Codex account, a provider key or a local model. A direct API connection is configured in this browser and needs a provider that permits browser requests.</>,
                <><strong className="text-gray-900 dark:text-white">Connect and test.</strong> In OAIY, select an AI provider and link your FormLogic account in Connections for access from any device. Choose direct browser pairing only when using OAIY on the same computer. For a direct API, enter the endpoint, model and key in the provider editor and test the connection.</>,
                <><strong className="text-gray-900 dark:text-white">Choose your default.</strong> Finish the wizard and try a small request in the workspace. The selected provider supplies the AI; its own usage limits and charges apply.</>,
              ]} />
              <Figure src="/images/docs/connect-ai.jpg" alt="FormLogic connection wizard offering OAIY Desktop and a direct API provider" caption="Actual connection wizard with a fictional account and no provider connected." />
              <Tip>To use OAIY from another computer or phone, choose <strong>Through my FormLogic account</strong> in the wizard, then link this site in <strong>OAIY → Connections → Linked account</strong>. AI requests travel through the encrypted relay without localhost pairing or port forwarding. Keep OAIY running. Browser pairing is the separate option for direct access on the same computer. For an external AI client, follow <a href="#mcp" className="text-primary-700 dark:text-primary-300 underline underline-offset-4">Build with your AI (MCP)</a>.</Tip>
              <P>Operator-funded Site AI is off by default. Some specialised generation tools still require it and are unavailable when it is off. <GuideLink file="docs/FREE_PLANS_AND_AI_SETUP.md">Connection options, feature coverage and administrator setup</GuideLink>.</P>
            </section>

            <section className="mb-14">
              <H2 id="workspace-chat" icon={MessageSquare}>Workspace chat</H2>
              <P>Use the chat bubble or <strong>Chat</strong> on the phone’s bottom bar to talk to your assistant. If you need a provider, <Link to="/connect-ai">connect your AI</Link> and test it first. The <a href="#interactive-guide">interactive guide</a> has its own controls for tours and help.</P>
              <Steps items={[
                <>Describe one task and name the form or app. For example, “Suggest three questions for a post-event survey.” Press Enter to send or Shift + Enter for a new line.</>,
                <>To work with an existing app, check the target and proposed changes before approving them. When offered, <strong>Ask first</strong> lets you approve or deny actions. <strong>Auto</strong> allows tools to act automatically. The actions available depend on your provider and permissions.</>,
                <>Open <strong>Chat history</strong> to return to a conversation. On wide screens you can dock chat beside your work or float it over the page. Minimise chat to keep working.</>,
              ]} />
              <Tip>If chat can suggest changes but cannot make them, check <Link to="/settings#ai">Settings → AI &amp; devices → AI assistant</Link>. For supported providers you can also <a href="#mcp">connect MCP</a> and choose the access you grant.</Tip>
            </section>

            <section className="mb-14">
              <H2 id="manage-forms" icon={FolderOpen}>Manage forms</H2>
              <P>Open <Link to="/forms">Forms</Link> and search for a form or its app. When browsing without a search, choose <strong>Include app forms</strong> to see them alongside standalone forms. To add a form inside a specific app, open that app’s group and choose <strong>Add app form</strong>.</P>
              <Bullets items={[
                <>Switch between cards and a list. Sort by last modified, name or most responses. Check <strong>Published</strong>, <strong>Drafts</strong> and <strong>Archived</strong> when a form seems missing.</>,
                <>Open a form to edit it, or choose <strong>Responses</strong> or <strong>Analytics</strong> to work with its data. Check the form’s actions menu for renaming, duplicating and sharing.</>,
                <>Use <strong>Reset filters</strong> to widen the search. If you deleted the form, look in the <Link to="/trash">Recycle bin</Link>.</>,
              ]} />
            </section>

            {/* Builder */}
            <section className="mb-14">
              <H2 id="builder" icon={LayoutGrid}>The form builder</H2>
              <P>On a wide screen, the field palette sits to the left of the canvas. Select a field to open its settings on the right. On a phone or with a narrower workspace, use <strong>Add field</strong> to open the picker and <strong>More options</strong> for tools that no longer fit in the header.</P>
              <Figure src="/images/docs/builder.png" alt="Form builder showing the field palette, form canvas and field settings" caption="Select a question to edit its settings." />
              <Bullets items={[
                <>Choose a field type to insert it. Drag its handle or use the <a href="#shortcuts">keyboard shortcuts</a> to reorder it.</>,
                <>Set the label, description and required answers. Use <strong>Validation</strong> for accepted values and <strong>Logic</strong> to show questions conditionally.</>,
                <>Check <strong>Preview</strong> after changing the theme or logic. Use <strong>Version history</strong> in the options menu to see earlier versions.</>,
              ]} />
              <Tip>Self-hosting operators can add JSON files to <C>backend/storage/form-templates/</C> to extend or override the bundled starters. See the <GuideLink file="docs/FORM_TEMPLATES.md">template format and setup</GuideLink>.</Tip>
            </section>

            {/* Field types */}
            <section className="mb-14">
              <H2 id="field-types" icon={ListChecks}>Field types</H2>
              <P>Choose the field that matches the answer you need. Input fields support requiredness and type-specific validation. Display-only, hidden and calculated fields do not have a required toggle.</P>
              <div className="grid sm:grid-cols-2 gap-3 my-5">
                {FIELD_TYPES.map(([name, desc]) => (
                  <div key={name} className="rounded-xl border border-gray-200/80 dark:border-slate-800 bg-white dark:bg-slate-900/40 p-4">
                    <div className="text-[14px] font-semibold text-gray-900 dark:text-white mb-1">{name}</div>
                    <div className="text-[13px] text-gray-500 dark:text-slate-400 leading-relaxed">{desc}</div>
                  </div>
                ))}
              </div>
            </section>

            {/* Logic & validation */}
            <section className="mb-14">
              <H2 id="logic" icon={GitBranch}>Validation &amp; conditional logic</H2>
              <P>Open a field's settings and switch to the <strong className="text-gray-900 dark:text-white">Validation</strong> tab to add rules — minimum / maximum length, a numeric range, or a regular-expression pattern. Rules run both in the browser and on the server, so they can't be bypassed.</P>
              <P>The <strong className="text-gray-900 dark:text-white">Logic</strong> tab lets a field appear only when earlier answers meet a condition. For example, show “Which competitor?” when someone answers “Yes, I switched”. A conditionally hidden input is no longer required, but hiding it does not erase its answer. Supplied values still go through server validation.</P>
              <Tip>For anything beyond simple show/hide — scoring, cross-field checks, or calling another service — use a <a href="#scripts" className="text-primary-600 dark:text-primary-400 underline underline-offset-4">backend script</a>.</Tip>
            </section>

            {/* Theming */}
            <section className="mb-14">
              <H2 id="theming" icon={Palette}>Theming &amp; form styles</H2>
              <P>Choose a visual style right when you create a form — or click <C>Theme</C> anytime in the builder to customize every detail with a live preview:</P>
              <Bullets items={[
                <><strong className="text-gray-900 dark:text-white">8 style presets</strong> — Modern Clean, Clinical Paper (ideal for multi-section medical &amp; intake forms), Elevated Card, Editorial Serif, Midnight Studio, Ocean Glass, Botanical, and High Contrast.</>,
                <><strong className="text-gray-900 dark:text-white">Page surface &amp; header banner</strong> — switch between Clean open canvas, Elevated Card, Structured Paper sheet, or frosted Glass, with Minimal, Accent bar, or full-width Hero headers.</>,
                <><strong className="text-gray-900 dark:text-white">Field inputs, spacing &amp; corners</strong> — pick Outlined, Filled, or Underline inputs; Compact, Comfortable, or Spacious density; Sharp to Large corners; plus Solid, Soft glow, Dot grid, or Fine grid backgrounds.</>,
                <><strong className="text-gray-900 dark:text-white">Colors, typography &amp; branding</strong> — custom accent, page, card, and text colors, crisp font stacks (DM Sans, Plus Jakarta Sans, System Sans, Georgia serif, Monospace), plus a logo and background image.</>,
              ]} />
              <P>To change how questions step through the form, open <C>Settings → Presentation → Presentation mode</C>. Choose <strong>Focused</strong> for one question at a time, <strong>Classic</strong> for all questions / multi-section view, or <strong>Both</strong> to let the respondent switch.</P>

            </section>

            {/* Scripts */}
            <section className="mb-14">
              <H2 id="scripts" icon={Code2}>Backend scripts (onSubmit)</H2>
              <P>Choose <C>Script</C> in the form builder to write an <C>onSubmit(ctx)</C> function that runs <strong className="text-gray-900 dark:text-white">on the server</strong> every time the form is submitted — to validate, score, tag, compute fields, set a status, or call an external API.</P>
              <CodeBlock title="onSubmit — lead scoring">{`function onSubmit(ctx) {
  // Replace these field IDs with those shown in Form Fields.
  // Add a hidden lead_score field to keep the computed result.
  let score = 0;
  if ((Number(ctx.answers.budget) || 0) >= 10000) score += 40;
  if (ctx.answers.role === "decision_maker") score += 30;

  // Store a computed field, a status, and a tag on the response
  ctx.db.setField("lead_score", score);
  ctx.db.setStatus(score >= 50 ? "approved" : "reviewed");
  if (score >= 50) ctx.db.addTag("hot-lead");

  // Reject a submission outright
  if (String(ctx.answers.email || "").toLowerCase().endsWith("@spam.com")) {
    return { reject: true, message: "Please use a work email." };
  }
}`}</CodeBlock>
              <H3 id="ctx-api">What's available on <C>ctx</C></H3>
              <Bullets items={[
                <><C>ctx.answers.fieldId</C> — every submitted answer.</>,
                <><C>ctx.db.getField(name)</C> — read a field from the record (a submitted answer, or one this script set).</>,
                <><C>ctx.db.setField(name, value)</C>, <C>ctx.db.setStatus(status)</C>, <C>ctx.db.addTag(tag)</C> — write computed data back to the response.</>,
                <><C>ctx.utils.now()</C>, <C>ctx.utils.uuid()</C>, <C>ctx.utils.hash(str)</C>, <C>ctx.utils.formatDate(...)</C> — helpers.</>,
                <><C>ctx.http.post(url, data, opts)</C> / <C>get</C> / <C>put</C> … — call external APIs (e.g. a webhook or CRM).</>,
                <><C>ctx.meta.ip</C>, <C>ctx.meta.formId</C>, <C>ctx.meta.responseId</C> — submission metadata.</>,
              ]} />
              <P>You don't have to write it from scratch. The Script editor includes:</P>
              <Bullets items={[
                <><strong className="text-gray-900 dark:text-white">Starter script</strong> — generates a working example using your form's real field IDs.</>,
                <><strong className="text-gray-900 dark:text-white">AI assistance</strong> — use the connected chat to help write the script. A separate AI Generate tab is available only when that generation route is enabled and chat AI is unavailable.</>,
                <><strong className="text-gray-900 dark:text-white">Run Test</strong> — use sample answers without saving a FormLogic response and inspect the computed result. HTTP calls still execute, so use test endpoints.</>,
                <>An <strong className="text-gray-900 dark:text-white">API Reference</strong> tab with every function, and a <strong className="text-gray-900 dark:text-white">Form Fields</strong> tab listing your field IDs.</>,
              ]} />

              <Tip>Scripts run in a sandbox with instruction, time and memory limits and no filesystem access. <C>ctx.http</C> and <C>ctx.db</C> are synchronous: call them directly, without <C>async</C>/<C>await</C>. If the script fails or times out, the submission is not saved. Fix the script or runtime problem, test it and retry the submission. An intentional rejection also prevents saving and returns your rejection message.</Tip>
            </section>

            {/* Publishing */}
            <section className="mb-14">
              <H2 id="publishing" icon={Share2}>Publishing &amp; sharing</H2>
              <Steps items={[
                <>Save the form to your account and choose <strong>Publish</strong>. Publishing a browser-local form only makes it available on that device.</>,
                <>Open <strong>Share</strong> to copy the public URL or get the embed code for a website. On a narrow screen, look under <strong>More options</strong>.</>,
                <>Test the public link before sharing it. Changes to a published hosted form go live when they autosave. You can close the form or change the response limit in <strong>Settings</strong>.</>,
              ]} />
              <Figure src="/images/docs/public-form.png" alt="A published form as it appears to a visitor" caption="Open the public link to test what visitors can submit." />
              <Tip>Uploads are private by default. Access requires the owner, an app member with the relevant response permission, or a short-lived per-file receipt token for a standalone submission. Publishing a form does not make its uploads public. Explicitly configured public-record screens can expose selected file fields, so review those settings before sharing.</Tip>
            </section>

            {/* Responses */}
            <section className="mb-14">
              <H2 id="responses" icon={Inbox}>Collecting &amp; viewing responses</H2>
              <P>In <Link to="/forms">Forms</Link>, choose <strong>Responses</strong> for the form you want to review. On wide screens, select a row in the table. On a phone, open the response card. The detail view includes the full answers, files, tags and status.</P>
              <Figure src="/images/docs/responses.jpg" alt="Responses with search, submission dates, status filters and individual answers" caption="Narrow the list before opening a record or exporting a selection." />
              <Bullets items={[
                <>Search answers, tags or a response ID. Combine the search with a status and a submission date. Dates follow your device’s time zone.</>,
                <>Sort by submission date or, where available, completion time. Open an individual response to review it. Use the edit or delete action for the specific record you intend to change.</>,
                <>Switch to <a href="#analytics">Analytics</a> to inspect trends. Returning to the list keeps your filters while you stay on the same form.</>,
              ]} />

            </section>

            {/* Exporting & Importing */}
            <section className="mb-14">
              <H2 id="exporting" icon={Download}>Importing &amp; exporting your data</H2>
              <P>In the sidebar choose <strong>More tools → <Link to="/import">Import database</Link></strong>, or select <strong>Import from database</strong> on the Create app screen. You can turn MySQL, PostgreSQL, SQL Server, SQLite, Oracle or Prisma schemas into linked forms.</P>
              <Bullets items={[
                <><strong className="text-gray-900 dark:text-white">Strictly local schema &amp; connections</strong> — paste or drop <C>.sql</C>, <C>.sqlite / .db</C>, <C>.prisma</C>, <C>.csv</C>, <C>.json</C>, or <C>.zip</C> dumps parsed in your browser, or connect through a tiny local <C>127.0.0.1</C> loopback bridge (with live database browser and MSSQL Windows Integrated Auth) so database credentials never touch FormLogic&apos;s server.</>,
                <><strong className="text-gray-900 dark:text-white">Automatic CRUD generation &amp; FK select boxes</strong> — tables become CRUD forms, explicit and auto-matched foreign keys become searchable <C>linked_record</C> select boxes (editable across live apps and workspace responses), and existing rows upload in pauseable batches (parents first, with Pass-2 linking for self-referencing tables).</>,
              ]} />
              <H3 id="export-responses">Export all responses or just the filtered rows</H3>
              <P>To download a subset, apply the search, date and status filters in <strong>Responses</strong>. Choose <strong>Export → Filtered CSV</strong> and check the record count. This includes matches across pages.</P>
              <P>For a full export of a hosted form, use <strong>Export</strong> in Responses or Analytics. Choose a spreadsheet (.csv), a data file (.json) for another program or the form database (.sqlite). Changing the chart range does not limit a full export.</P>
              <Tip>For a private form, unlock your vault and use the decrypted spreadsheet option in Responses. The SQLite download stays encrypted. Analytics cannot export the decrypted answers.</Tip>
            </section>

            {/* Analytics */}
            <section className="mb-14">
              <H2 id="analytics" icon={BarChart3}>Analytics</H2>
              <P>Open <strong>Analytics</strong> from Forms or from the response list. For hosted forms, views count visits and completion measures the share of starts that led to submissions.</P>
              <Steps items={[
                <>Under <strong>Responses over time</strong>, choose 7, 14 or 30 days. The total next to the chart reflects that range.</>,
                <>Choose <strong>Show data table</strong> to compare daily counts. Select a day with submissions to see that day’s responses, or use <strong>View responses</strong> with the range total to open the whole period.</>,
                <>Review the field breakdowns and recent responses below. A sample notice tells you how many recent responses the breakdowns use. Private forms keep encrypted answers out of these breakdowns.</>,
              ]} />
              <Figure src="/images/docs/analytics.jpg" alt="Analytics with response totals and a chart of daily submissions" caption="Use the chart for trends and the data table for individual days." />

            </section>

            {/* API access */}
            <section className="mb-14">
              <H2 id="api" icon={Terminal}>API access</H2>
              <P>Use the REST API for hosted forms. With the right permissions you can submit, read and manage responses from another application. A submission runs server validation, calculated fields and the form’s backend script.</P>
              <P>Create a key, then send it as a Bearer token on every request:</P>
              <Steps items={[
                <>Open <Link to="/settings#api-keys">Settings → Security → API keys</Link> and choose <strong>Create API key</strong>.</>,
                <>Choose its <strong className="text-gray-900 dark:text-white">scopes</strong> (grant only what's needed), and optionally restrict it to specific forms or set an expiry. A key restricted to forms reaches those forms and no other part of the API.</>,
                <>Copy the key (<C>flk_…</C>) — it's shown <strong className="text-gray-900 dark:text-white">once</strong> and stored hashed. Keep it secret.</>,
              ]} />
              <CodeBlock title="submit a response — runs validation + the onSubmit script">{`curl -X POST https://<your-api-host>/api/v1/forms/FORM_ID/responses \\
  -H "Authorization: Bearer flk_xxx" \\
  -H "Content-Type: application/json" \\
  -d '{ "answers": { "full_name": "Ada", "score": 80 } }'

# 201 → { "response": { "status": "approved", "tags": ["high-score"],
#          "answers": { "full_name": "Ada", "score": 80, "grade": 160 } } }
# rejected by the script → 422 { "rejected": true, "message": "..." }`}</CodeBlock>
              <P>What you can do — each route needs a matching scope:</P>
              <ul className="space-y-1.5 text-gray-600 dark:text-slate-300 list-disc pl-5 my-4">
                <li><strong className="text-gray-900 dark:text-white">Forms</strong> — list forms, read a form and its fields (<C>forms:read</C>)</li>
                <li><strong className="text-gray-900 dark:text-white">Responses</strong> — submit single or in batches (<C>responses:write</C>), list/read (<C>responses:read</C>), update/delete (<C>responses:manage</C>)</li>
                <li><strong className="text-gray-900 dark:text-white">Analytics</strong> — the per-form funnel and field breakdowns (<C>responses:read</C>)</li>
                <li><strong className="text-gray-900 dark:text-white">Webhooks</strong> — list (<C>webhooks:read</C>), create/update/delete (<C>webhooks:write</C>)</li>
                <li><strong className="text-gray-900 dark:text-white">Hosted app backends</strong> — list invokable apps (<C>GET /api/v1/apps</C>), invoke a backend route (<C>POST /api/v1/apps/&lt;slug&gt;/invoke</C>), or call REST routes directly (<C>ANY /api/v1/apps/&lt;slug&gt;/routes/&lt;path&gt;</C>) with <C>apps:invoke</C>. Published apps that enable public API mode also serve <C>/api/public/apps/&lt;slug&gt;/routes/&lt;path&gt;</C> under their own CORS, method/path, and rate-limit policy.</li>
                <li><strong className="text-gray-900 dark:text-white">Programmatic flows</strong> — run or enqueue an enabled flow with <C>POST /api/v1/flows/&lt;flowId&gt;/run</C> or <C>POST /api/v1/apps/&lt;slug&gt;/flows/&lt;flowSlug&gt;/run</C> (<C>flows:run</C>), plus <C>flows:read</C>/<C>flows:write</C> for headless OAIY runtimes.</li>
              </ul>
              <CodeBlock title="call a hosted app backend or trigger a flow via API key">{`# Direct REST passthrough into a hosted SoftN/PHP/Rust/JS/Python app backend
curl -X POST https://<your-api-host>/api/v1/apps/pottery-studio/routes/api/bookings \\
  -H "Authorization: Bearer flk_xxx" \\
  -H "Content-Type: application/json" \\
  -d '{ "student": "Ada", "classId": "wheel-101" }'

# Trigger an owned automation flow by app slug and flow slug
curl -X POST https://<your-api-host>/api/v1/apps/pottery-studio/flows/confirm-booking/run \\
  -H "Authorization: Bearer flk_xxx" \\
  -H "Content-Type: application/json" \\
  -d '{ "inputs": { "bookingId": "bk_42" } }'`}</CodeBlock>
              <Tip>A key only reaches permitted resources and uses the base URL <C>https://&lt;your-api-host&gt;/api/v1</C>. Keep long-lived keys on a trusted server. Hosted clients use an authenticated bridge instead of embedding keys. <GuideLink file="docs/API.md">REST endpoint reference and examples</GuideLink>.</Tip>
            </section>

            {/* MCP */}
            <section className="mb-14">
              <H2 id="mcp" icon={Plug}>Build with your AI (MCP)</H2>
              <P>To use MCP in FormLogic’s own Create app chat, choose <C>Connect MCP</C>, review the access you want to grant, and choose <C>Use in workspace chat</C>. Tool-capable Site AI and compatible custom providers can use this connection. Custom providers also need workspace tools enabled in AI settings.</P>
              <P>Connect an AI client that supports remote HTTP <strong className="text-gray-900 dark:text-white">MCP</strong> (Model Context Protocol) to create and edit forms, screens, dashboards, reports, flows and hosted app projects. Every connection is scoped and revocable. The client can only use tools granted by your token and account permissions.</P>
              <H3 id="mcp-oauth">Connect with OAuth</H3>
              <Steps items={[
                <>Open <Link to="/settings#mcp">Settings → AI &amp; devices → External AI access</Link>. Choose <strong>Manage AI connections</strong> and copy your MCP URL, usually <C>https://&lt;your-host&gt;/api/mcp</C>.</>,
                <>Add that URL as a remote MCP server in your AI client and choose OAuth if the client supports it.</>,
                <>Your browser opens FormLogic&apos;s consent page: check who&apos;s asking, optionally <strong className="text-gray-900 dark:text-white">limit the connection to one app</strong>, and approve.</>,
              ]} />
              <H3 id="mcp-token">Or generate a manual token (other clients)</H3>
              <P>Select <strong>Manage AI connections</strong> in Settings, or open <strong>More app actions → Connect an AI</strong> on the Apps page. For one app, use <strong>Manage → Connect an AI</strong> in its settings. Choose <strong>Generate connection</strong> and use the supplied details in your client. The example below shows a URL and bearer token.</P>
              <CodeBlock title="client config — add as a remote/HTTP MCP server">{`{
  "mcpServers": {
    "formlogic": {
      "url": "https://<your-api-host>/api/mcp",
      "headers": { "Authorization": "Bearer flm_xxx" }
    }
  }
}`}</CodeBlock>
              <P>Connections are deliberately short-lived — a <strong className="text-gray-900 dark:text-white">1-hour</strong> expiry (OAuth clients refresh silently), a <strong className="text-gray-900 dark:text-white">15-minute</strong> idle timeout for manual tokens, and one-click revoke. Tokens are stored hashed and shown only once.</P>
              <P>Tokens carry <strong className="text-gray-900 dark:text-white">scopes</strong>. The default &quot;builder&quot; token can manage apps, forms, and screens — but <strong className="text-gray-900 dark:text-white">cannot read submission data</strong> (<C>responses:read</C> is opt-in). Tools the AI can call:</P>
              <ul className="space-y-1.5 text-gray-600 dark:text-slate-300 list-disc pl-5 my-4">
                <li><strong className="text-gray-900 dark:text-white">Forms</strong> — <C>list_forms</C>, <C>get_form</C>, <C>create_form</C>, <C>update_form</C> (fields, onSubmit script, custom screen)</li>
                <li><strong className="text-gray-900 dark:text-white">Apps</strong> — <C>list_apps</C>, <C>create_app</C>, <C>update_app</C> (name, slug, publish), <C>add_form_to_app</C>, <C>set_app_home</C> (a no-code widget dashboard, or a custom code screen)</li>
                <li><strong className="text-gray-900 dark:text-white">Reports</strong> — <C>create_report</C> (charts, KPIs, tables) and <C>create_document</C> (exportable PDF pages)</li>
                <li><strong className="text-gray-900 dark:text-white">Responses</strong> — <C>list_responses</C> (only with the <C>responses:read</C> scope)</li>
                <li><strong className="text-gray-900 dark:text-white">Hosted apps</strong> — <C>get_workspace_template</C>, <C>get_app_project</C>, <C>publish_app_project</C> and <C>compose_apps</C>. Native apps use <C>get_native_app_template</C>, <C>get_native_app_project</C>, <C>publish_native_app_project</C>, <C>update_native_app_files</C> and <C>list_native_app_records</C>, and go back to an earlier version with <C>list_native_app_versions</C>, <C>get_native_app_version</C> and <C>restore_native_app_version</C></li>
                <li><strong className="text-gray-900 dark:text-white">Aokie and roles</strong> — install a starter, create app roles and set form permissions and reviewed connector grants</li>
                <li><strong className="text-gray-900 dark:text-white">OAIY</strong> — <C>desktop_status</C> and <C>connector_command</C> operate approved connectors, including the Aokie phone bridge; command access is off by default</li>
              </ul>
              <Tip>Start with app-scoped access and grant only the capabilities needed. Read the current project and version before replacing it. Signup, email verification, OAuth consent and native device pairing still require the person using the account; MCP does not bypass them.</Tip>
              <H3 id="mcp-public">Zero-account public form filling &amp; in-MCP login</H3>
              <P>Anyone filling out a published standalone form — including multi-section medical or intake forms with <C>Save .json</C> / <C>Load .json</C> progress — can connect an AI assistant directly to <C>https://&lt;your-host&gt;/api/mcp/forms/&lt;formId&gt;</C> (or <C>/api/mcp/public</C>) <strong className="text-gray-900 dark:text-white">without creating a FormLogic account</strong>. The AI can inspect sections (<C>get_public_form</C>), check partial progress (<C>validate_form_answers</C>), save a reviewable draft link &amp; portable <C>.json</C> (<C>save_form_draft</C>), or submit once confirmed (<C>submit_public_form</C>).</P>
              <P>If the user wants the AI to sign in to their FormLogic account from inside an MCP session, the AI calls <C>start_mcp_login</C>, gives the user the <C>/oauth/device?code=XXXX-XXXX</C> approval link, and then exchanges the approved code via <C>complete_mcp_login</C> for a scoped <C>flm_oauth_…</C> Bearer token.</P>
              <P><GuideLink file="docs/MCP.md">MCP setup, scopes and tool reference</GuideLink> · <Link to="/ai-setup" className="text-primary-700 dark:text-primary-300 underline">Guided setup</Link> · <a href="/llms.txt" className="text-primary-700 dark:text-primary-300 underline">Machine-readable starting point</a></P>
            </section>

            {/* Plans and AI setup */}
            <section className="mb-14">
              <H2 id="cloud" icon={Cloud}>Free access &amp; optional support</H2>
              <P>FormLogic is free. Create forms, apps and automations with the visual builders, and bring your own AI when you want an assistant. Your AI provider may charge separately.</P>
              <Steps items={[
                <>Open <Link to="/connect-ai" className="text-primary-700 dark:text-primary-300 underline underline-offset-4">Connect your AI</Link> and choose OAIY desktop or your own API provider.</>,
                <>For OAIY, use its Getting started guide to sign in with Codex, add a provider key, or start a local model. Link your FormLogic account for remote access, or approve the pairing code for direct access on the same computer.</>,
                <>For a direct API, save and test your provider in this browser. Select it as your default in the final wizard step.</>,
                <>Open <Link to="/billing">Cloud &amp; billing</Link> from Settings or your account menu. If your site offers paid support, it is optional and prepaid, with no automatic renewal.</>,
                <>Administrators can edit plan names, descriptions and prices in <C>Admin → Platform → Plans &amp; AI</C>. PayPal credentials alone never enable checkout. Free access continues regardless of support expiry.</>,
              ]} />
            </section>

            {/* Apps */}
            <section className="mb-14">
              <H2 id="apps" icon={Boxes}>Apps &amp; permissions</H2>
              <P>Open <Link to="/apps/new">Create app</Link> in the workspace or use the centre plus button on your phone. If you see the AI prompt, select <strong>Choose a starter</strong> to open the manual options.</P>
              <Bullets items={[
                <><Link to="/apps/new?type=forms">Forms app</Link> collects and manages records. Enter a name and choose <strong>Create and add a form</strong> or <strong>Create and open workspace</strong>.</>,
                <><Link to="/apps/new?type=web">Web app</Link> opens a Vanilla JS, React or Vue starter in Studio or Builder. See <a href="#web-starters">editable web apps</a>.</>,
                <><Link to="/apps/new?type=upload">Upload ZIP / SoftN</Link> accepts an existing project. For a site you already built, see <a href="#javascript-apps">website uploads</a>.</>,
              ]} />
              <H3 id="app-studio">Find and manage an app</H3>
              <P>In <Link to="/apps">Apps</Link>, search by name, address or template. Select <strong>Filters</strong> to narrow the list by status, your access or <strong>Starred only</strong>. The app name opens the workspace for owners. Use <strong>Open live app</strong> to see the published version.</P>
              <P>For a forms app, the <strong>App contents</strong> links on Overview open the relevant tools. Choose <strong>Forms</strong> for Data &amp; forms, <strong>Records</strong> for submitted records, <strong>Screens</strong> for the member experience or <strong>Automations</strong> to connect a flow.</P>
              <Figure src="/images/docs/app-studio-steps.jpg" alt="App contents with links to Forms, Records, Screens, Automations, Members and Publishing" caption="Use App contents to jump to a specific part of the app." />
              <P>Choose <strong>Members</strong> to open Users &amp; roles. Set permissions for each form and invite people. Choose <strong>Publishing</strong> to open Review &amp; publish and resolve any checks before sharing the address.</P>
              <H3 id="app-dashboards">No-code dashboards</H3>
              <P>Use a widget dashboard as an app home or form section. Add KPIs, charts, tables and recent-record lists backed by your forms. Click <C>Edit dashboard</C> to rearrange, resize or configure widgets. For an editable app interface that opens the same tools, use <a href="#hosted-apps" className="text-primary-700 dark:text-primary-300 underline underline-offset-4">Create connected dashboard</a>.</P>

              <P>You can also customise an app with these tools.</P>
              <Bullets items={[
                <><strong className="text-gray-900 dark:text-white">Reports</strong> — build cross-form queries (bar, pie, KPI, table) and export them to PDF, with no SQL to write.</>,
                <><strong className="text-gray-900 dark:text-white">Custom screens</strong> — for total control, drop in a sandboxed HTML/CSS/JS screen (hand-written or AI-generated) as an app home or a form section — the same SDK powers public form links and embeds.</>,
                <><strong className="text-gray-900 dark:text-white">Custom domains</strong> — connect your own domain in <C>App Settings → Domains</C> (or the SoftN workspace <C>Domains</C> tab) with automatic verification and direct-app or portal mode.</>,
              ]} />
              <Tip>Adding the same form to another app shares its records; it does not copy them. Review roles in each app. <GuideLink file="docs/ONE_BACKEND_MANY_PORTALS.md">One backend, many portals</GuideLink>.</Tip>
            </section>

            <section className="mb-14">
              <H2 id="hosted-apps" icon={Code2}>Host an editable app</H2>
              <P>Build a SoftN or web app in FormLogic or upload a ZIP. An editable project includes its source and manifest (supporting SoftN <C>.logic</C>, JavaScript, React, Vue, PHP, Rust or Python backends). A website build includes <C>index.html</C> and the browser-ready files it uses. Both can have private API routes and a SQLite database.</P>
              <nav aria-label="App hosting guides" className="fl-docs__jumps">
                <a href="#web-starters">Editable projects</a>
                <a href="#javascript-apps">Website ZIPs</a>
                <a href="#shared-sqlite">Shared databases</a>
                <a href="#host-a-backend">Backend hosting</a>
                <a href="#record-flows">Record triggers</a>
              </nav>
              <H3 id="web-starters">Build or import an editable web app</H3>
              <P>The app’s workspace brings together its preview, source, records, members and publication settings. History keeps earlier published versions. Restoring one preserves the app’s records.</P>
              <Steps items={[
                <>In <Link to="/apps/new?type=web">Create app → Web app</Link>, choose Vanilla JS, React or Vue and select <strong>Open in Studio</strong> for source editing or <strong>Open in Builder</strong> for visual editing. For an existing project, choose <strong>Upload ZIP / SoftN</strong>.</>,
                <><C>Edit</C> shows the app running at desktop or phone width. Describe a change for AI Studio, edit it visually, edit the source code, upload a new version or download it. Until you publish, only you can open it, and each change you keep is installed at once.</>,
                <><C>Data</C> lists every table the app keeps: add, edit and delete records, and the app sees the changes at once. To add a table or a column, ask AI Studio.</>,
                <><C>Settings</C> chooses who can use it (only people you invite, or anyone with the link) and whether it opens at the app&apos;s address. Then <C>Publish</C>. Once it is live, changes wait as a draft until you choose <C>Publish changes</C>.</>,
              ]} />
              <Figure src="/images/docs/softn-app-page.jpg" alt="Studio jobs running in a web app preview beside the visual editor and source editor controls" caption="Use Edit to preview the app or open its source. Studio jobs is a fictional example." />
              <P><C>Edit the source code</C> opens every file of the app in one editor: its pages, logic, styles, backend and database changes in a list, grouped by what they are for, beside the file that is open. Changes are kept as a draft until you choose <C>Save changes</C>.</P>
              <Figure src="/images/docs/softn-source-editor.jpg" alt="Source code: the app’s files listed under Pages, Logic, Styles, Backend, Database changes and Project, with index.html open in the editor" caption="Source code: every file of the app beside the editor." />
              <Tip>With a supported AI connection, use <strong>Create with AI</strong> to describe a project. Try “Build a recipe box with favourites and a shopping list.” Review the proposed changes and preview the result before publishing.</Tip>
              <H3 id="javascript-apps">Host a web app you have already built</H3>
              <P>For plain JavaScript, zip your HTML, scripts, styles and assets together. For React, Vue or another framework that uses a build step, build locally and zip the contents of <C>dist</C> or <C>build</C>. Include <C>index.html</C> and use local copies of your dependencies. FormLogic serves these files as uploaded. Keep the original framework project for future builds.</P>
              <Steps items={[
                <>Choose <Link to="/apps/new?type=upload">Create app → Upload ZIP / SoftN</Link>. Select the ZIP containing <C>index.html</C> and review its files before creating the app.</>,
                <>The app opens on its own page, running. <C>Upload a new build (.zip)</C> replaces its files and keeps its backend and records; <C>Edit the backend code</C> opens its API routes, server code and database changes in the editor.</>,
                <>In <C>Settings</C>, choose who can use it, then <C>Publish</C>. Visitors open it at <C>/app/&lt;its address&gt;</C>, or at a domain you connect.</>,
              ]} />
              <Figure src="/images/docs/javascript-app-create.jpg" alt="Create app with the Pottery classes ZIP selected for upload" caption="Review the ZIP and its backend before creating the app." />
              <Figure src="/images/docs/pottery-live-home.jpg" alt="Live embedded Kiln & Wheel Pottery Studio SoftN app running directly on the FormLogic homepage with a real SQLite backend" caption="A live embedded FormLogic app (Kiln & Wheel Pottery Studio) backed by an isolated real SQLite database." />
              <P>In a website build, <C>fetch(&apos;/api/…&apos;)</C> reaches the app’s own backend and a path such as <C>/assets/app.js</C> loads from its files. FormLogic keeps local storage separate for each visitor and app. To use an external API or font service, add its origin under <C>Settings → Outside sites</C>. Hash routing works across supported browsers, including Safari. <GuideLink file="docs/JAVASCRIPT_APPS.md">Website hosting and browser limits</GuideLink>.</P>

              <H3 id="shared-sqlite">Shared SQLite databases and admin panels</H3>
              <P>Use a shared database when edits in a form and an app should update the same records. The setup depends on which one you already have.</P>
              <Bullets items={[
                <><strong>Start with a forms app.</strong> Open <strong>Data &amp; forms</strong> in App Studio or <strong>Manage</strong> in app settings. Select <strong>Enable Unified SQLite Database</strong> to create tables from the forms. You can then connect a SoftN app or an API backend.</>,
                <><strong>Start with a hosted SoftN app.</strong> On Overview or Data, select <strong>Build Admin Panel (CRUD)</strong>. Select the tables you want to manage and review the generated forms and dashboard.</>,
                <><strong>Share the database.</strong> Link another SoftN app or add an API backend. Use <a href="#api">scoped API keys</a> to call its routes from an external service.</>,
              ]} />
              <Figure src="/images/docs/unified-sqlite-db.jpg" alt="Unified SQLite database settings and tables shared with a SoftN app" caption="Enable sharing in the forms app that owns the data." />
              <Figure src="/images/docs/admin-crud-builder.jpg" alt="Admin panel builder with selectable database tables and row counts" caption="Select only the tables the admin panel needs." />
              <H3 id="app-forms">Use your existing forms and records</H3>
              <Steps items={[
                <>Open your app&apos;s <C>App Studio → Screens</C> and choose <C>Create connected dashboard</C>.</>,
                <>Preview the starter. It lists the app&apos;s forms and tools, reads permitted recent records and opens existing form screens.</>,
                <>Choose <C>Use as app home</C> when ready. The original home is retained so you can restore it.</>,
                <>Use <C>Download starter</C> to edit the portable client further. Existing chart widgets are not automatically converted into this starter.</>,
              ]} />
              <H3 id="custom-screens">Build custom screens and private actions</H3>
              <Steps items={[
                <>In <C>Screens → App hosting</C>, start from the working notes project or import a client project ZIP. Review the imported interface and its backend requirements.</>,
                <>Define named private actions with <C>onRequest(ctx)</C>. Set each action&apos;s access to owner or member and its database mode to read or write.</>,
                <>Use the client call in the notes starter to invoke the action by name. FormLogic supplies the signed-in session.</>,
                <>Publish the project and preview it. Publish the parent app and give members access separately before sharing it with them.</>,
              ]} />
              <P>Private actions use bounded <C>ctx.db.get</C>, <C>list</C>, <C>put</C> and <C>remove</C> operations inside a transaction. They do not expose arbitrary SQL or network access. A member action must check <C>ctx.user.id</C> itself when records need finer ownership rules.</P>
              <Tip><strong>Choose the right export.</strong> Download client contains public interface files. Save project copy includes private action source. Download database includes the deployment and records. Downloaded clients need a compatible authenticated FormLogic host for live records; they contain neither credentials nor an offline database.</Tip>
              <H3 id="host-a-backend">Host an existing app with its own backend</H3>
              <P>Under <strong>Screens → Hosting &amp; app tools</strong>, choose <strong>Backend code</strong> or <strong>Database records</strong> for an installed native app. Backend edits publish a new source version while preserving the app’s SQLite records.</P>
              <P>Use <C>Screens → Hosting &amp; app tools → Native app hosting</C> for a complete app with private <C>.logic</C> handlers and SQLite migrations. Its backend runs on FormLogic&apos;s bundled <C>softn-runner</C> (executing ZIPP logic inside Wasmtime, with optional Node fallback), the Source tab lists every file of the project beside a highlighted editor, and the Records tab shows the same database used by the app. For a standalone web app, choose <C>Edit → Source code</C> to open the same editor.</P>
              <Steps items={[
                <>Import the project ZIP and review its interface, backend and migrations before installing.</>,
                <>Keep the app&apos;s own sign-in, or require FormLogic membership and configure registration in <C>Users &amp; roles</C>. Project administration remains separate from visitor accounts.</>,
                <>Choose <C>Use this app as the website home</C> to open it at the normal app address. Connected domains in direct-app mode use this entry point after publication.</>,
                <>Edit source in Screens and Backend, and browse its SQLite tables in Records. Open Visual Builder for layout changes, or AI Studio for source and AI editing, including on mobile. Studio uses your FormLogic AI settings. Review changes returns a draft; publish it when ready. Download editable project keeps a portable copy.</>,
              ]} />
              <H3 id="edit-backend">Edit the interface and its backend</H3>
              <P><C>Source</C> lists every file of the project beside the editor, grouped by what it is for: pages, logic, styles, the backend and its database changes. It highlights interface tags, client logic, styles, private <C>.logic</C> files and SQL, with line numbers, wrapping, light/dark themes and <C>Ctrl/Cmd+F</C> search. A database change that has already run is read-only; <C>New database change</C> adds the next one. Switch files without losing your draft, then choose <C>Publish changes</C>. Existing records are preserved.</P>
              <Figure src="/images/docs/native-backend.jpg" alt="Native app hosting with the backend code open, syntax-highlighted, and Publish changes" caption="Private backend source in the running app. Fictional Service desk project; select any screenshot to open it full size." />
              <P><C>Open Visual Builder</C> edits layouts and components. <C>Open AI Studio</C> provides source and AI tools using your FormLogic AI settings. Choose <C>Review changes</C> to bring edits back into a draft, then publish. Builder is best on a larger screen; use Studio or the Source tab on mobile. Publish and open the hosted app to test its backend; an editor preview does not run the hosted database.</P>
              <Figure src="/images/docs/native-screens.jpg" alt="A page open in the source editor: highlighted interface markup and client logic together" caption="Interface and client logic stay together in the editable project." />
              <H3 id="record-flows">Run a flow when a record changes</H3>
              <P>In <C>Automations → Connect database event</C>, choose a table, a created/updated/deleted change, and a flow. For a signup flow, choose the table where the app creates verified users. The flow receives <C>record</C>, <C>table</C> and <C>operation</C> inputs. Use the trigger editor for conditions, such as checking that an account is verified.</P>
              <P>Only future committed changes on enabled flows and triggers are captured. Failed or rolled-back writes do not trigger a flow. Record previews omit common secret fields and shorten long values. Keep OAIY connected for unattended execution, or open the app’s authenticated FormLogic member runtime. Run history shows whether work is queued or completed.</P>
              <H3 id="app-uploads">Page URLs, uploads, debugging and SEO</H3>
              <ul className="list-disc pl-5 space-y-2 text-sm text-gray-600 dark:text-slate-300 mb-4">
                <li><strong className="text-gray-900 dark:text-white">Clean URL bar paths</strong> — navigating between pages inside a SoftN or hosted JavaScript app updates the address bar directly (for example <C>https://mysite.com/about.html</C> or <C>/app/&lt;slug&gt;/about.html</C>) with browser Back/Forward support and direct reload onto that exact page.</li>
                <li><strong className="text-gray-900 dark:text-white">Sandboxed app file uploads &amp; Files panel</strong> — open the <C>Files</C> section in a SoftN workspace to configure who may upload (<C>Disabled</C>, <C>Owner</C>, <C>Members</C>, or <C>Anyone</C>), per-file &amp; total storage quotas, allowed file categories, and optional quarantine review. Files are verified by magic bytes, stripped of executable/double extensions (<C>.php</C>, <C>.js</C>, <C>.html</C>, <C>.svg</C>), stored outside the webroot under UUID names, and served with <C>nosniff</C> and <C>CSP: default-src &apos;none&apos;; sandbox</C>. Apps upload via <C>formlogic.upload(file)</C> or <C>POST /api/_uploads</C>.</li>
                <li><strong className="text-gray-900 dark:text-white">Source-mapped error line numbers &amp; Debug Console</strong> — script and runtime errors report the real source filename, line and column number (<C>about.html:42:7</C>), a 3-line code frame, and stack trace directly to the browser&apos;s DevTools console and the live <C>Debug Console</C> drawer beneath your workspace preview.</li>
                <li><strong className="text-gray-900 dark:text-white">Search engine indexing &amp; SEO</strong> — published public SoftN apps automatically expose per-page <C>&lt;title&gt;</C>, <C>&lt;meta name=&quot;description&quot;&gt;</C>, <C>&lt;link rel=&quot;canonical&quot;&gt;</C>, OpenGraph/Twitter tags, JSON-LD structured data, a script-free crawlable HTML snapshot with real page links, <C>/sitemap.xml</C> (or <C>/app/&lt;slug&gt;/sitemap.xml</C>), and <C>/robots.txt</C>. Manage indexing controls and inspect discovered pages under <C>Domains → Search Engines &amp; Crawlable Pages (SEO)</C>. Draft and members-only apps are always kept <C>noindex, nofollow</C>.</li>
              </ul>
              <Tip>Native hosting requires the prepared <C>softn-runner</C> (or Node fallback) runtime and the <C>bin/native-record-dispatch.php</C> recovery worker for interrupted deliveries. Importing does not configure SMS delivery, photo uploads, public DNS or HTTPS, and does not publish the parent app. Downloaded projects exclude database records and server credentials.</Tip>
              <P>Local app storage, hosted app databases and existing form response databases are separate. Importing a client does not migrate its records or automatically wire local forms to backend actions. <GuideLink file="docs/HOSTED_APPS.md">Hosting API, examples, limits and backups</GuideLink> · <GuideLink file="docs/CONNECTED_APPS.md">Connected dashboard guide</GuideLink>.</P>
            </section>

            <section className="mb-14">
              <H2 id="native-records" icon={Inbox}>Manage app database records</H2>
              <P>In App Studio, open <strong>Data &amp; forms</strong> and choose a native table. In a hosted web app, choose a table in <strong>Data</strong>. As the owner you can manage the SQLite database the app uses. To review individual form submissions, see <a href="#responses">Responses</a>.</P>
              <Steps items={[
                <>Choose a table. Browse its rows 25 to a page (or 50, 100 or 250), search every column or add a filter, and open a row by its key.</>,
                <>Select <C>Add row</C> to create an entry. Enter required fields and leave automatic IDs and defaults to the database. <C>No value (NULL)</C> is different from empty text. The new row opens beside the others once it is added.</>,
                <>Open a row and choose <C>Edit</C> to load full field values and <C>Save changes</C>, or double-click a cell to change one value in place. Primary keys remain unchanged. If the row changed while you were editing, close the editor and refresh before trying again.</>,
                <>Inside the editor, choose <C>Delete row</C> and review the confirmation. Database relationships may also delete dependent rows.</>,
              ]} />
              <Figure src="/images/docs/native-records.jpg" alt="The Records tab: the app’s tables beside the rows of one, with search, Add filter, Add row and three fictional service requests" caption="Browse and maintain the app’s real SQLite records from FormLogic." />
              <Tip>Owner edits save directly to SQLite and queue connected record automations. Database constraints apply, but these controls do not call the app’s backend validation functions. Use the app itself when those business rules are required.</Tip>
              <P>List cells preview up to 400 characters. Editing loads full text up to 100 KB per field. Secret columns stay hidden; binary and generated fields remain read-only. Existing records need a complete visible primary key for editing or deletion. If creation requires private or binary fields, create the record through the app.</P>
              <div className="hidden sm:block"><Figure src="/images/docs/native-record-editor.jpg" alt="The owner editing one app database row" caption="Check the record key before saving changes." /></div>
              <div className="mx-auto max-w-sm sm:hidden"><Figure src="/images/docs/native-record-editor-mobile.jpg" alt="Mobile row editor with a read-only ID and editable request details" caption="Review the record key and fields before saving." /></div>
              <P><GuideLink file="docs/HOSTED_APPS.md#owner-record-api">Owner record API and database maintenance reference</GuideLink>.</P>
            </section>

            <section className="mb-14">
              <H2 id="aokie" icon={Phone}>Aokie calls &amp; appointments</H2>
              <P>The Aokie starter gives your team a front desk for calls, appointments, messages, transcript turns, follow-ups and device logs. Its portable interface uses the same permission-checked FormLogic records as the rest of your app.</P>
              <Figure src="/images/docs/aokie-front-desk.png" alt="Current Aokie front desk with Calls, Appointments, Messages, Transcripts, Follow-ups and Device logs" caption="The running Aokie app, shown with fictional call records." />
              <Steps items={[
                <>Search the <Link to="/packs?tab=browse">Marketplace</Link> for Aokie Receptionist, review its forms and capabilities, then install it in your account.</>,
                <>Install Aokie in OAIY, connect a supported Bluetooth dongle and pair your phone. Follow <Link to="/aokie" className="text-primary-700 dark:text-primary-300 underline underline-offset-4">the Aokie setup guide</Link> for the hardware steps.</>,
                <>In OAIY, load a model in <strong>Engines</strong> and start OAIY Voice: on the OAIY route, the default, OAIY&apos;s Front desk agent answers the calls. In the app&apos;s <strong>Receptionist Settings</strong>, keep <C>Where calls go → OAIY (this computer)</C>, write the greeting and the receptionist brief, then choose <strong>Save &amp; apply now</strong>. Link FormLogic and select the destination app in Device Setup.</>,
                <>Make a controlled test call. Check the call record and transcript in the app, then verify an appointment request reaches the Appointments view. Review it before treating it as confirmed.</>,
              ]} />
              <P>Use <strong>Open call controls</strong>, <strong>Manage appointments</strong> and <strong>Manage messages</strong> to reach the relevant tools. Outbound calls, interruption handling, SMS and missed-call callbacks depend on the configured phone, runtime and flows. On the OAIY route, OAIY calls back missed calls when that is switched on in <C>OAIY → Agent → Phone</C>, and the app&apos;s follow-ups then leave callbacks to it. Auto-answer is off by default.</P>
              <H3 id="aokie-setup">Add Aokie to an app you already use</H3>
              <Steps items={[
                <>Open the destination app&apos;s <C>App Studio → Screens → Add from another app</C> and select Aokie.</>,
                <>Share Calls and Appointments to add a <strong>Front desk</strong> view alongside your existing home. Include the other receptionist forms for transcripts, logs, messages and follow-ups.</>,
                <>Review destination roles. The forms and records are shared; automation stays in the source unless you explicitly select <C>Move automation here too</C> and approve the connector capabilities.</>,
                <>If you move automation, review Device Setup and reload open source tabs before testing the new destination.</>,
              ]} />
              <P><GuideLink file="docs/CONNECTED_APPS.md">App composition and portable front desk</GuideLink> · <GuideLink file="docs/AOKIE_OPERATIONS.md">Aokie operations</GuideLink> · <GuideLink file="docs/AOKIE_TROUBLESHOOTING.md">Call and audio troubleshooting</GuideLink>.</P>
            </section>

            {/* Packs & Marketplace */}
            <section className="mb-14">
              <H2 id="packs" icon={Package}>Marketplace, SoftN packs &amp; modular plugins</H2>
              <P>You can <Link to="/packs?tab=browse">browse Marketplace listings</Link> without signing in. Search by name, narrow by category or tag, and filter by product type or price. A <strong>SoftN app</strong> includes a working interface. A <strong>Form pack</strong> adds forms and related resources. A <strong>Plugin</strong> extends an app.</P>
              <Figure src="/images/docs/starter-apps.jpg" alt="Marketplace with search and filters for apps, plugins and form packs" caption="Filter the Marketplace by product type and price." />
              <Steps items={[
                <>Open a listing to check what it contains. If a live sandbox is available, use sample data to try it. A sandbox can be reset, and its records stay separate from the installed app.</>,
                <>Sign in to install. For a bundle choose <strong>SoftN App + Forms</strong> for a new app with linked forms, <strong>SoftN App Only</strong> for the app on its own, or <strong>Link Forms Only</strong> to select an existing app. Check the target database before continuing.</>,
                <>Review the requested access and any licence terms before you confirm. Open the installed app from <strong>Apps</strong>. Manage installed plugins in <strong>My Plugins &amp; Licenses</strong>.</>,
              ]} />
              <Figure src="/images/docs/marketplace-sandbox.jpg" alt="A Marketplace listing with a live sandbox and installation options" caption="Installation options vary by listing." />
              <Tip>Operators can add or edit <C>backend/storage/pack-projects/&lt;id&gt;/</C> or <C>backend/resources/softn-packs/&lt;id&gt;/</C> without rebuilding the frontend. <GuideLink file="docs/PACK_PROJECTS.md">Folder format, backend options and examples</GuideLink>.</Tip>
            </section>

            {/* Flows & Desktop */}
            <section className="mb-14">
              <H2 id="flows" icon={Workflow}>Automations &amp; OAIY</H2>
              <P>A flow runs a series of steps. A trigger decides when it runs. Start with a test flow and sample inputs before you connect it to a live form.</P>
              <Steps items={[
                <>Open <Link to="/flows">Automations</Link> and choose <strong>Create a flow</strong>. Name the flow. Under <strong>Create in</strong>, choose Workspace for a standalone flow or the app whose forms and connectors you need.</>,
                <>Choose a starting point such as <strong>Form submission</strong> or <strong>Blank flow</strong>. Review the starting steps, select <strong>Create flow</strong> and open each step to configure it. Use <strong>Add step</strong> to search for another action.</>,
                <>Open <strong>Test run</strong> and check the execution target. Test runs can call real services, so use test destinations and sample inputs. For browser-compatible steps, choose <strong>Run in browser</strong> and inspect the result.</>,
                <>Open <strong>Triggers</strong> and connect the form and event, such as <C>form.submitted</C>. Check that both the flow and its trigger are enabled. Submit a test record and open <strong>History</strong> to verify the run.</>,
              ]} />
              <Figure src="/images/docs/flows.jpg" alt="Flow editor with a form submission trigger, a condition, two reply templates and an output" caption="This flow chooses a reply based on when the customer wants to start." />
              <H3 id="existing-flows">Find a flow and check its status</H3>
              <P>Choose <Link to="/flows?view=existing">Existing flows</Link>. Combine a name, app, slug or description in the search. For example, “billing overdue” can find an overdue reminder inside a Billing app. Choose a location, then <strong>Enabled</strong> or <strong>Disabled</strong>. If only one result remains, press Enter in search to open it.</P>
              <P>Check <strong>Lives in</strong> before editing a similarly named flow. <strong>Starts on</strong> describes its triggers and <strong>Last run</strong> shows the latest result found in recent runs. Open the history icon to see older attempts. <strong>Back to flows</strong> returns to the same filters and page.</P>
              <Tip>An enabled flow with no active trigger will not start automatically from a form event. Disabling a flow stops its triggers. Check the flow name and app in the confirmation before changing its status.</Tip>
              <H3 id="flow-runtime">Choose a runtime</H3>
              <P>For a saved flow that should run on another computer, choose <strong>Desktop relay</strong>, select the <strong>Linked computer</strong> in the test panel and choose <strong>Run via Desktop relay</strong>. See <a href="#record-flows">record triggers</a> to start a flow from a database change or <a href="#api">API access</a> to run it from your own code.</P>

              <Bullets items={[
                <><strong className="text-gray-900 dark:text-white">Browser runs</strong> execute while the workspace is open. Check the selected execution target when testing.</>,
                <><strong className="text-gray-900 dark:text-white">OAIY background runs</strong> need OAIY running with a linked account, the relevant flow configured for that runtime and the required connector grants. Pairing the browser alone does not enable background execution.</>,
                <><strong className="text-gray-900 dark:text-white">AI and speech</strong> use the provider and services configured for the runtime. Test each service before debugging a whole conversation flow.</>,
                <><strong className="text-gray-900 dark:text-white">Aokie events</strong> feed caller lookup, appointment requests, summaries and follow-up work into FormLogic. Check the event destination and run history if calls work locally but records do not appear.</>,
              ]} />
              <P><GuideLink file="docs/FORMLOGIC_FLOWS.md">Flow nodes, bindings, execution and run history</GuideLink>.</P>
            </section>

            {/* Interactive guide (bot.computer) */}
            <section className="mb-14">
              <H2 id="interactive-guide" icon={Bot}>Interactive guide (bot.computer)</H2>
              <P>The optional <a href="https://github.com/f2i-com/bot" target="_blank" rel="noreferrer">bot.computer</a> guide can point out controls on the page and answer questions about FormLogic. It is off by default. You can use the guide independently of <a href="#workspace-chat">workspace chat</a>.</P>
              <Steps items={[
                <>Select the bot icon or <strong>Guided tour</strong> when available. You can also enable the guide in <Link to="/settings#interactive-guide">Settings → Workspace → Interactive guide</Link>.</>,
                <>On a supported page, choose <strong>Tour</strong> in the guide’s chat or ask for a tour. Try the form builder, App Studio, Automations or Marketplace.</>,
                <>Drag the avatar or chat box to move it. Use <strong>Hide</strong> to dismiss it. In Settings you can reset positions, select a 2D or 3D avatar, customise answers and mute speech.</>,
              ]} />
              <P>The guide loads only when you open it. Neural speech runs in your browser and downloads a 5 MB model on first use. Choose Classic to skip the model download, or turn off spoken voice for captions only. Self-hosted sites serve the guide from <C>/bot/</C>. If you override the paths, use a compatible <C>bot-embed.js</C> and keep <C>tts.wasm</C> and <C>neural.ttsn</C> from the same TTS release together.</P>
            </section>

            {/* Self-hosting */}
            <section className="mb-14">
              <H2 id="self-hosting" icon={Server}>Self-hosting</H2>
              <H3 id="requirements">System requirements</H3>
              <P>Use PHP 8.2 or later, MySQL 8 and SQLite. Enable the PHP extensions listed in the <GuideLink file="formlogic/README.md">setup guide</GuideLink>, including <C>pdo_mysql</C>, <C>pdo_sqlite</C> and <C>sqlite3</C>. Updating an installed native app requires the SQLite backup support in <C>sqlite3</C>.</P>
              <P>When building from source, use the Node.js version pinned in <C>.node-version</C>. Prepare the matching sandbox, browser editors and backend modules with the <GuideLink file="docs/ecosystem/SOFTN_RELEASE.md">SoftN runtime setup guide</GuideLink> before building the frontend.</P>
              <P>For native apps on Linux or Windows x86-64, the bundled <C>softn-runner</C> runs the backend in Wasmtime. Install Node.js on the API host if you use the Node fallback. Standard form scripts and named hosted actions use their packaged sandbox launcher.</P>
              <H3 id="install">Install a release with a public folder</H3>
              <P>For new sites, serve only <C>/srv/formlogic/public</C>. The installer puts the PHP backend, configuration and storage in <C>/srv/formlogic/api</C>, outside the document root.</P>
              <Steps items={[
                <>Verify the FormLogic release ZIP and unpack it outside the web root. Run the command below from the unpacked directory. It creates a new site directory outside the extracted files. For a manual installation, omit <C>--wizard</C> and follow <C>INSTALL.txt</C> in the ZIP.
                  <CodeBlock title="New installation with the web wizard">php api/bin/install-public.php /srv/formlogic --wizard</CodeBlock>
                </>,
                <>Review <C>/srv/formlogic/apache-formlogic.conf</C>. Make a root-owned copy in the Apache configuration directory, configure its PHP handler and include that copy in the site’s HTTPS virtual host. Allow Apache to read the public files and give the application user write access to <C>api/</C> and <C>public/</C> for setup and in-place updates. Test the Apache configuration and reload it.</>,
                <>Open <C>/install.php</C> on localhost to check requirements, connect to MySQL and write the configuration. For remote setup, set a temporary random <C>INSTALL_TOKEN</C> in the server environment and visit <C>/install.php?token=YOUR_TOKEN</C> over HTTPS. Delete <C>public/install.php</C>, remove the token and wizard handler, then reload Apache. See the <GuideLink file="docs/PUBLIC_FOLDER.md">public folder guide</GuideLink> for permissions and PHP-FPM setup.</>,
              ]} />
              <H3 id="updates">Update an existing site</H3>
              <P>Already using <C>public/</C> with an older updater such as 0.1.53? Follow the <GuideLink file="docs/PUBLIC_FOLDER.md">manual upgrade procedure</GuideLink> once to keep installer files out of the document root.</P>
              <P>Both the public folder layout and legacy flat installations use the same release ZIP. Back up your site and database, then open <strong>Admin → Updates</strong>. Choose <strong>Check for updates</strong> and <strong>Download and verify</strong>, or upload the original ZIP. Check the web and API paths before installing. Keep your existing routing and never unzip a release over the live site.</P>
              <P>FormLogic detects the standard layout automatically. To specify a custom web root or resolve multiple copies of <C>index.html</C>, set <C>FORMLOGIC_WEB_ROOT=/srv/formlogic/public</C> in <C>api/.env</C>, using the actual directory that contains the live <C>index.html</C>. See the <GuideLink file="docs/UPGRADING.md">upgrade guide</GuideLink>.</P>
              <H3 id="system-health">Check system health</H3>
              <P>After each installation or update, open <strong>Admin → System health</strong> (<C>GET /api/health/deep</C>). Check database connectivity, writable storage and optional LibreOffice conversion. The following tools live in <C>api/bin/</C> in a packaged release.</P>
              <Bullets items={[
                <>To enable encryption at rest, set <C>DATA_ENCRYPTION_KEY</C>, keep a secure copy off the server and run <C>encrypt-data.php</C> for existing data. Set <C>BACKUP_PUBLIC_KEY</C> to seal nightly backups and test recovery with <C>open-backup.php</C>.</>,
                <>Verify the schedules for <C>webhook-worker.php</C>, <C>backup-accounts.php</C> and <C>native-record-dispatch.php</C>. Run <C>reconcile.php</C> to compare MySQL and SQLite records.</>,
              ]} />
              <H3 id="source-install">Build from source</H3>
              <P>In a source checkout, run <C>./install.sh</C> from <C>formlogic/</C>. To skip demo data, run <C>SEED_DEMO=0 ./install.sh</C>. For a manual build, prepare the runtime and run <C>npm run build</C> from <C>formlogic/ui</C>. See the <GuideLink file="formlogic/README.md">developer setup guide</GuideLink> for database initialization, environment variables and local servers.</P>
              <P>Include the generated <C>public/hosted-runtime/</C> and <C>public/app-editors/</C> assets in deployment and follow their static-file header requirements. Back up hosted app databases separately from form exports. <GuideLink file="docs/HOSTED_APPS.md">Hosted app deployment and backups</GuideLink> · <GuideLink file="DEPLOYMENT.md">Production deployment guide</GuideLink>.</P>
              <Tip><strong className="text-gray-900 dark:text-white">One domain is all you need.</strong> The frontend calls the API at <C>/api</C> on the <strong className="text-gray-900 dark:text-white">same origin</strong> by default, so you can serve the app and its API from a single domain with no CORS setup — point your web server's <C>/api</C> at the PHP backend and serve the built UI for everything else. Only set <C>VITE_API_URL</C> (at build time) and <C>CORS_ORIGIN</C> if you deliberately put the API on a <em>separate</em> host.</Tip>
              <P>FormLogic is source-available — the full source, README, and deployment guide live on <a href="https://github.com/f2i-com/formlogic.com" target="_blank" rel="noreferrer" className="text-primary-600 dark:text-primary-400 underline underline-offset-4">GitHub</a> (production hardening: set <C>APP_ENV=production</C>, strong secrets, HTTPS). You can self-host and modify it freely under the project's <a href="https://github.com/f2i-com/formlogic.com/blob/main/LICENSE" target="_blank" rel="noreferrer" className="text-primary-600 dark:text-primary-400 underline underline-offset-4">license</a>. If it's useful to you, a <strong className="text-gray-900 dark:text-white">star</strong> is hugely appreciated.</P>
            </section>

            {/* Security */}
            <section className="mb-10">
              <H2 id="security" icon={Shield}>Security &amp; data ownership</H2>
              <Bullets items={[
                <><strong className="text-gray-900 dark:text-white">Sandboxed scripts</strong> — user code runs with instruction, time, memory, and call-depth limits, and no filesystem or DOM access. Optional <C>ctx.http</C> calls are brokered by the server with SSRF and DNS-pinning protection plus timeout, redirect, and response-size limits.</>,
                <><strong className="text-gray-900 dark:text-white">Server-enforced rules</strong> — validation and submission limits can't be tampered with from the browser.</>,
                <><strong className="text-gray-900 dark:text-white">Sessions &amp; two-factor authentication (2FA)</strong> — HttpOnly cookies, CSRF protection, rate limits on sensitive endpoints, and optional TOTP authenticator + recovery codes under <C>Settings → Security</C>. Production deployments use HTTPS and Secure cookies.</>,
                <><strong className="text-gray-900 dark:text-white">End-to-end encrypted private forms</strong> — set up a browser Vault under <C>Settings → Security</C> to mark forms as private. Respondent answers are encrypted in the browser before submission and decrypted only when you unlock your vault; file uploads are disabled on private forms.</>,
                <><strong className="text-gray-900 dark:text-white">Encryption at rest &amp; sealed backups</strong> — configure <C>DATA_ENCRYPTION_KEY</C> to encrypt hosted app records, 2FA secrets, and webhook secrets at rest, and set <C>BACKUP_PUBLIC_KEY</C> so nightly backups are sealed with libsodium public-key encryption.</>,
                <><strong className="text-gray-900 dark:text-white">30-day Recycle Bin &amp; hash-chained audit log</strong> — deleted forms, apps, and flows remain restorable with their records for 30 days under <C>Recycle bin</C>, alongside a tamper-evident audit log and portable per-form SQLite files.</>,
              ]} />
              <div className="mt-10 rounded-2xl border border-primary-200/70 dark:border-primary-500/25 bg-primary-50/60 dark:bg-primary-500/[0.07] p-7 text-center">
                <h3 className="fl-display text-2xl text-gray-900 dark:text-white mb-2">Ready to build?</h3>
                <p className="text-gray-600 dark:text-slate-300 mb-5">Create your first form in minutes — no credit card required.</p>
                <Link to="/signup" className="lv2-btn lv2-btn--primary">Get started free <ArrowRight size={16} aria-hidden="true" /></Link>
              </div>
            </section>

            <section className="mb-14">
              <H2 id="troubleshooting" icon={LifeBuoy}>Troubleshooting &amp; deeper guides</H2>
              <div className="space-y-3">
                {[
                  { title: 'AI is connected, but generation is unavailable', body: 'Reopen Connect your AI, test the selected provider and check the default. Some specialised tools need operator-funded Site AI. An OAIY pairing and an account link serve different purposes.', file: 'docs/FREE_PLANS_AND_AI_SETUP.md', label: 'AI setup and feature coverage' },
                  { title: 'An app preview is blank or cannot load records', body: 'Confirm the app host assets were built and served correctly. Preview as the owner, then check the parent app publication status and member access. Downloaded clients need the authenticated host bridge for live data.', file: 'docs/HOSTED_APPS.md', label: 'Hosting diagnostics and deployment' },
                  { title: 'Calls work, but appointments or transcripts are missing', body: 'Check the linked FormLogic account and destination in OAIY, the app’s shared forms and the event or flow run history. Appointment requests remain requests until staff or an explicit flow confirms them.', file: 'docs/AOKIE_TROUBLESHOOTING.md', label: 'Aokie troubleshooting' },
                  { title: 'An AI client cannot see an app or use a tool', body: 'Review token expiry, app confinement and the required scopes. Publishing projects and assigning connector grants require additional scopes. Reconnect with only the extra permissions you need.', file: 'docs/MCP.md', label: 'MCP tools and permissions' },
                ].map((item) => <details key={item.title} className="group rounded-xl border border-gray-200 dark:border-slate-800 bg-gray-50/60 dark:bg-slate-900/40 p-4 sm:p-5">
                  <summary className="cursor-pointer font-semibold text-gray-900 dark:text-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500/50 rounded">{item.title}</summary>
                  <p className="mt-3 text-sm leading-relaxed text-gray-600 dark:text-slate-300">{item.body}</p>
                  <p className="mt-3 text-sm"><GuideLink file={item.file}>{item.label}</GuideLink></p>
                </details>)}
              </div>
              <P><span className="block mt-6">For implementation details, examples and operator references, start with the <GuideLink file="docs/README.md">documentation index</GuideLink>. It separates current guides from historical design notes.</span></P>
            </section>

          </main>
        </div>
      </div>
      <LandingFooter />
    </div>
  );
}
