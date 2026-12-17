/** Playback analysis stays in the page that owns the local voice. */
export type AvatarSpeech = { speech: unknown; time: number } | null;

interface NarratorSpeech {
  speak: (text: string, companion?: unknown, settings?: unknown) => Promise<void>;
  stopSpeaking: () => void;
  audioUnlocked: () => boolean;
  unlockAudio: () => Promise<void>;
  speechLevel: () => number;
  readAvatarSpeech: () => AvatarSpeech;
  transcribeWav: (audio: Uint8Array, signal: AbortSignal) => Promise<string>;
}

const modulePath = '/narrator-speech/index.js';
let modulePromise: Promise<NarratorSpeech> | undefined;

export function loadNarratorSpeech(): Promise<NarratorSpeech> {
  return modulePromise ??= import(/* @vite-ignore */ modulePath).catch((error) => {
    modulePromise = undefined;
    throw error;
  });
}

// The operator installs the SDK and names one server-issued app ID. The guest supplies neither.
export async function isInstalledNarrator(appId: string): Promise<boolean> {
  if (!appId) return false;
  const controller = new AbortController();
  const timer = window.setTimeout(() => controller.abort(), 2500);
  try {
    const response = await fetch('/narrator-speech/config.json', { cache: 'no-store', redirect: 'error', signal: controller.signal });
    if (!response.ok) return false;
    return (await response.json())?.appId === appId;
  } catch {
    return false;
  } finally {
    window.clearTimeout(timer);
  }
}
