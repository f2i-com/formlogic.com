import { existsSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';
import { SERVER_ONLY_PARTS, serverOnlyFiles, type BuiltChunk } from './swPrecache';

const chunk = (fileName: string, more: Partial<BuiltChunk> = {}): BuiltChunk =>
  ({ fileName, isEntry: false, facadeModuleId: null, imports: [], dynamicImports: [], css: [], ...more });

describe('serverOnlyFiles', () => {
  const chunks = [
    chunk('main.js', { isEntry: true, imports: ['react.js'], dynamicImports: ['form.js', 'docs.js'], css: ['main.css'] }),
    chunk('react.js'),
    chunk('form.js', { facadeModuleId: '/repo/src/pages/FormResponse.tsx', imports: ['icon.js'], dynamicImports: ['map.js'] }),
    chunk('map.js'),
    chunk('icon.js', { css: ['shared.css'] }),
    chunk('docs.js', { facadeModuleId: 'E:\\repo\\src\\pages\\Docs.tsx', imports: ['icon.js', 'prose.js'], dynamicImports: ['diagram.js'], css: ['docs.css', 'shared.css'] }),
    chunk('prose.js'),
    chunk('diagram.js'),
  ];

  it('leaves out what only a server-only part reaches, with its styles', () => {
    expect([...serverOnlyFiles(chunks)].sort()).toEqual(['diagram.js', 'docs.css', 'docs.js', 'prose.js']);
  });

  it('keeps such a part when a page that works offline needs it as it loads', () => {
    const needed = chunks.map((c) => (c.fileName === 'form.js' ? { ...c, imports: [...c.imports, 'docs.js'] } : c));
    expect(serverOnlyFiles(needed).size).toBe(0);
  });

  it('names files that exist', () => {
    const missing = SERVER_ONLY_PARTS.filter((part) => !existsSync(fileURLToPath(new URL(`../${part}`, import.meta.url))));
    expect(missing).toEqual([]);
  });
});
