import type { AvatarSpeech } from '../../lib/narratorSpeech';
import { positionNarratorPanel } from './narratorStudioLayout';

type CompanionState = {
  companion: 'aria' | 'nova' | 'custom';
  seed?: string;
  mode: 'idle' | 'listening' | 'thinking' | 'speaking';
  compact: boolean;
};
interface Portrait {
  setState(state: CompanionState): void;
  dispose(): void;
}
type Renderer = { createCompanion(canvas: HTMLCanvasElement, readSpeech: () => AvatarSpeech): Portrait };
const rendererPath = '/narrator-speech/companion.js';

/** The iframe sends only its measured slot. The playhead and voice data never leave their owner. */
export function createCompanionPanel(panel: HTMLElement, readSpeech: () => AvatarSpeech) {
  let portrait: Portrait | undefined;
  let serial = 0;
  function clear() {
    portrait?.dispose();
    portrait = undefined;
    panel.replaceChildren();
    panel.hidden = true;
  }
  return {
    async update(input: Record<string, unknown>) {
      const current = ++serial;
      positionNarratorPanel(panel, input.layout);
      if (panel.hidden) { clear(); return false; }
      const { companion, mode } = input;
      const seed = typeof input.seed === 'string' ? input.seed : undefined;
      if ((companion !== 'aria' && companion !== 'nova' && companion !== 'custom') ||
          (companion === 'custom' && (!seed || !/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(seed))) ||
          (mode !== 'idle' && mode !== 'listening' && mode !== 'thinking' && mode !== 'speaking')) {
        clear();
        throw new Error('Unknown Narrator companion or state.');
      }
      try {
        if (!portrait) {
          const renderer: Renderer = await import(/* @vite-ignore */ rendererPath);
          if (current !== serial) return false;
          const canvas = document.createElement('canvas');
          canvas.setAttribute('data-narrator-companion', '');
          canvas.style.cssText = 'display:block;width:100%;height:100%';
          panel.replaceChildren(canvas);
          portrait = renderer.createCompanion(canvas, readSpeech);
        }
        portrait.setState({ companion, mode, compact: input.compact === true, seed });
        return true;
      } catch (error) {
        if (current === serial) clear();
        throw error;
      }
    },
    dispose() { serial++; clear(); },
  };
}
