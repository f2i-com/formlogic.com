import { describe, expect, it, vi } from 'vitest';
import * as JsxRuntime from 'react/jsx-runtime';
import { renderToStaticMarkup } from 'react-dom/server';
import type { ReactElement } from 'react';
import { resolveImport, runSourceApp, type Host } from './modules';

const host = (packages: Record<string, unknown> = {}) => ({
  packages: { 'react/jsx-runtime': JsxRuntime, ...packages },
  evaluate: vi.fn<Host['evaluate']>(code => new Function('require', 'module', 'exports', code) as ReturnType<Host['evaluate']>),
  addStylesheet: vi.fn(),
  assetUrl: (path: string) => `https://frame.test/${path}`,
});

describe('resolveImport', () => {
  const files = { 'app/App.tsx': '', 'app/lib/api.ts': '', 'app/lib/index.ts': '', 'shared/a.js': '', 'app/lib/list.json': '' };
  it.each([
    ['./App', 'app/main.tsx', 'app/App.tsx'],
    ['./App.tsx', 'app/main.tsx', 'app/App.tsx'],
    ['./App.js', 'app/main.tsx', 'app/App.tsx'],
    ['./lib', 'app/main.tsx', 'app/lib/index.ts'],
    ['../lib/api', 'app/components/Page.tsx', 'app/lib/api.ts'],
    ['/shared/a.js', 'app/main.tsx', 'shared/a.js'],
    ['./lib/list.json?x=1', 'app/main.tsx', 'app/lib/list.json'],
    ['./constructor', 'app/main.tsx', 'app/constructor'],
  ])('%s from %s is %s', (specifier, importer, expected) => {
    expect(resolveImport(specifier, importer, files)).toBe(expected);
  });
});

describe('runSourceApp', () => {
  it('compiles TypeScript and JSX, links the files and runs each once', () => {
    const show = vi.fn();
    const h = host({ show: { __esModule: true, default: show } });
    runSourceApp({ entries: ['app/main.tsx'], files: {
      'app/main.tsx': `import show from 'show';\nimport type { Job } from './types';\nimport { Row } from './Row';\nimport './look.css';\nimport logo from './logo.svg';\nimport names from './names.json';\nconst job: Job = { name: names[0] };\nshow(<><Row job={job} /><i title={logo} /></>);`,
      'app/Row.tsx': `import type { Job } from './types';\nimport { upper } from './text';\nexport function Row<T extends Job>({ job }: { job: T }) { return <b className="row">{upper(job.name)!}</b>; }`,
      'app/text.ts': `import { Row } from './Row';\nexport enum Side { Left, Right }\nexport const upper = (s: string): string => typeof Row === 'function' ? s.toUpperCase() : '';`,
      'app/names.json': '["silo"]',
    } }, h);
    expect(show).toHaveBeenCalledOnce();
    expect(renderToStaticMarkup(show.mock.calls[0][0] as ReactElement)).toBe('<b class="row">SILO</b><i title="https://frame.test/app/logo.svg"></i>');
    expect(h.addStylesheet).toHaveBeenCalledExactlyOnceWith('app/look.css');
    expect(h.evaluate.mock.calls.map(call => call[1])).toEqual(['app/main.tsx', 'app/Row.tsx', 'app/text.ts']);
  });

  it('lets files that import each other use their functions while loading', () => {
    const show = vi.fn();
    runSourceApp({ entries: ['main.ts'], files: {
      'main.ts': `import show from 'show';\nimport { price } from './api';\nimport { plain, twice, shout } from './when';\nshow([price(2), plain(3), twice(4), shout('hi')]);`,
      'api.ts': `import { plain } from './when';\nexport const price = (n: number) => '$' + plain(n);\nexport function number(n: number): string { return n.toFixed(2); }\nexport default function double(n: number) { return n * 2; }\nfunction loud(s: string) { return s.toUpperCase(); }\nexport { loud as shout };`,
      'when.ts': `import double, { number, shout as loud } from './api';\nexport const plain = number;\nexport const twice = double;\nexport const shout = loud;`,
    } }, host({ show: { __esModule: true, default: show } }));
    expect(show).toHaveBeenCalledExactlyOnceWith(['$2.00', '3.00', 8, 'HI']);
  });

  it.each([
    [`import './gone';`, 'app/gone'],
    [`import 'left-pad';`, 'left-pad'],
    [`const = 1;`, 'app/main.ts'],
  ])('says what is wrong with %s', (source, expected) => {
    expect(() => runSourceApp({ entries: ['app/main.ts'], files: { 'app/main.ts': source } }, host())).toThrow(expected);
  });
});
