#!/usr/bin/env node
// The guide's SDK and notices are vendored. Its voice engine and model come
// from an independently pinned f2i-com/tts release at build time and are served locally on demand.
import { createHash, randomUUID } from 'node:crypto';
import { existsSync, readFileSync, renameSync, rmSync, writeFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import release from '../formlogic/ui/src/lib/botRelease.json' with { type: 'json' };

const publicBot = fileURLToPath(new URL('../formlogic/ui/public/bot/', import.meta.url));
const digest = bytes => createHash('sha256').update(bytes).digest('hex');

/** Packaging uses check-only mode even if the UI build was skipped. */
export async function prepareBotRelease(directory = publicBot, { check = false, request = fetch, manifest = release } = {}) {
  const { tag, ttsTag, sha256 } = manifest;
  const pending = [];
  for (const name of ['bot-embed.js', 'tts.wasm', 'neural.ttsn']) {
    const file = join(directory, name);
    if (existsSync(file) && digest(readFileSync(file)) === sha256[name]) continue;
    if (check || name === 'bot-embed.js') {
      const source = name === 'bot-embed.js' ? 'bot.computer ' + tag : 'TTS ' + ttsTag;
      throw new Error(`${file} is missing or does not match ${source}. Expected SHA-256 ${sha256[name]}.`);
    }
    const url = `https://github.com/f2i-com/tts/releases/download/${ttsTag}/${name}`;
    const response = await request(url, { signal: AbortSignal.timeout(120_000) });
    if (!response.ok) throw new Error(`Could not fetch ${url} (HTTP ${response.status}).`);
    const bytes = Buffer.from(await response.arrayBuffer());
    if (digest(bytes) !== sha256[name]) throw new Error(`SHA-256 mismatch for ${url}.`);
    pending.push({ file, bytes });
  }
  // Finish all downloads and digest checks before replacing any files.
  for (const { file, bytes } of pending) {
    const temporary = `${file}.${randomUUID()}.tmp`;
    try {
      writeFileSync(temporary, bytes, { flag: 'wx' });
      renameSync(temporary, file);
    } finally {
      rmSync(temporary, { force: true });
    }
  }
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  await prepareBotRelease(publicBot, { check: process.argv.includes('--check') });
  console.log(`Verified bot.computer ${release.tag} SDK, TTS ${release.ttsTag} speech engine and neural voice model.`);
}
