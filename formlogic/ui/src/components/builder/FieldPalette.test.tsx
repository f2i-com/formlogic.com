// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { FieldPalette } from './FieldPalette';

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;

let root: Root;
let host: HTMLDivElement;
const add = vi.fn();

beforeEach(() => {
  add.mockReset();
  host = document.createElement('div');
  document.body.appendChild(host);
  root = createRoot(host);
});

afterEach(() => {
  act(() => root.unmount());
  host.remove();
});

function palette(isPrivate = false) {
  act(() => root.render(<FieldPalette isPrivate={isPrivate} onAddField={add} />));
  const input = host.querySelector('input')!;
  return {
    input,
    search(term: string) {
      act(() => {
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!.call(input, term);
        input.dispatchEvent(new Event('input', { bubbles: true }));
      });
    },
    press(key: string, options: KeyboardEventInit = {}) {
      act(() => { input.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, ...options })); });
    },
  };
}

describe('Field type search', () => {
  it('prefers exact names to keywords, supports arrow selection and resets after adding', () => {
    const { search, press, input } = palette();
    search('number');
    press('Enter');
    expect(add).toHaveBeenCalledWith('number', undefined);
    expect(input.value).toBe('');
    search('text');
    press('ArrowDown');
    press('Enter');
    expect(add).toHaveBeenLastCalledWith('long_text', undefined);
    search('date time');
    press('Enter');
    expect(add).toHaveBeenLastCalledWith('datetime', undefined);
  });

  it('honours the camera preset and ignores composition, auto-repeat and unmatched input', () => {
    const { search, press } = palette();
    search('no matching field type');
    press('Enter');
    search('camera');
    press('Enter', { isComposing: true });
    press('Enter', { repeat: true });
    expect(add).not.toHaveBeenCalled();
    press('Enter');
    expect(add).toHaveBeenCalledWith('file_upload', 'camera');
  });

  it('never adds unavailable fields to private forms by keyboard', () => {
    const { search, press, input } = palette(true);
    for (const term of ['camera', 'file upload', 'linked record']) {
      search(term);
      expect(host.querySelector('[role=status]')?.textContent).toContain('Unavailable on private forms');
      press('Enter');
      expect(input.value).toBe(term);
      press('Escape');
      expect(input.value).toBe('');
    }
    expect(add).not.toHaveBeenCalled();
  });
});
