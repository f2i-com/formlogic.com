import { useCallback, useEffect, useRef, useState } from 'react';
import { loadNarratorSpeech } from '../../lib/narratorSpeech';

type Speech = Awaited<ReturnType<typeof loadNarratorSpeech>>;
type Utterance = { id: number; speaking: boolean; error?: string; audio?: Speech };

// The SDK has one output context per page, including when two app views share that page.
let stopCurrentOutput: (() => void) | null = null;

export function useNarratorSpeech() {
  const job = useRef<Utterance>({ id: 0, speaking: false });
  const [needsActivation, setNeedsActivation] = useState(false);
  const stop = useCallback(function stop() {
    const current = job.current;
    if (current.speaking) {
      current.speaking = false;
      current.audio?.stopSpeaking();
    }
    if (stopCurrentOutput === stop) stopCurrentOutput = null;
    setNeedsActivation(false);
  }, []);
  useEffect(() => stop, [stop]);

  const say = useCallback((value: unknown, companion?: unknown, settings?: unknown) => {
    if (typeof value !== 'string' || !value.trim()) throw new Error('Choose some text to read aloud.');
    if (value.length > 2000) throw new Error('Read up to 2,000 characters at a time.');
    stopCurrentOutput?.();
    stopCurrentOutput = stop;
    const current: Utterance = { id: job.current.id + 1, speaking: true };
    job.current = current;
    void (async () => {
      let timer = 0;
      try {
        const speech = await loadNarratorSpeech();
        if (!current.speaking) return;
        current.audio = speech;
        timer = window.setTimeout(() => {
          if (current.speaking && !speech.audioUnlocked()) setNeedsActivation(true);
        }, 350);
        await speech.speak(value, companion, settings);
      } catch (error) {
        if (current.speaking) current.error = error instanceof Error ? error.message : 'Could not play speech.';
      } finally {
        window.clearTimeout(timer);
        if (current === job.current && current.speaking) {
          current.speaking = false;
          if (stopCurrentOutput === stop) stopCurrentOutput = null;
          setNeedsActivation(false);
        }
      }
    })();
    return { id: current.id, speaking: true };
  }, [stop]);

  const activate = useCallback(() => {
    const current = job.current;
    if (current.speaking && current.audio) {
      void current.audio.unlockAudio().then(() => {
        if (current === job.current) setNeedsActivation(false);
      }, (error) => {
        if (current === job.current && current.speaking) {
          current.error = error instanceof Error ? error.message : 'Audio was unavailable.';
          stop();
        }
      });
    }
  }, [stop]);

  const status = useCallback((id: unknown) => {
    const current = job.current;
    if (id !== current.id) return { speaking: false };
    return { speaking: current.speaking, error: current.error, level: current.speaking ? current.audio?.speechLevel() ?? 0 : 0 };
  }, []);
  const readAvatarSpeech = useCallback(() => {
    const current = job.current;
    return current.speaking && stopCurrentOutput === stop ? current.audio?.readAvatarSpeech?.() ?? null : null;
  }, [stop]);
  return { say, stop, status, readAvatarSpeech, needsActivation, activate };
}
