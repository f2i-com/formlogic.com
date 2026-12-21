import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { mkdtempSync, readFileSync, readdirSync, rmdirSync, unlinkSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { prepareBotRelease } from './fetch-bot-release.mjs';

const files = { 'bot-embed.js': 'sdk', 'tts.wasm': 'speech', 'neural.ttsn': 'model' };
const manifest = {
  tag: 'v1.2.3',
  ttsTag: 'v2.3.4',
  sha256: Object.fromEntries(Object.entries(files).map(([name, data]) =>
    [name, createHash('sha256').update(data).digest('hex')])),
};

function fixture(t) {
  const dir = mkdtempSync(join(tmpdir(), 'formlogic-bot-'));
  t.after(() => {
    for (const file of readdirSync(dir)) unlinkSync(join(dir, file));
    rmdirSync(dir);
  });
  writeFileSync(join(dir, 'bot-embed.js'), files['bot-embed.js']);
  return dir;
}

test('installs the independently pinned TTS pair, reuses it offline and detects incomplete distribution files', async t => {
  const dir = fixture(t);
  const requests = [];
  const request = async url => {
    requests.push(url);
    return new Response(files[url.split('/').at(-1)]);
  };
  await prepareBotRelease(dir, { manifest, request });
  await prepareBotRelease(dir, { manifest, request });
  await prepareBotRelease(dir, { manifest, request, check: true });
  unlinkSync(join(dir, 'neural.ttsn'));
  await assert.rejects(prepareBotRelease(dir, { manifest, request, check: true }), /neural\.ttsn/);
  assert.deepEqual(requests, [
    'https://github.com/f2i-com/tts/releases/download/v2.3.4/tts.wasm',
    'https://github.com/f2i-com/tts/releases/download/v2.3.4/neural.ttsn',
  ]);
});

test('a corrupt model leaves the previous engine untouched', async t => {
  const dir = fixture(t);
  writeFileSync(join(dir, 'tts.wasm'), 'old');
  const request = async url => new Response(url.endsWith('tts.wasm') ? files['tts.wasm'] : 'damaged');
  await assert.rejects(prepareBotRelease(dir, { manifest, request }), /SHA-256 mismatch.*neural\.ttsn/);
  assert.equal(readFileSync(join(dir, 'tts.wasm'), 'utf8'), 'old');
  assert.deepEqual(readdirSync(dir).sort(), ['bot-embed.js', 'tts.wasm']);
});

test('refuses to overwrite a mismatched vendored SDK', async t => {
  const dir = fixture(t);
  writeFileSync(join(dir, 'bot-embed.js'), 'old');
  await assert.rejects(prepareBotRelease(dir, { manifest, request: assert.fail }), /bot-embed\.js.*v1\.2\.3/);
});
