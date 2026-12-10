#!/usr/bin/env node
/**
 * Developer / operator CLI to fetch, Ed25519-verify, and stage proprietary ZIPP
 * Runtime Extension packs (`https://github.com/f2i-com/zipp-extensions`) into
 * FormLogic's local web root (`formlogic/ui/public/extensions/`).
 *
 * Mirrors SoftN's `sync-extension-assets.mjs` security guarantees using Node.js
 * built-ins only (zero npm dependencies). Public FormLogic release ZIPs never
 * bundle proprietary extensions; operators install them via `install.php`,
 * Admin -> Platform -> Runtime extensions, or this script after accepting
 * `LicenseRef-ZIPP-Runtime-Proprietary` v1.1.
 *
 * Usage:
 *   node scripts/fetch-zipp-extensions.mjs --accept-license [--all] [--runtime zipp-dotnet,zipp-flash] [--out <dir>] [--clean]
 */
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import zlib from 'node:zlib';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const REPO_ROOT = path.resolve(__dirname, '..');
const DEFAULT_OUT_DIR = path.join(REPO_ROOT, 'formlogic', 'ui', 'public', 'extensions');

const REPOSITORY = 'f2i-com/zipp-extensions';
const REPOSITORY_URL = `https://github.com/${REPOSITORY}`;
const RELEASE_KEY_ID = 'zipp-ext-release-2026-1';
const RELEASE_PUBLIC_KEY_B64URL = 'GbZ9wrpnTokQtWq2wOy-I7VwMiKsagBxdLvpi6Pj8Zg';
const MIN_SEQUENCE = 14;
const PROPRIETARY_LICENSE = 'LicenseRef-ZIPP-Runtime-Proprietary';
const LICENSE_VERSION = '1.1';
const LICENSE_SHA256 = 'ea2f3a011efb858b90249ef89ada6b54c50c9ab99549ce786df8b4e9af98beec';
const ALLOWLISTED = new Set(['zipp-dotnet', 'zipp-flash', 'zipp-android', 'zipp-ios', 'zipp-bi', 'zipp-office']);
const DEFAULT_RUNTIMES = ['zipp-dotnet', 'zipp-flash', 'zipp-android', 'zipp-office', 'zipp-bi'];
const SPKI_ED25519_PREFIX = Buffer.from('302a300506032b6570032100', 'hex');
const UNSAFE_SEGMENTS = new Set(['', '.', '..', '__proto__', 'constructor', 'prototype']);

const sha256Hex = (bytes) => crypto.createHash('sha256').update(bytes).digest('hex');

function apiHeaders(accept) {
  const token = process.env.GITHUB_TOKEN || process.env.GH_TOKEN;
  return {
    Accept: accept,
    'User-Agent': 'formlogic-fetch-zipp-extensions',
    'X-GitHub-Api-Version': '2022-11-28',
    ...(token ? { Authorization: `Bearer ${token}` } : {}),
  };
}

function verifyDetachedEd25519(rawBytes, sig) {
  if (!sig || typeof sig !== 'object') throw new Error('Signature envelope is not an object');
  if (sig.formatVersion !== 1 || sig.algorithm !== 'Ed25519' || sig.encoding !== 'base64url-nopad') {
    throw new Error('Unsupported signature envelope header');
  }
  if (sig.keyId !== RELEASE_KEY_ID) throw new Error(`Untrusted release signing keyId "${sig.keyId}"`);
  if (sig.payloadSha256 !== sha256Hex(rawBytes)) throw new Error('Signed payload SHA-256 mismatch');
  const pub = crypto.createPublicKey({
    key: Buffer.concat([SPKI_ED25519_PREFIX, Buffer.from(RELEASE_PUBLIC_KEY_B64URL, 'base64url')]),
    format: 'der',
    type: 'spki',
  });
  const ok = crypto.verify(null, Buffer.from(rawBytes), pub, Buffer.from(String(sig.signature ?? ''), 'base64url'));
  if (!ok) throw new Error('Ed25519 signature verification failed');
}

function extractZipSafely(buf) {
  let eocd = -1;
  for (let i = buf.length - 22; i >= Math.max(0, buf.length - 65557); i -= 1) {
    if (buf.readUInt32LE(i) === 0x06054b50 && i + 22 + buf.readUInt16LE(i + 20) === buf.length) {
      eocd = i;
      break;
    }
  }
  if (eocd < 0) throw new Error('ZIP End of Central Directory missing');
  const total = buf.readUInt16LE(eocd + 10);
  const cdSize = buf.readUInt32LE(eocd + 12);
  const cdOffset = buf.readUInt32LE(eocd + 16);
  if (total > 256) throw new Error(`Archive entry count ${total} exceeds limit 256`);
  const files = new Map();
  const seenLower = new Map();
  let expanded = 0;
  let pos = cdOffset;
  for (let i = 0; i < total; i += 1) {
    if (buf.readUInt32LE(pos) !== 0x02014b50) throw new Error(`Corrupt ZIP entry ${i}`);
    const verMade = buf.readUInt16LE(pos + 4);
    const flags = buf.readUInt16LE(pos + 8);
    const method = buf.readUInt16LE(pos + 10);
    const crc = buf.readUInt32LE(pos + 16);
    const comp = buf.readUInt32LE(pos + 20);
    const uncomp = buf.readUInt32LE(pos + 24);
    const nameLen = buf.readUInt16LE(pos + 28);
    const extraLen = buf.readUInt16LE(pos + 30);
    const commentLen = buf.readUInt16LE(pos + 32);
    const extAttrs = buf.readUInt32LE(pos + 38);
    const localOff = buf.readUInt32LE(pos + 42);
    if ((flags & 1) !== 0) throw new Error('Encrypted ZIP entry forbidden');
    const name = new TextDecoder('utf-8', { fatal: true }).decode(buf.subarray(pos + 46, pos + 46 + nameLen));
    pos += 46 + nameLen + extraLen + commentLen;
    const hostOs = verMade >> 8;
    const unixMode = (hostOs === 3 || hostOs === 19) ? (extAttrs >>> 16) & 0o170000 : 0;
    if (unixMode === 0o120000 || (extAttrs & 0x0400) !== 0) throw new Error(`Symlink entry forbidden: ${name}`);
    if (name.endsWith('/')) continue;
    if (name.startsWith('/') || name.includes('\\') || name.includes(':') || name.split('/').some((s) => UNSAFE_SEGMENTS.has(s))) {
      throw new Error(`Unsafe ZIP path: ${name}`);
    }
    const lower = name.toLowerCase();
    if (files.has(name) || seenLower.has(lower)) throw new Error(`Duplicate or case-colliding ZIP path: ${name}`);
    seenLower.set(lower, name);
    const dataStart = localOff + 30 + buf.readUInt16LE(localOff + 26) + buf.readUInt16LE(localOff + 28);
    const payload = buf.subarray(dataStart, dataStart + comp);
    const out = method === 0 ? Buffer.from(payload) : method === 8 ? zlib.inflateRawSync(payload, { maxOutputLength: 64 * 1024 * 1024 }) : (() => { throw new Error(`Unsupported ZIP method ${method}`); })();
    if (out.length !== uncomp || (zlib.crc32(out) >>> 0) !== crc) throw new Error(`Corrupt payload for ${name}`);
    expanded += out.length;
    if (expanded > 128 * 1024 * 1024) throw new Error('Expanded archive exceeds 128 MiB limit');
    files.set(name, out);
  }
  return files;
}

async function fetchRepoFile(relPath) {
  const raw = await fetch(`https://raw.githubusercontent.com/${REPOSITORY}/main/${relPath}`, { headers: { 'User-Agent': 'formlogic-fetch-zipp-extensions' } });
  if (raw.ok) return Buffer.from(await raw.arrayBuffer());
  const api = await fetch(`https://api.github.com/repos/${REPOSITORY}/contents/${relPath}`, { headers: apiHeaders('application/vnd.github+json') });
  if (!api.ok) throw new Error(`Could not fetch ${relPath} (HTTP ${api.status})`);
  const data = await api.json();
  return Buffer.from(String(data.content ?? '').replace(/\s+/g, ''), 'base64');
}

async function fetchReleaseAsset(tag, fileName) {
  const rel = await fetch(`https://api.github.com/repos/${REPOSITORY}/releases/tags/${encodeURIComponent(tag)}`, { headers: apiHeaders('application/vnd.github+json') });
  if (rel.ok) {
    const data = await rel.json();
    const asset = (data.assets ?? []).find((a) => a.name === fileName);
    if (asset?.url) {
      const dl = await fetch(asset.url, { headers: apiHeaders('application/octet-stream'), redirect: 'follow' });
      if (dl.ok) return Buffer.from(await dl.arrayBuffer());
    }
  }
  const direct = await fetch(`${REPOSITORY_URL}/releases/download/${encodeURIComponent(tag)}/${encodeURIComponent(fileName)}`, { headers: { 'User-Agent': 'formlogic-fetch-zipp-extensions' }, redirect: 'follow' });
  if (!direct.ok) throw new Error(`Could not download ${tag}/${fileName} (HTTP ${direct.status})`);
  return Buffer.from(await direct.arrayBuffer());
}

async function main() {
  const args = process.argv.slice(2);
  const opt = (name) => {
    const i = args.indexOf(name);
    return i >= 0 ? args[i + 1] : null;
  };
  const outDir = path.resolve(opt('--out') || DEFAULT_OUT_DIR);
  if (args.includes('--clean')) {
    fs.rmSync(outDir, { recursive: true, force: true });
    console.log(`Removed ${outDir} (restored Apache-2.0 core-only state).`);
    return;
  }
  if (!args.includes('--accept-license')) {
    console.error(`Refusing to download proprietary ZIPP Runtime Extensions without --accept-license.`);
    console.error(`Review ${REPOSITORY_URL}/blob/main/LICENSE-RUNTIMES.txt (${PROPRIETARY_LICENSE} v${LICENSE_VERSION}, SHA-256 ${LICENSE_SHA256}) first.`);
    process.exit(1);
  }
  const wanted = args.includes('--all')
    ? [...ALLOWLISTED]
    : opt('--runtime')
      ? opt('--runtime').split(',').map((s) => s.trim()).filter(Boolean)
      : DEFAULT_RUNTIMES;
  for (const id of wanted) {
    if (!ALLOWLISTED.has(id)) throw new Error(`Unsupported runtime "${id}"`);
  }

  const regBytes = await fetchRepoFile('registry.json');
  const regSig = JSON.parse((await fetchRepoFile('registry.sig')).toString('utf8'));
  verifyDetachedEd25519(regBytes, regSig);
  const registry = JSON.parse(regBytes.toString('utf8'));
  if (registry.repository !== REPOSITORY_URL || !Number.isInteger(registry.sequence) || registry.sequence < MIN_SEQUENCE) {
    throw new Error('Signed registry failed integrity or anti-rollback sequence check');
  }

  fs.mkdirSync(outDir, { recursive: true });
  const runtimes = {};
  let licenseBytes = null;
  try {
    const canonical = await fetchRepoFile('LICENSE-RUNTIMES.txt');
    if (sha256Hex(canonical) === LICENSE_SHA256) licenseBytes = canonical;
  } catch {
    // fall back to verified pack LICENSE.txt
  }

  for (const id of wanted) {
    const entry = registry.runtimes?.[id];
    if (!entry) throw new Error(`Runtime ${id} not found in signed registry`);
    console.log(`Downloading & verifying ${id} (${entry.tag})...`);
    const zipBytes = await fetchReleaseAsset(entry.tag, entry.archiveFile);
    if (zipBytes.length !== entry.archiveBytes || sha256Hex(zipBytes) !== entry.archiveSha256) {
      throw new Error(`${id}: archive digest/size mismatch`);
    }
    const sigEnv = JSON.parse((await fetchReleaseAsset(entry.tag, 'runtime-manifest.sig')).toString('utf8'));
    const files = extractZipSafely(zipBytes);
    const manifestBytes = files.get('runtime-manifest.json');
    if (!manifestBytes || sha256Hex(manifestBytes) !== entry.manifestSha256) {
      throw new Error(`${id}: runtime-manifest.json digest mismatch`);
    }
    verifyDetachedEd25519(manifestBytes, sigEnv);
    const manifest = JSON.parse(manifestBytes.toString('utf8'));
    for (const item of manifest.files ?? []) {
      const content = files.get(item.path);
      if (!content || content.length !== item.bytes || sha256Hex(content) !== item.sha256) {
        throw new Error(`${id}: file verification failed for ${item.path}`);
      }
    }
    const dest = path.join(outDir, id, manifest.runtimeVersion);
    const tmp = path.join(outDir, id, `.${manifest.runtimeVersion}.tmp-${process.pid}`);
    fs.rmSync(tmp, { recursive: true, force: true });
    fs.mkdirSync(tmp, { recursive: true });
    for (const [rel, buf] of files) {
      const target = path.join(tmp, ...rel.split('/'));
      fs.mkdirSync(path.dirname(target), { recursive: true });
      fs.writeFileSync(target, buf);
    }
    fs.rmSync(dest, { recursive: true, force: true });
    fs.renameSync(tmp, dest);
    if (!licenseBytes && files.has('LICENSE.txt')) licenseBytes = files.get('LICENSE.txt');
    const prefix = `${id}/${manifest.runtimeVersion}/`;
    runtimes[id] = {
      runtimeId: id,
      displayName: manifest.displayName,
      version: manifest.runtimeVersion,
      adapterApiVersion: manifest.adapterApiVersion,
      tag: entry.tag,
      basePath: prefix,
      entry: manifest.entry,
      manifestPath: `${prefix}runtime-manifest.json`,
      licensePath: `${prefix}LICENSE.txt`,
      noticesPath: `${prefix}THIRD-PARTY-NOTICES.txt`,
      archiveSha256: entry.archiveSha256,
      manifestSha256: entry.manifestSha256,
      signed: true,
      experimental: manifest.experimental === true,
      experimentalNotice: manifest.experimentalNotice ?? null,
      executionModel: manifest.executionModel ?? 'dedicated-worker',
      formats: manifest.supportedInputKinds ?? [],
      optionalModules: manifest.optionalModules ? Object.keys(manifest.optionalModules).sort() : [],
      capabilities: manifest.capabilities ?? { defaultGranted: [] },
      resourceDefaults: manifest.resourceDefaults ?? {},
      sizes: manifest.sizes ?? {},
      license: PROPRIETARY_LICENSE,
      ...(typeof manifest.licenseVersion === 'string' ? { licenseVersion: manifest.licenseVersion } : {}),
      licenseSha256: sha256Hex(files.get('LICENSE.txt')),
      licensing: manifest.licensing,
    };
  }

  if (licenseBytes) fs.writeFileSync(path.join(outDir, 'LICENSE-RUNTIMES.txt'), licenseBytes);
  fs.writeFileSync(
    path.join(outDir, '.htaccess'),
    'Options -Indexes\n<IfModule mod_mime.c>\n  AddType application/wasm .wasm\n  AddType text/javascript .mjs\n</IfModule>\n<IfModule mod_headers.c>\n  Header always set Access-Control-Allow-Origin "*"\n  Header always set X-Content-Type-Options "nosniff"\n</IfModule>\n'
  );
  fs.writeFileSync(
    path.join(outDir, 'catalogue.json'),
    `${JSON.stringify({ catalogueSchemaVersion: 1, generatedAt: new Date().toISOString().replace(/\.\d{3}Z$/, 'Z'), repository: REPOSITORY_URL, license: PROPRIETARY_LICENSE, runtimes }, null, 2)}\n`
  );
  console.log(`Staged ${Object.keys(runtimes).length} verified ZIPP Runtime Extension pack(s) in ${outDir}`);
}

main().catch((err) => {
  console.error(`fetch-zipp-extensions: ${err instanceof Error ? err.message : String(err)}`);
  process.exit(1);
});
