// @vitest-environment jsdom
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { BrandLogoPicker } from './BrandLogoPicker';
import * as logo from './brandLogo';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

const png = 'data:image/png;base64,iVBORw0KGgoAAA==';
const wrap = (contents: string) => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 24">' + contents + '</svg>';

afterEach(() => { vi.restoreAllMocks(); });

describe('logo rasterisation', () => {
  it('centres wide, tall and tiny art without stretching it', () => {
    expect(logo.logoFit(400, 100)).toEqual({ x: 0, y: 48, w: 128, h: 32 });
    expect(logo.logoFit(100, 400)).toEqual({ x: 48, y: 0, w: 32, h: 128 });
    expect(logo.logoFit(10, 10)).toEqual({ x: 0, y: 0, w: 128, h: 128 });
    expect(() => logo.logoFit(0, 0)).toThrow();
  });

  it('limits preview size, type and accent values', () => {
    expect(logo.isLogoPng(png)).toBe(true);
    expect(logo.isLogoPng('data:image/svg+xml,<svg/>')).toBe(false);
    expect(logo.isLogoPng('https://example.invalid/image.png')).toBe(false);
    expect(logo.isLogoPng(png.slice(0, -2) + 'A'.repeat(100_000))).toBe(false);
    expect(logo.logoColors('#fafa03').ink).toBe('#101827');
    expect(logo.logoColors('#011020').ink).toBe('#ffffff');
    expect(logo.logoColors('url(fake)').accent).toMatch(/^#[0-9a-f]{6}$/);
  });

  it('rejects an oversized file or wrong file type before decoding', async () => {
    await expect(logo.fileLogo(new File([new Uint8Array(8_388_609)], 'logo.png'))).rejects.toThrow(/8 MB/);
    await expect(logo.fileLogo(new File([new Uint8Array(524_289)], 'mark.svg'))).rejects.toThrow(/512 KB/);
    await expect(logo.fileLogo(new File(['x'], 'other', { type: 'text/html' }))).rejects.toThrow(/could not be read/);
  });

  it('rebuilds vectors in a bounded viewport and resolves only declared local gradient paints', () => {
    const source = wrap('<defs><linearGradient id="sky"><stop offset="0%" style="stop-color: #abc; stop-opacity: 0.7"/></linearGradient></defs>' +
      '<g transform="translate(1 2)"><path d="M0 0L24 10Z" style="fill: url(#sky); stroke: navy;" /></g>');
    const svg = logo.simpleSvg(source);
    expect(svg).toContain('width="128"');
    expect(svg).toContain('height="128"');
    expect(svg).toContain('preserveAspectRatio="xMidYMid meet"');
    expect(svg).toContain('viewBox="0 0 48 24"');
    expect(svg).toContain('stop-color="#abc"');
    expect(svg).toContain('id="p0"');
    expect(svg).toContain('fill="url(#p0)"');
    expect(svg).not.toContain('style=');
    expect(logo.simpleSvg('<svg width="12px" height="10"><text x="0" y="5">A</text></svg>')).toContain('viewBox="0 0 12 10"');
  });

  it.each([
    '<script/>', '<foreignObject/>', '<rect onload="x"/>', '<animate/>', '<image href="local"/>',
    '<style>@import "local"</style>', '<use href="#sky"/>', '<rect style="fill: url(external)"/>',
    '<rect fill="url(#missing)"/>', '<line style="stroke: red; background: url(local)"/>',
    '<g xmlns="urn:other"/>', '<a/>', '<defs><linearGradient id="x" href="#other"/></defs>',
  ])('rejects active or untrusted markup %s', fragment => {
    expect(() => logo.simpleSvg(wrap(fragment))).toThrow(/simple SVG/);
  });

  it('rejects declarations and unsupported dimensions', () => {
    expect(() => logo.simpleSvg('<!DOCTYPE svg>' + wrap(''))).toThrow();
    expect(() => logo.simpleSvg('<?xml-stylesheet href="local"?>' + wrap(''))).toThrow();
    expect(() => logo.simpleSvg('<svg viewBox="0 0 0 10"/>')).toThrow();
    expect(() => logo.simpleSvg(wrap('<g>'.repeat(35) + '</g>'.repeat(35)))).toThrow();
  });
});

describe('brand controls', () => {
  it('processes one icon at a time, follows accent changes and lets the user remove it', async () => {
    const host = document.createElement('div');
    const root = createRoot(host);
    const changed = vi.fn();
    const busy = vi.fn();
    const render = (accent: string, value?: string, disabled = false) => act(async () => {
      root.render(<BrandLogoPicker accent={accent} value={value} onChange={changed} onBusyChange={busy} disabled={disabled} />);
    });
    let resolve!: (result: string) => void;
    const convert = vi.spyOn(logo, 'iconLogo').mockImplementationOnce(() => new Promise<string>(r => { resolve = r; })).mockResolvedValue(png);
    await render('#123456');
    expect(convert).not.toHaveBeenCalled();
    await act(async () => host.querySelector<HTMLButtonElement>('[aria-label="Scissors"]')!.click());
    expect(host.querySelector('fieldset')!.disabled).toBe(true);
    expect(busy).toHaveBeenLastCalledWith(true);
    await act(async () => resolve(png));
    expect(changed).toHaveBeenLastCalledWith(png);
    expect(busy).toHaveBeenLastCalledWith(false);
    await render('#123456', png);
    expect(host.querySelector('img')!.src).toBe(png);
    await render('#ffffff', png);
    expect(convert).toHaveBeenCalledTimes(2);
    expect(convert.mock.calls[1][1]).toBe('#ffffff');
    await act(async () => host.querySelector<HTMLButtonElement>('[aria-label="Remove logo"]')!.click());
    expect(changed).toHaveBeenLastCalledWith(undefined);
    await render('#ffffff', undefined, true);
    expect(host.querySelector('fieldset')!.disabled).toBe(true);
    await act(async () => root.unmount());
  });

  it('keeps the current logo after an error and ignores a pending decode when dismissed', async () => {
    const host = document.createElement('div');
    const root = createRoot(host);
    const changed = vi.fn();
    const busy = vi.fn();
    let finish!: (s: string) => void;
    vi.spyOn(logo, 'iconLogo').mockRejectedValueOnce(new Error('Please retry')).mockImplementationOnce(() => new Promise(r => { finish = r; }));
    await act(async () => root.render(<BrandLogoPicker value={png} accent="#912456" onChange={changed} onBusyChange={busy} />));
    const pick = () => act(async () => host.querySelector<HTMLButtonElement>('[aria-label="Store"]')!.click());
    await pick();
    expect(host.querySelector('[role=alert]')?.textContent).toBe('Please retry');
    expect(host.querySelector('img')?.src).toBe(png);
    expect(busy).toHaveBeenLastCalledWith(false);
    await pick();
    await act(async () => root.unmount());
    await act(async () => finish(png));
    expect(busy).toHaveBeenLastCalledWith(false);
    expect(changed).not.toHaveBeenCalled();
  });
});
