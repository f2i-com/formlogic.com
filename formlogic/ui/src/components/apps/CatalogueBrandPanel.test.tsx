// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { SoftnBrand } from '../../types/app';
import { CatalogueBrandPanel } from './CatalogueBrandPanel';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

const design = {
  slug: 'dog-walking', primary: '#16503d', secondary: '#fffefa',
  choices: [{ name: 'Coastal walk', primary: '#076582', secondary: '#8cdeec' }],
};
const logo = 'data:image/png;base64,iVBORw0KGgoAAA==';
let root: Root;
let parent: HTMLDivElement;
const save = vi.fn<(value: SoftnBrand) => Promise<boolean>>();
function render(saved?: SoftnBrand, disabled = false) {
  act(() => root.render(<CatalogueBrandPanel name="Dog Walking" design={design} saved={saved} disabled={disabled} onSave={save} />));
}
function button(text: string) {
  const found = Array.from(parent.querySelectorAll('button')).find(b => b.textContent?.trim() === text);
  if (!found) throw new Error('Missing button ' + text);
  return found;
}
async function click(text: string) {
  await act(async () => { button(text).click(); });
}
function input(label: string, value: string) {
  const field = parent.querySelector<HTMLInputElement>('input[aria-label="' + label + '"]')!;
  act(() => {
    Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!.call(field, value);
    field.dispatchEvent(new Event('input', { bubbles: true }));
  });
}

describe('per-app branding', () => {
  beforeEach(() => {
    save.mockReset().mockResolvedValue(true);
    parent = document.createElement('div');
    document.body.append(parent);
    root = createRoot(parent);
  });

  afterEach(() => {
    act(() => root.unmount());
    parent.remove();
  });

  it('previews an app-specific scheme without writing and preserves an uploaded logo when colours change', async () => {
    render({ logo });
    await click('Coastal walk');
    expect(save).not.toHaveBeenCalled();
    expect(button('Coastal walk').getAttribute('aria-pressed')).toBe('true');
    expect(parent.querySelector<HTMLElement>('[aria-label="Colour preview"] > div')?.style.backgroundColor).toBe('rgb(7, 101, 130)');
    await click('Save app design');
    expect(save).toHaveBeenCalledWith({ primary: '#076582', secondary: '#8cdeec', logo });
  });

  it('accepts exact six-digit colours, blocks incomplete entries and retains failed edits for retry', async () => {
    render();
    input('Main colour hex code', '#fff');
    expect(button('Save app design').disabled).toBe(true);
    input('Main colour hex code', 'A1FF00');
    input('Accent colour hex code', '#0987AB');
    save.mockResolvedValueOnce(false);
    await click('Save app design');
    expect(save).toHaveBeenCalledWith({ primary: '#a1ff00', secondary: '#0987ab' });
    expect(parent.querySelector('[role="alert"]')?.textContent).toContain('Try again');
    expect(button('Save app design').disabled).toBe(false);
    await click('Discard');
    expect(button('Save app design').disabled).toBe(true);
  });

  it('restores original colours independently or clears the whole design', async () => {
    render({ primary: '#000000', secondary: '#ffffff', logo });
    await click('Original');
    await click('Save app design');
    expect(save).toHaveBeenCalledWith({ logo });
    await click('Restore original design');
    await click('Save app design');
    expect(save).toHaveBeenLastCalledWith({});
  });

  it('explains temporary previews and keeps a failed preview available for retry', async () => {
    const apply = vi.fn().mockResolvedValueOnce(false).mockResolvedValueOnce(true);
    act(() => root.render(<CatalogueBrandPanel preview name="Dog Walking" design={design}
      saved={{ logo }} disabled={false} onSave={apply} />));
    expect(parent.textContent).toContain('close or reload the viewer');
    expect(parent.textContent).not.toContain('Save app design');
    await click('Coastal walk');
    await click('Apply preview');
    expect(parent.querySelector('[role="alert"]')?.textContent).toContain('apply this preview');
    expect(button('Coastal walk').getAttribute('aria-pressed')).toBe('true');
    await click('Apply preview');
    expect(apply).toHaveBeenLastCalledWith({ primary: '#076582', secondary: '#8cdeec', logo });
    expect(parent.querySelector('[role="alert"]')).toBeNull();
    expect(save).not.toHaveBeenCalled();
  });

  it('cannot submit from a read-only workspace', async () => {
    render({ logo }, true);
    await click('Coastal walk');
    await click('Save app design');
    expect(save).not.toHaveBeenCalled();
  });
});
