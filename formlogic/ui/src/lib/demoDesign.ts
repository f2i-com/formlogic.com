import type { RefObject } from 'react';
import type { MarketplaceDemoSession } from './api';
import type { CatalogueDesign } from './nativeHosting';
import type { SoftnBrand } from '../types/app';
import { luminance, parseHex } from './color';
import { isLogoPng } from '../components/apps/brandLogo';

export type DemoDesignPreview = {
  design: CatalogueDesign;
  apply: (value: SoftnBrand) => Promise<boolean>;
};

// Match CatalogueBrand::render, including its contrast and tint choices.
function colours(main: string, accent: string) {
  const light = (hex: string) => luminance(parseHex(hex)!);
  const on = (hex: string) => light(hex) > .179 ? '#000000' : '#ffffff';
  const rgb = parseHex(main)!;
  const mix = (hex: string, weight: number, base = 255) =>
    '#' + Object.values(hex === main ? rgb : parseHex(hex)!).map(channel =>
      Math.round(weight * channel + (1 - weight) * base).toString(16).padStart(2, '0'),
    ).join('');
  let ink = main;
  for (let step = 1; step <= 10 && light(ink) > .115; step++) ink = mix(main, 1 - step / 10, 0);
  return {
    primary: main, secondary: accent, ink, on: on(main), 'on-secondary': on(accent),
    soft: mix(main, .12), paper: mix(accent, .065),
  };
}

/** The server vouches for the template and supplies the palette. An opaque
 * sandbox can offer a document-bound port, never dictate options or settings.
 * Only the visitor's explicit Apply sends the preview to that one document. */
export function subscribeDemoDesign(
  frame: RefObject<HTMLIFrameElement | null>,
  session: MarketplaceDemoSession,
  setPreview: (preview: DemoDesignPreview | null) => void,
) {
  const design = session.catalogueDesign;
  if (!design || design.slug !== session.slug || session.renderMode !== 'sandbox_web') return;
  let active: MessagePort | undefined;
  let serial = 0;
  let pending: ((ok: boolean) => void) | undefined;
  const offer = (event: MessageEvent) => {
    if (event.origin !== 'null' || !event.source || event.source !== frame.current?.contentWindow ||
      event.data !== 'fl-demo:design' || event.ports.length !== 1 || active) return;
    const port = active = event.ports[0];
    port.onmessage = reply => {
      if (reply.data === serial) pending?.(true);
    };
    setPreview({
      design,
      async apply({ primary, secondary, logo }) {
        if (active !== port || pending || (logo !== undefined && !isLogoPng(logo))) return false;
        const hex = /^#[a-f0-9]{6}$/i;
        if ((primary !== undefined || secondary !== undefined) && (!hex.test(primary ?? '') || !hex.test(secondary ?? ''))) return false;
        const palette = primary && secondary ? colours(primary, secondary) : null;
        return new Promise<boolean>(resolve => {
          const timeout = window.setTimeout(() => pending?.(false), 3000);
          pending = ok => {
            window.clearTimeout(timeout);
            pending = undefined;
            resolve(ok);
          };
          try {
            port.postMessage({ id: ++serial, colours: palette, logo });
          } catch {
            pending(false);
          }
        });
      },
    });
  };
  window.addEventListener('message', offer);
  return () => {
    window.removeEventListener('message', offer);
    pending?.(false);
    active?.close();
    active = undefined;
    setPreview(null);
  };
}
