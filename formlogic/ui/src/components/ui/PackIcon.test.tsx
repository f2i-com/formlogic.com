import { existsSync, readFileSync, readdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import { getLucideIcon } from '../../lib/iconUtils';
import { PackIcon } from './PackIcon';

const repo = join(dirname(fileURLToPath(import.meta.url)), '../../../../..');

/** Every `icon` in a pack's files: the listing's, its app's and those of its forms. */
function iconsIn(value: unknown, found: Set<string>) {
  if (Array.isArray(value)) value.forEach((item) => iconsIn(item, found));
  else if (value && typeof value === 'object') {
    for (const [key, item] of Object.entries(value)) {
      if (key === 'icon' && typeof item === 'string' && /^[A-Za-z]/.test(item)) found.add(item);
      else iconsIn(item, found);
    }
  }
}

describe('PackIcon', () => {
  it.each([
    ['the catalogue', join(repo, 'catalogue/apps'), 'pack', 471],
    ['the bundled apps', join(repo, 'formlogic/backend/resources/softn-packs'), '', 29],
  ])('has every icon that %s name', (_, root, sub, least) => {
    const icons = new Set<string>();
    let packs = 0;
    for (const entry of readdirSync(root)) {
      const folder = join(root, entry, sub);
      if (!existsSync(join(folder, 'pack.json'))) continue;
      packs += 1;
      for (const file of ['pack.json', 'install.json']) iconsIn(JSON.parse(readFileSync(join(folder, file), 'utf8')), icons);
    }
    expect(packs).toBeGreaterThanOrEqual(least);
    expect([...icons].filter((name) => !getLucideIcon(name)).sort()).toEqual([]);
  });

  it('draws a name, shows an emoji, and never prints a name it cannot draw', () => {
    const html = (icon?: string) => renderToStaticMarkup(<PackIcon icon={icon} />);
    expect(html('RefreshCw')).toContain('lucide-refresh-cw');
    expect(html('🍕')).toBe('<span aria-hidden="true">🍕</span>');
    expect(html('NoSuchIcon')).toBe(html());
    expect(html()).toContain('lucide-package');
  });
});
