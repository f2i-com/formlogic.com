import type { AvatarSpeech } from '../../lib/narratorSpeech';
import { positionNarratorPanel } from './narratorStudioLayout';

type CompanionState = {
  companion: 'aria' | 'nova' | 'custom';
  seed?: string;
  avatar?: string;
  mode: 'idle' | 'listening' | 'thinking' | 'speaking';
  compact: boolean;
};
interface Portrait {
  setState(state: CompanionState): void;
  dispose(): void;
}
type Renderer = { createCompanion(canvas: HTMLCanvasElement, readSpeech: () => AvatarSpeech): Portrait };
const rendererPath = '/narrator-speech/companion.js';

// The renderer validates individual cosmetics. Admit only a bounded, flat object here.
function validAvatar(json: string): boolean {
  if (!json || json.length > 8192) return false;
  try {
    const avatar = JSON.parse(json);
    if (!avatar || typeof avatar !== 'object' || Array.isArray(avatar)) return false;
    const fields = Object.entries(avatar);
    return fields.length > 0 && fields.every(([key, value]) =>
      !['__proto__', 'prototype', 'constructor'].includes(key) &&
      (typeof value === 'string' || typeof value === 'boolean' || Number.isFinite(value)));
  } catch { return false; }
}

/** The iframe supplies layout and appearance. The playhead and voice data stay here. */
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
      const { companion, mode, seed, avatar } = input;
      if ((companion !== 'aria' && companion !== 'nova' && companion !== 'custom') ||
          (seed !== undefined && (typeof seed !== 'string' || !/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(seed))) ||
          (avatar !== undefined && (typeof avatar !== 'string' || !validAvatar(avatar))) ||
          (companion === 'custom' ? (seed === undefined) === (avatar === undefined) : seed !== undefined || avatar !== undefined) ||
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
        portrait.setState({ companion, mode, compact: input.compact === true, seed, avatar });
        return true;
      } catch (error) {
        if (current === serial) clear();
        throw error;
      }
    },
    dispose() { serial++; clear(); },
  };
}
