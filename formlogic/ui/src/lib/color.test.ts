import { describe, expect, it } from 'vitest';
import { contrastRatio, mix, parseHex, readableAccent, type RGB } from './color';

const rgb = (color: string): RGB => {
  const hex = parseHex(color);
  if (hex) return hex;
  const [r, g, b] = color.match(/\d+/g)!.map(Number);
  return { r, g, b };
};

describe('readableAccent', () => {
  const surfaces = ['#ffffff', '#f8fafc', '#0f172a', '#1e293b'];
  const accents = ['#facc15', '#22c55e', '#3b82f6', '#6366f1', '#000000', '#ffffff', '#7f1d1d', '#808080'];

  it.each(surfaces.flatMap((surface) => accents.map((accent) => [accent, surface])))('%s reads as text on %s and on its own tint there', (accent, surface) => {
    const ink = rgb(readableAccent(accent, surface));
    expect(contrastRatio(ink, rgb(surface))).toBeGreaterThanOrEqual(4.5);
    expect(contrastRatio(ink, mix(rgb(surface), rgb(accent), 0.1))).toBeGreaterThanOrEqual(4.5);
  });

  it('leaves an accent that already reads as it was chosen', () => {
    expect(readableAccent('#1d4ed8', '#ffffff')).toBe('#1d4ed8');
    expect(readableAccent('#93c5fd', '#0f172a')).toBe('#93c5fd');
  });

  it('returns what it cannot read unchanged', () => {
    expect(readableAccent('not a colour', '#ffffff')).toBe('not a colour');
  });
});
