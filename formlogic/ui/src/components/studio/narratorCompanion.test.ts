// @vitest-environment jsdom
import { expect, it, vi } from 'vitest';
import { createCompanionPanel } from './narratorCompanion';

const portrait = vi.hoisted(() => ({ setState: vi.fn(), dispose: vi.fn() }));
vi.mock('/narrator-speech/companion.js', () => ({ createCompanion: () => portrait }));

const layout = { left: 0, top: 0, width: 200, height: 200, clipLeft: 0, clipTop: 0, clipRight: 0, clipBottom: 0 };
const custom = { layout, companion: 'custom', mode: 'idle', compact: true };
const avatar = JSON.stringify({ hairStyle: 'pixie', eyeSize: 1.05, headsetMic: false });
const seed = '12345678-1234-1234-1234-123456789abc';

it('uses one portrait for a bot import, a saved seed and a built-in companion', async () => {
  const panel = document.createElement('div');
  const view = createCompanionPanel(panel, () => null);
  await view.update({ ...custom, avatar, extra: 'ignored' });
  expect(portrait.setState).toHaveBeenLastCalledWith({ companion: 'custom', mode: 'idle', compact: true, avatar });
  await view.update({ ...custom, seed });
  expect(portrait.setState).toHaveBeenLastCalledWith({ companion: 'custom', mode: 'idle', compact: true, seed });
  await view.update({ ...custom, companion: 'aria' });
  expect(portrait.setState).toHaveBeenLastCalledWith({ companion: 'aria', mode: 'idle', compact: true });
  expect(panel.querySelectorAll('canvas')).toHaveLength(1);
  view.dispose();
  expect(panel.hidden).toBe(true);
});

it('rejects missing, ambiguous, nested and oversized portrait data before rendering', async () => {
  const panel = document.createElement('div');
  const view = createCompanionPanel(panel, () => null);
  portrait.setState.mockClear();
  for (const fields of [
    {}, { seed: 'bad' }, { seed, avatar }, { companion: 'aria', avatar },
    ...[{}, 'not JSON', '[]', '{}', '{"eyes":{}}', '{"__proto__":true}', '{"a":1e999}',
      JSON.stringify({ hairStyle: 'a'.repeat(8192) })].map(avatar => ({ avatar })),
  ]) {
    await expect(view.update({ ...custom, ...fields })).rejects.toThrow('Unknown Narrator companion');
    expect(panel.hidden).toBe(true);
  }
  expect(portrait.setState).not.toHaveBeenCalled();
});
