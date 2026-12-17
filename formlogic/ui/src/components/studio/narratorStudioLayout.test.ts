// @vitest-environment jsdom
import { expect, it, vi } from 'vitest';
import { fitNarratorViewport, positionNarratorStudio } from './narratorStudioLayout';

it('clips the trusted editor to the reserved space and keeps its underlying content alive when hidden', () => {
  const panel = document.createElement('div'), frame = document.createElement('iframe');
  panel.append(frame);
  const layout = { left: 8, top: -20, width: 700, height: 400, clipLeft: 0, clipTop: 20, clipRight: 8, clipBottom: 0 };
  positionNarratorStudio(panel, layout);
  expect(panel.hidden).toBe(false);
  expect(panel.style.top).toBe('-20px');
  expect(panel.style.clipPath).toBe('inset(20px 8px 0px 0px)');
  positionNarratorStudio(panel, null);
  expect(panel.hidden).toBe(true);
  positionNarratorStudio(panel, { ...layout, clipBottom: 390 });
  expect(panel.hidden).toBe(true);
  expect(() => positionNarratorStudio(panel, { ...layout, left: Infinity })).toThrow();
  expect(panel.hidden).toBe(true);
  positionNarratorStudio(panel, layout);
  expect(panel.hidden).toBe(false);
  expect(panel.firstChild).toBe(frame);
});

it('fits the guest and editor to the keyboard, leaving zoom and later mounts alone', () => {
  const wrapper = document.createElement('div');
  const viewport = Object.assign(new EventTarget(), { scale: 1, height: innerHeight, offsetTop: 0 });
  const controller = new AbortController();
  vi.stubGlobal('visualViewport', viewport);
  try {
    fitNarratorViewport(wrapper, controller.signal);
    expect(wrapper.style.maxHeight).toBe('');
    viewport.height = 320;
    viewport.dispatchEvent(new Event('resize'));
    expect(wrapper.style.maxHeight).toBe('320px');
    viewport.offsetTop = 85;
    viewport.dispatchEvent(new Event('scroll'));
    expect(wrapper.style.marginTop).toBe('85px');
    viewport.scale = 2;
    viewport.dispatchEvent(new Event('resize'));
    expect(wrapper.style.maxHeight).toBe('');
    expect(wrapper.style.marginTop).toBe('');
    viewport.scale = 1;
    viewport.dispatchEvent(new Event('resize'));
    expect(wrapper.style.maxHeight).toBe('320px');
    viewport.height = innerHeight;
    viewport.dispatchEvent(new Event('resize'));
    expect(wrapper.style.maxHeight).toBe('');
    expect(wrapper.style.marginTop).toBe('');
    viewport.height = 350;
    viewport.dispatchEvent(new Event('resize'));
    controller.abort();
    viewport.dispatchEvent(new Event('resize'));
    expect(wrapper.style.maxHeight).toBe('');
    expect(wrapper.style.marginTop).toBe('');
  } finally {
    controller.abort();
    vi.unstubAllGlobals();
  }
});
