/**
 * The native guest is opaque. Its admitted adapter measures the reserved designer slot.
 * Paint the same-origin editor in that space, always clipped by the guest frame's wrapper.
 */
export function positionNarratorPanel(panel: HTMLElement, layout: unknown) {
  panel.hidden = true;
  if (layout === null) return;
  if (!layout || typeof layout !== 'object') throw new Error('The designer slot is unavailable.');
  const box = layout as Record<string, unknown>;
  function coordinate(name: string, signed = false): number {
    const n = box[name];
    if (typeof n !== 'number' || !Number.isFinite(n) || Math.abs(n) > 65536 || (!signed && n < 0)) throw new Error('Invalid designer slot dimensions.');
    return n;
  }
  const left = coordinate('left', true), top = coordinate('top', true);
  const width = coordinate('width'), height = coordinate('height');
  const clipLeft = coordinate('clipLeft'), clipRight = coordinate('clipRight');
  const clipTop = coordinate('clipTop'), clipBottom = coordinate('clipBottom');
  if (width <= clipLeft + clipRight || height <= clipTop + clipBottom) return;
  Object.assign(panel.style, { left: left + 'px', top: top + 'px', width: width + 'px', height: height + 'px',
    clipPath: `inset(${clipTop}px ${clipRight}px ${clipBottom}px ${clipLeft}px)` });
  panel.hidden = false;
}

export { positionNarratorPanel as positionNarratorStudio };

// Only the top-level viewport sees the keyboard. Move the iframe and its
// same-origin overlays together so the guest's slot coordinates stay valid.
export function fitNarratorViewport(wrapper: HTMLElement, signal: AbortSignal) {
  const viewport = window.visualViewport;
  if (!viewport || signal.aborted) return;
  const reset = () => {
    wrapper.style.maxHeight = '';
    wrapper.style.marginTop = '';
  };
  const fit = () => {
    // Leave zoom and browsers that already resize the layout viewport alone.
    if (viewport.scale !== 1 || viewport.height <= 0 || viewport.height >= window.innerHeight - 1) {
      reset();
      return;
    }
    wrapper.style.maxHeight = viewport.height + 'px';
    wrapper.style.marginTop = Math.max(0, viewport.offsetTop) + 'px';
  };
  viewport.addEventListener('resize', fit, { signal });
  viewport.addEventListener('scroll', fit, { signal });
  window.addEventListener('resize', fit, { signal });
  signal.addEventListener('abort', reset, { once: true });
  fit();
}
