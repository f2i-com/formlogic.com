// @vitest-environment jsdom
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { expect, it, vi } from 'vitest';
import { ResponseFields } from './ResponseFields';

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;

it('selects preview fields in the requested order without changing fields before Apply', async () => {
  const container = document.createElement('div');
  document.body.append(container);
  const root = createRoot(container);
  const fields = ['Name', 'Contact', 'Team'].map(label => ({ id: label.toLowerCase(), label }));
  const onChange = vi.fn();
  const button = (name: string) => [...document.querySelectorAll('button')].find(el => el.textContent === name)!;
  const click = async (el: HTMLElement) => { await act(async () => el.click()); };
  try {
    await act(async () => {
      root.render(<ResponseFields fields={fields} visible={fields.slice(0, 2)} capacity={2} onChange={onChange} />);
    });
    await click(button('Fields'));
    const [name, contact, team] = document.querySelectorAll<HTMLInputElement>('[role="dialog"] input[type="checkbox"]');
    expect(team.disabled).toBe(true);
    await click(button('Clear selection'));
    expect(button('Apply fields').disabled).toBe(true);
    await click(team);
    await click(name);
    expect(contact.disabled).toBe(true);
    expect(onChange).not.toHaveBeenCalled();
    await click(button('Apply fields'));
    expect(onChange).toHaveBeenCalledWith(['team', 'name']);
  } finally {
    await act(async () => root.unmount());
    container.remove();
  }
});
