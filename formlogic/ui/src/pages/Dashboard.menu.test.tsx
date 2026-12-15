// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { Dashboard } from './Dashboard';
import { useFormStore } from '../stores/formStore';
import { useResponseStore } from '../stores/responseStore';
import { DEFAULT_FORM_SETTINGS, DEFAULT_FORM_THEME, type Form } from '../types/form';

vi.mock('../lib/api', () => ({
  api: {
    getInstalledPacks: vi.fn(async () => ({ data: { installations: [] } })),
    getAIStatus: vi.fn(async () => ({ data: { available: false } })),
    isAdminActing: () => false,
    isDemoMode: () => false,
    isAuthenticated: () => true,
  },
}));

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

const form: Form = { id: 'f-1', title: 'Customer enquiries', fields: [], settings: DEFAULT_FORM_SETTINGS, theme: DEFAULT_FORM_THEME, createdAt: '2026-09-15 00:00:00', updatedAt: '2026-09-15 00:00:00', status: 'draft', responseCount: 0 };
let root: Root;
let container: HTMLDivElement;
const innerHeight = window.innerHeight;
const menu = () => document.querySelector<HTMLElement>('[role="menu"]');

beforeEach(() => {
  useFormStore.setState({ forms: [form], isLoading: false, isInitialized: true, error: null, storageMode: 'local' });
  container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
});
afterEach(async () => {
  await act(async () => root.unmount());
  useResponseStore.setState({ responses: [] });
  container.remove();
  vi.restoreAllMocks();
  Object.defineProperty(window, 'innerHeight', { configurable: true, value: innerHeight });
});

it('switches the response summary between seven and fourteen local days', async () => {
  const other = { ...form, id: 'f-2', title: 'Bookings' };
  useFormStore.setState({ forms: [form, other] });
  useResponseStore.setState({
    responses: [0, 6, 7, 13, 14].map((age) => {
      const date = new Date();
      date.setHours(12, 0, 0, 0);
      date.setDate(date.getDate() - age);
      return {
        id: String(age), formId: age < 7 ? form.id : other.id,
        submittedAt: date.toISOString(), answers: {}, completionTime: 0, metadata: {},
      };
    }),
  });

  await act(async () => { root.render(<MemoryRouter><Dashboard /></MemoryRouter>); });
  const summary = () => container.querySelector('[aria-live="polite"]')?.textContent;
  expect(summary()).toContain('across 1 form');
  expect(summary()).toContain('Same as the previous 7 days');
  expect(container.querySelector('[aria-label^="Responses over the last 7 days: 2 total"]')).not.toBeNull();
  const days = () => container.querySelectorAll<HTMLInputElement>('input[name="activity-day"]');
  expect(days()).toHaveLength(7);
  expect(days()[6].checked).toBe(true);
  await act(async () => days()[0].click());
  expect(days()[0].checked).toBe(true);
  expect(days()[6].checked).toBe(false);
  const fortnight = container.querySelector<HTMLButtonElement>('button[aria-label="Last 14 days"]')!;
  await act(async () => fortnight.click());
  expect(fortnight.getAttribute('aria-pressed')).toBe('true');
  expect(summary()).toContain('across 2 forms');
  expect(summary()).not.toContain('previous 7 days');
  expect(days()).toHaveLength(14);
  expect(days()[13].checked).toBe(true);
  expect(container.querySelector('[aria-label^="Responses over the last 14 days: 4 total"]')).not.toBeNull();
  const latest = container.querySelectorAll('[aria-label="Recent activity"] button[title^="Open latest submission"]');
  expect(Array.from(latest, item => item.getAttribute('title'))).toEqual([
    'Open latest submission in Customer enquiries', 'Open latest submission in Bookings',
  ]);
});

it('lets a forms-only workspace switch directly between Forms and Activity', async () => {
  await act(async () => { root.render(<MemoryRouter><Dashboard /></MemoryRouter>); });
  const tabs = Array.from(container.querySelectorAll<HTMLButtonElement>('[aria-label="Home sections"] button'));
  expect(tabs.map(tab => tab.textContent)).toEqual(['Forms', 'Activity']);
  const active = () => tabs.find(tab => tab.getAttribute('aria-pressed') === 'true')?.textContent;
  expect(active()).toBe('Forms');
  await act(async () => tabs[1].click());
  expect(active()).toBe('Activity');
  await act(async () => tabs[0].click());
  expect(active()).toBe('Forms');
});

it('keeps Quick Find keyboard selection and focus in sync', async () => {
  useFormStore.setState({ forms: [form, { ...form, id: 'f-2', title: 'Bookings' }] });
  await act(async () => { root.render(<MemoryRouter><Dashboard /></MemoryRouter>); });
  const search = container.querySelector<HTMLInputElement>('[aria-label="Quick find a form"]')!;
  await act(async () => document.body.dispatchEvent(new KeyboardEvent('keydown', { key: '/', bubbles: true })));
  expect(document.activeElement).toBe(search);
  expect(search.getAttribute('aria-expanded')).toBe('true');
  await act(async () => search.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true })));
  const active = document.getElementById(search.getAttribute('aria-activedescendant')!);
  expect(active?.textContent).toContain('Bookings');
  expect(active?.getAttribute('aria-selected')).toBe('true');
  await act(async () => search.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true })));
  expect(search.getAttribute('aria-expanded')).toBe('false');
  expect(document.activeElement).toBe(search);
});

/** Opens the "My forms" row's actions menu from a trigger at the given viewport rect. */
async function openMenu(viewportHeight: number, top: number) {
  Object.defineProperty(window, 'innerHeight', { configurable: true, value: viewportHeight });
  await act(async () => { root.render(<MemoryRouter><Dashboard /></MemoryRouter>); });
  const trigger = container.querySelector<HTMLButtonElement>('button[aria-label="Actions for Customer enquiries"]')!;
  vi.spyOn(trigger, 'getBoundingClientRect').mockReturnValue(DOMRect.fromRect({ x: 300, y: top, width: 32, height: 32 }));
  await act(async () => trigger.click());
  expect(menu()).not.toBeNull();
  return menu()!;
}

// As on the forms list: the menu closes on scroll so it never floats away from its
// trigger, but its own overflow scroll does not move the trigger, and closing on it
// lost the menu a phone user was scrolling to reach Export or Delete.
it('closes on a page scroll but not on the menu scrolling itself', async () => {
  const opened = await openMenu(844, 200);
  await act(async () => { opened.dispatchEvent(new Event('scroll')); });
  expect(menu()).toBe(opened);
  await act(async () => { opened.querySelector('[role="menuitem"]')!.dispatchEvent(new Event('scroll')); });
  expect(menu()).toBe(opened);
  await act(async () => { document.dispatchEvent(new Event('scroll')); });
  expect(menu()).toBeNull();
});

// The same listener effect closes it on resize (the trigger's rect goes stale) and on Escape,
// which hands focus back to the trigger.
it('closes on resize, and on Escape with focus back on the trigger', async () => {
  await openMenu(844, 200);
  await act(async () => { window.dispatchEvent(new Event('resize')); });
  expect(menu()).toBeNull();
  await openMenu(844, 200);
  await act(async () => { document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true })); });
  expect(menu()).toBeNull();
  expect(document.activeElement).toBe(container.querySelector('button[aria-label="Actions for Customer enquiries"]'));
});

// The menu fits the viewport on whichever side has room, capped to that room, so it
// never runs past an edge and a long menu scrolls inside.
it('opens on the side with room and never runs past the viewport', async () => {
  let opened = await openMenu(844, 200);
  expect([opened.style.top, opened.style.bottom, opened.style.maxHeight]).toEqual(['236px', '', '600px']);
  // Scrolling past the end of its own box must not chain into a page scroll, which closes it.
  expect(opened.classList.contains('overscroll-contain')).toBe(true);
  await act(async () => document.dispatchEvent(new Event('scroll')));
  // Near the top of a short viewport it flipped above and ran off the top edge: below is roomier.
  opened = await openMenu(420, 150);
  expect([opened.style.top, opened.style.bottom, opened.style.maxHeight]).toEqual(['186px', '', '226px']);
  await act(async () => document.dispatchEvent(new Event('scroll')));
  // Near the fold: above, with the room above the trigger.
  opened = await openMenu(640, 560);
  expect([opened.style.top, opened.style.bottom, opened.style.maxHeight]).toEqual(['', '84px', '548px']);
});
