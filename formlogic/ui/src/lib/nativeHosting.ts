import { reviewAppArchive } from './appImportReview';
import { strFromU8, strToU8, zipSync } from 'fflate';
import type { NativeStorageScope } from './nativeAppStorage';

/**
 * A media file its owner's page was given by name, not in base64 (GET …/native?media=refs): the
 * SHA-256 of its bytes (`kept`) and how many there are. A save that sends it back as it is keeps the
 * server's copy, so an app's pictures and models are not uploaded again with every change; its bytes
 * are read only for a download or an editor (lib/nativeMedia's withMediaBytes).
 */
export interface NativeKeptMedia { kept: string; size: number }
/** One of a project's media files: its bytes in base64, or (on its owner's page) named. */
export type NativeMedia = string | NativeKeptMedia;
export interface CatalogueDesign {
  slug: string;
  primary: string;
  secondary: string;
  choices: { name: string; primary: string; secondary: string }[];
}

export interface NativeProject { catalogueDesign?: CatalogueDesign; home?: boolean; version: number; updatedAt?: string; files: Record<string,string>; assets: Record<string, NativeMedia>; access: 'application' | 'members' }
/** A project with every media file's bytes: as a .softn file is read, and as a download or an editor takes it. */
export type NativeProjectBytes = Omit<NativeProject, 'assets'> & { assets: Record<string, string> };

/** Whether a media file is named (NativeKeptMedia) rather than held in base64. */
export function isKeptMedia(value: unknown): value is NativeKeptMedia {
  const named = value as Partial<NativeKeptMedia> | null;
  return typeof named === 'object' && named !== null && typeof named.kept === 'string' && /^[a-f0-9]{64}$/.test(named.kept) && Number.isSafeInteger(named.size) && (named.size as number) >= 0;
}

/** How many bytes a media file is: as named, or as its base64 decodes. */
export function mediaSize(value: NativeMedia): number {
  if (typeof value !== 'string') return value.size;
  const text = value.replace(/\s+/g, '');
  return Math.max(0, Math.floor(text.length * 3 / 4) - (text.endsWith('==') ? 2 : text.endsWith('=') ? 1 : 0));
}
/**
 * What a member's page runs. `media`, from FormLogic v0.1.24, names the app's media pack, fetched
 * whole and unpacked into `assets` before the frame is given them (readMediaPackBytes: each file's
 * bytes, views into the pack); a server before it sends `assets` in the JSON itself, in base64.
 * `listen` and `offers` are the owner's two choices about what the app may ask of FormLogic's own
 * page (settings.softnListen, settings.softnApps): to listen when a person speaks to it, and to
 * offer them the apps it makes. They are the page's to act on and are never sent into the frame.
 */
export interface NativeRuntimeProject { version: number; client: Record<string,string>; assets: NativeMediaFiles; media?: { url: string; sha256: string; size: number; count: number }; access: 'application' | 'members'; storageScope: NativeStorageScope; origins?: string[]; files?: 'ask' | 'allow'; listen?: boolean; listenOnDevice?: boolean; offers?: boolean; formlogic?: NativeFormlogic; site?: { url: string; entry: string; proof: string }; containerBackend?: 'host' }
/** An app's media as its page runs it: each file's bytes, or (from a server before the media pack) its base64. */
export type NativeMediaFiles = Record<string, string | Uint8Array>;

/**
 * What an app asks of FormLogic itself (its manifest's formlogicAi and formlogicPayments), as the
 * runtime GET says: `visitors` has this page mark the app's requests (X-FormLogic-Visitor), so its
 * visitors are known by their browser's cookie; `payments` lets it open FormLogic's wallet.
 */
export interface NativeFormlogic { visitors?: boolean; ai?: boolean; payments?: boolean }

const AI_USE_WORDS: Record<string, string> = { pictures: 'pictures', 'picture-edits': 'picture edits', chat: 'chat', speech: 'speech' };

/**
 * What an app's manifest asks of FormLogic itself, in the owner's words, for the review before it
 * is installed: its AI (formlogicAi) and its payments (formlogicPayments). The server holds an
 * install to their rules (AppFormlogicManifest); this only says what they ask.
 */
export function formlogicAsks(project: Pick<NativeProject, 'files'>): string[] {
  let manifest: Record<string, unknown>;
  try { manifest = record(JSON.parse(project.files['manifest.json'] ?? '{}')) ?? {}; } catch { return []; }
  const asks: string[] = [];
  const ai = record(manifest.formlogicAi);
  if (ai) {
    const uses = Array.isArray(ai.uses) ? ai.uses.map(use => AI_USE_WORDS[String(use)] ?? String(use)) : [];
    const list = uses.length > 1 ? `${uses.slice(0, -1).join(', ')} and ${uses[uses.length - 1]}` : uses.join('');
    asks.push(`Uses AI for ${list || 'its requests'}, once you choose where its AI comes from${typeof ai.purpose === 'string' ? `: ${ai.purpose}` : '.'}`);
  }
  const payments = record(manifest.formlogicPayments);
  if (payments) {
    const items = Array.isArray(payments.items) ? payments.items.map(record).filter((item): item is Record<string, unknown> => !!item)
      .map(item => `${String(item.label ?? item.id)} (${typeof item.priceCents === 'number' ? `${item.priceCents}¢` : '?'})`) : [];
    asks.push(`Takes payments from its visitors' prepaid balance${items.length ? `: ${items.join(', ')}` : ''}${typeof payments.purpose === 'string' ? `. ${payments.purpose}` : ''}`);
  }
  return asks;
}

/** Whether an app's manifest asks for FormLogic's AI (formlogicAi): its owner then chooses where that AI comes from. */
export function declaresFormlogicAi(project: Pick<NativeProject, 'files'>): boolean {
  try { return record(record(JSON.parse(project.files['manifest.json'] ?? '{}'))?.formlogicAi) !== null; } catch { return false; }
}

/** Whether an app's manifest asks to take payments (formlogicPayments): its owner then confirms the prices. */
export function declaresFormlogicPayments(project: Pick<NativeProject, 'files'>): boolean {
  try { return record(record(JSON.parse(project.files['manifest.json'] ?? '{}'))?.formlogicPayments) !== null; } catch { return false; }
}

/**
 * The provider an app's manifest names for the sign-in codes it sends by text
 * (`config.app.verificationProvider`), or null for an app that sends none: only an app that names
 * one has anything for its owner to set up.
 */
export function phoneCodeProvider(project: Pick<NativeProject, 'files'>): string | null {
  try {
    const provider = record(record(record(JSON.parse(project.files['manifest.json'] ?? '{}'))?.config)?.app)?.verificationProvider;
    return typeof provider === 'string' && provider.trim() ? provider.trim() : null;
  } catch { return null; }
}

/**
 * What a project may hold, which the server holds an install to as well (NativeAppService's
 * MAX_* constants; nativeHosting.limits.test.ts keeps the two equal). A game's art and sound run
 * to hundreds of files and tens of megabytes.
 */
export const NATIVE_LIMITS = Object.freeze({
  sourceFiles: 200,
  // An app's server logic is one file: 1.5 MB holds a studio's whole library.
  sourceFileBytes: 1_500_000,
  // The runner reads no more of one migration.
  migrationBytes: 1_000_000,
  mediaFiles: 1000,
  // A scene made in Blender is one .glb of tens of megabytes.
  mediaFileBytes: 32 * 1024 * 1024,
  projectBytes: 64 * 1024 * 1024,
});

/** The pack's first eight bytes (NativeAppService::MEDIA_PACK_MAGIC). */
const MEDIA_PACK_MAGIC = 'FLMEDIA1';

/**
 * An app's media pack as the frame takes its media: each file's path to its bytes, views into
 * `buffer` (not copies). A frame from SoftN v0.0.41 takes them so (its ready's `mediaBytes: 1`);
 * HostedAppFrame turns them into base64 for one before it. Refused whole when it is not a pack, when
 * a file runs past its end, or when a path is not one the frame serves; the server wrote it from a
 * project it had checked, so either is a damaged copy.
 */
export function readMediaPackBytes(buffer: ArrayBuffer): Record<string, Uint8Array> {
  const bytes = new Uint8Array(buffer);
  const bad = (why: string) => new Error(`The app's media could not be read (${why}).`);
  if (bytes.length < 12 || strFromU8(bytes.subarray(0, 8)) !== MEDIA_PACK_MAGIC) throw bad('not a media pack');
  const headerLength = new DataView(buffer, bytes.byteOffset + 8, 4).getUint32(0, false);
  if (12 + headerLength > bytes.length) throw bad('its index runs past its end');
  let header: unknown;
  try { header = JSON.parse(strFromU8(bytes.subarray(12, 12 + headerLength))); } catch { throw bad('its index is not JSON'); }
  const files = (record(header)?.files);
  if (!Array.isArray(files)) throw bad('it has no index of files');
  const body = 12 + headerLength;
  const assets: Record<string, Uint8Array> = {};
  for (const entry of files) {
    const file = record(entry);
    const path = file?.path, offset = file?.offset, size = file?.size;
    if (typeof path !== 'string' || (!HOSTED_MEDIA.test(path) && !CONTAINER_PACK_ASSET_PATH.test(path)) || path.includes('..') || !Number.isSafeInteger(offset) || !Number.isSafeInteger(size) || (offset as number) < 0 || (size as number) < 0) throw bad('a file in it is not one an app may have');
    const start = body + (offset as number), end = start + (size as number);
    if (end > bytes.length) throw bad(`${path} runs past its end`);
    assets[path] = bytes.subarray(start, end);
  }
  return assets;
}

/** An app's media pack with each file's bytes in base64, as a frame before SoftN v0.0.41 takes them. */
export function readMediaPack(buffer: ArrayBuffer): Record<string, string> {
  return Object.fromEntries(Object.entries(readMediaPackBytes(buffer)).map(([path, bytes]) => [path, bytesToBase64(bytes)]));
}

/** base64 of bytes, a chunk at a time (String.fromCharCode takes only so many at once). */
export function bytesToBase64(bytes: Uint8Array): string {
  let binary = '';
  for (let at = 0; at < bytes.length; at += 8192) binary += String.fromCharCode(...bytes.subarray(at, Math.min(at + 8192, bytes.length)));
  return btoa(binary);
}

/**
 * The pack of every media file its owner's page reads for a download or an editor (GET
 * …/native/media, NativeAppService::ownerMediaPack): each file's bytes by the SHA-256 its index
 * names, which is how the page's project names them (NativeKeptMedia). The bytes are views into
 * `buffer`, not copies. Refused whole when it is not a pack or a file runs past its end.
 */
export function readOwnerMediaPack(buffer: ArrayBuffer): Map<string, Uint8Array> {
  const bytes = new Uint8Array(buffer);
  const bad = (why: string) => new Error(`The app's media could not be read (${why}). Try again in a moment.`);
  if (bytes.length < 12 || strFromU8(bytes.subarray(0, 8)) !== MEDIA_PACK_MAGIC) throw bad('not a media pack');
  const headerLength = new DataView(buffer, 8, 4).getUint32(0, false);
  if (12 + headerLength > bytes.length) throw bad('its index runs past its end');
  let header: unknown;
  try { header = JSON.parse(strFromU8(bytes.subarray(12, 12 + headerLength))); } catch { throw bad('its index is not JSON'); }
  const files = record(header)?.files;
  if (!Array.isArray(files)) throw bad('it has no index of files');
  const body = 12 + headerLength;
  const found = new Map<string, Uint8Array>();
  for (const entry of files) {
    const file = record(entry);
    const offset = file?.offset, size = file?.size, kept = file?.kept;
    if (typeof kept !== 'string' || !/^[a-f0-9]{64}$/.test(kept) || !Number.isSafeInteger(offset) || !Number.isSafeInteger(size) || (offset as number) < 0 || (size as number) < 0) throw bad('a file in it is not named');
    const start = body + (offset as number), end = start + (size as number);
    if (end > bytes.length) throw bad('a file runs past its end');
    found.set(kept, bytes.subarray(start, end));
  }
  return found;
}
export interface NativeRecordField { name: string; type: string; primary: boolean; required: boolean; defaultValue: string | null; auto: boolean; readOnly: boolean }
export interface NativeRecordDetail { values: Record<string, string | null>; revision: string; fields: NativeRecordField[] }
/**
 * A page of records. `offset` is the offset the server actually used (it
 * clamps requests past its browsing window), `limit` is the page size and
 * `offsetLimit` the window: the furthest offset a page may start at. `end`
 * says why the page ends: more pages follow, the table ended, or the window's
 * limit was reached with rows beyond it. Older servers send only `hasMore`.
 * `readOnly` is true for the shared demo: records can be browsed, not changed.
 */
export interface NativeRecords { schema?: { fields: NativeRecordField[]; primaryKey: string[]; canCreate: boolean }; keys?: (Record<string, string> | null)[]; installed?: boolean; tables: string[]; columns?: string[]; rows?: Record<string, unknown>[]; hasMore?: boolean; offset?: number; end?: 'more' | 'end' | 'limit'; limit?: number; offsetLimit?: number; readOnly?: boolean }
/**
 * The app's tables with their sizes (GET …/native/records?summary=1). `summary` is absent for an
 * app with no database: `backend: false` then says its data is kept in each person's browser.
 */
export interface NativeDataSummary { installed?: boolean; tables: string[]; backend?: boolean; readOnly?: boolean; summary?: { tables: { name: string; rows: number; columns: number }[]; bytes: number; hiddenTables: number } }
/** How a filter compares a column with its value. `empty` (NULL or no text) and `notEmpty` take no value. */
export type NativeFilterOp = 'eq' | 'ne' | 'contains' | 'starts' | 'gt' | 'gte' | 'lt' | 'lte' | 'empty' | 'notEmpty';
export interface NativeFilter { column: string; op: NativeFilterOp; value?: string }
export interface NativeSort { column: string; dir: 'asc' | 'desc' }
/** What the data manager asks of a table: which page, in what order, and which rows (`q` and every filter must hold). */
export interface NativeBrowseQuery { offset?: number; limit?: number; sort?: NativeSort | null; q?: string; filters?: NativeFilter[] }
/**
 * A page of a table for the data manager: a page of records, plus `total` (rows in the table),
 * `matching` (rows that pass the search and filters), `stamps` (one per row, in step with `rows`
 * and `keys`: what deleting several rows sends back, null where the row has no usable key), `cut`
 * (row index to the columns whose text is a 400-character preview), `sort` (what was applied, null
 * for the table's own order) and `hiddenColumns` (how many columns are never shown).
 */
export interface NativeBrowse extends NativeRecords { total?: number; matching?: number; stamps?: (string | null)[]; cut?: Record<string, string[]>; sort?: NativeSort | null; hiddenColumns?: number }
/** `primaryKey` is the column's place in the key (from 1) or 0. `hidden`: its values are never shown. */
export interface NativeStructureColumn { name: string; type: string; notNull: boolean; defaultValue: string | null; primaryKey: number; hidden: boolean; generated: boolean }
/** `origin` is SQLite's: `c` (CREATE INDEX), `u` (a UNIQUE constraint), `pk`. */
export interface NativeStructureIndex { name: string; unique: boolean; origin: string; columns: string[] }
export interface NativeForeignKey { columns: string[]; table: string; to: string[]; onUpdate: string; onDelete: string }
/** A table's shape (GET …/native/records?table=T&view=structure). `referencedBy`: the shown tables whose foreign keys point here. */
export interface NativeStructure { table: string; rows: number; columns: NativeStructureColumn[]; indexes: NativeStructureIndex[]; foreignKeys: NativeForeignKey[]; referencedBy: { table: string; columns: string[]; to: string[] }[]; readOnly?: boolean }
/**
 * A source file name the app host keeps (the server holds uploads to the same rule,
 * NativeAppService::SOURCE_PATH): a SoftN app's pages (.html, or .ui in an app made before SoftN's
 * HTML pages), page logic (.js, or .logic; .py), stylesheets, JSON, seed data, and a backend's
 * .logic and .sql. All of it is text the app's frame or runner is handed, never a file this site serves.
 */
const SOURCE_KINDS = /\.(html|ui|js|jsx|vue|mjs|cjs|ts|tsx|logic|py|php|phtml|rs|toml|css|json|sql|xdb)$/;
const CONTAINER_BACKEND_RUNTIMES = ['php', 'javascript', 'typescript', 'rust', 'python'] as const;
const isHostConfig = (path: string) => path.toLowerCase() === 'private/config.json';
const SOURCE_PATH = /^(?:[a-zA-Z0-9_-]+\/)*[a-zA-Z0-9_.-]+\.(?:html|ui|js|jsx|vue|mjs|cjs|ts|tsx|logic|py|php|phtml|rs|toml|css|json|sql|xdb)$/;
/**
 * An `.htaccess` an app with a container backend keeps, in any folder of the project: the rules its
 * author wrote for who may ask for its files. The server holds it to the same name and size
 * (NativeAppService::HTACCESS_PATH, MAX_HTACCESS_BYTES), applies it, and never sends it to a page.
 */
const HTACCESS_PATH = /^(?:[a-zA-Z0-9_-]+\/)*\.htaccess$/;
const HTACCESS_BYTES = 64 * 1024;
/** Why a name cannot be a source file of a hosted project, or null when it can: the rule an upload is held to. */
export function sourceNameProblem(path: string): string | null {
  if (isHostConfig(path)) return 'This name is reserved for the host key file. Choose it separately when importing a database.';
  // Kept for an app with a container backend; the server says so for any other.
  if (HTACCESS_PATH.test(path)) return null;
  if (!SOURCE_KINDS.test(path)) return 'A source file ends in .html, .ui, .js, .jsx, .vue, .mjs, .cjs, .ts, .tsx, .logic, .py, .php, .phtml, .rs, .toml, .css, .json, .sql or .xdb.';
  if (!SOURCE_PATH.test(path) || path.includes('..')) return 'A file name is letters, digits, - _ and . with folders before it (pages/about.html), and never two dots together.';
  return null;
}
/** The private tree: backend code, which runs only under a server block. */
const PRIVATE_TREE = /^(server|backend|private)\//i;
/**
 * The media the app host serves an app's page: the SoftN frame's own list (SoftN's
 * apps/formlogic-host/src/media.ts, WebAssembly modules from v0.0.41), and the server holds
 * uploads to the same one. Beside them, `.softn` archives: apps a web app's page nests
 * (`<softn-app src="assets/widgets/clock.softn">`). The web frame puts every media file in the
 * app's archive under its own path, and SoftN runs a nested one in a container of its own, from
 * the SoftN release after v0.0.52. One is bytes kept with the app, held to a media file's limits,
 * never a source file and never run by the server.
 */
export const HOSTED_MEDIA = /^assets\/(?:[a-zA-Z0-9_-]+\/)*[a-zA-Z0-9_.-]+\.(?:png|jpe?g|gif|webp|avif|ico|bmp|svg|hdr|exr|mp3|wav|ogg|opus|aac|flac|m4a|mp4|webm|woff2?|ttf|otf|glb|gltf|obj|stl|fbx|bin|wgsl|txt|md|wasm|softn|swf|zbc)$/i;

/** Safe relative asset path pattern accepted in server-built media packs for v2 container & `applicationRuntime` apps. */
const CONTAINER_PACK_ASSET_PATH = /^(?!private\/|server\/|backend\/|site\/)(?:[a-zA-Z0-9_-]+\/)*[a-zA-Z0-9_.-]+\.(?:png|jpe?g|gif|webp|avif|ico|bmp|svg|hdr|exr|mp3|wav|ogg|opus|aac|flac|m4a|mp4|webm|woff2?|ttf|otf|glb|gltf|obj|stl|fbx|bin|wgsl|txt|md|wasm|softn|swf|zbc|exe|dll|apk|dex|jar|ipa|xlsx|xlsm|xlsb|xls|mdb|accdb|bas|cls|vba|pbix|pbit|zip)$/i;

const SAFE_RELATIVE_ASSET_PATH = /^(?!private\/|server\/|backend\/|site\/)(?:[a-zA-Z0-9_-]+\/)*[a-zA-Z0-9_.-]+$/i;

const CONTAINER_MEDIA_EXTENSIONS = new Set([
  'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'ico', 'bmp', 'svg', 'hdr', 'exr',
  'mp3', 'wav', 'ogg', 'opus', 'aac', 'flac', 'm4a', 'mp4', 'webm',
  'woff', 'woff2', 'ttf', 'otf', 'glb', 'gltf', 'obj', 'stl', 'fbx', 'wgsl', 'wasm', 'softn',
  'swf', 'zbc',
]);

const CONTAINER_DECLARED_ASSET_EXTENSIONS = new Set([
  'txt', 'md', 'bin',
  'exe', 'dll', 'swf', 'zbc', 'apk', 'dex', 'jar', 'ipa',
  'xlsx', 'xlsm', 'xlsb', 'xls', 'mdb', 'accdb', 'bas', 'cls', 'vba', 'pbix', 'pbit', 'zip',
]);

const EXTENSION_RUNTIME_EXTENSIONS: Readonly<Record<string, readonly string[]>> = {
  'zipp-dotnet': ['exe', 'dll'],
  'zipp-flash': ['swf', 'zbc'],
  'zipp-android': ['apk', 'dex', 'jar'],
  'zipp-ios': ['ipa'],
  'zipp-office': ['xlsx', 'xlsm', 'xlsb', 'xls', 'mdb', 'accdb', 'bas', 'cls', 'vba'],
  'zipp-bi': ['pbix', 'pbit', 'zip'],
};

/**
 * Whether `path` is an allowlisted binary/media asset for either a standalone
 * `manifest.applicationRuntime` bundle or a SoftN v2 web container bundle
 * (`engine: 2` / `container: true`). Mirrors `NativeAppService::isExtensionRuntimeAsset`.
 */
export function isExtensionRuntimeAsset(path: string, manifest: Record<string, unknown> | null): boolean {
  if (!path || path.length > 240 || path.includes('..') || !SAFE_RELATIVE_ASSET_PATH.test(path)) return false;
  if (!manifest) return false;
  const dot = path.lastIndexOf('.');
  if (dot <= 0) return false;
  const ext = path.slice(dot + 1).toLowerCase();

  // 1. Standalone manifest.applicationRuntime bundle
  const ar = record(manifest.applicationRuntime);
  if (ar && ar.adapterApiVersion === 1 && typeof ar.id === 'string') {
    const allowedExts = EXTENSION_RUNTIME_EXTENSIONS[ar.id];
    const entry = ar.entry;
    if (
      allowedExts &&
      allowedExts.includes(ext) &&
      typeof entry === 'string' &&
      entry.length > 0 &&
      entry.length <= 240 &&
      !entry.includes('..') &&
      SAFE_RELATIVE_ASSET_PATH.test(entry)
    ) {
      if (path === entry) return true;
      const slash = entry.lastIndexOf('/');
      if (slash > 0 && path.startsWith(entry.slice(0, slash + 1))) return true;
    }
  }

  // 2. SoftN v2 web container bundle: allow safe non-private media or extension-runtime payloads
  //    explicitly declared in `manifest.files.assets` (or `manifest.icon`), e.g. FlashArcade.softn.
  const isV2Container = manifest.engine === 2 || manifest.container === true || ar !== null;
  if (!isV2Container) return false;
  const icon = typeof manifest.icon === 'string' ? manifest.icon.replace(/\\/g, '/').replace(/^(?:\.\/|\/)+/, '') : null;
  if (icon && icon === path && CONTAINER_MEDIA_EXTENSIONS.has(ext)) return true;
  if (CONTAINER_MEDIA_EXTENSIONS.has(ext) || CONTAINER_DECLARED_ASSET_EXTENSIONS.has(ext)) {
    const filesObj = record(manifest.files);
    const declared = filesObj?.assets;
    if (Array.isArray(declared)) {
      return declared.some((item) => typeof item === 'string' && item.replace(/\\/g, '/').replace(/^(?:\.\/|\/)+/, '') === path);
    }
  }
  return false;
}

/** An app a page nests, by its ending: kept under assets/ with the app's other media (HOSTED_MEDIA). */
const NESTED_APP = /\.softn$/i;

/** The endings that are media and nothing else: pictures, sound, video, fonts, 3D models and WebAssembly modules (not text, Markdown, shader or .bin files). */
const MEDIA_BY_KIND = /\.(?:png|jpe?g|gif|webp|avif|ico|bmp|svg|hdr|exr|mp3|wav|ogg|opus|aac|flac|m4a|mp4|webm|woff2?|ttf|otf|glb|gltf|obj|stl|fbx|wasm)$/i;

const NATIVE_CAPABILITIES = ['sql', 'crypto', 'time', 'trusted-client-ip', 'transaction-scope', 'photos'];
const record = (value: unknown): Record<string, unknown> | null => value !== null && typeof value === 'object' && !Array.isArray(value) ? value as Record<string, unknown> : null;

/**
 * Why a manifest's backend is not one this host runs, in the owner's words, or null when it is.
 * The server holds an install to the same rules; read here first, a file it would refuse is
 * refused before any app is made for it.
 */
export function backendProblem(manifest: Record<string, unknown>, files: Record<string, unknown>): string | null {
  const hasServer = 'server' in manifest;
  const hasBackend = 'backend' in manifest;
  if (hasServer && hasBackend) {
    return 'Declare either a server block or a backend block in manifest.json, not both.';
  }
  if (hasBackend) {
    const backend = record(manifest.backend);
    if (!backend) return 'manifest.json\'s backend must be a JSON object.';
    // SoftN reads a backend's `runtime` and `entry` and nothing else for them. This host once took
    // `engine` and `entrypoint` in their place; the runner never did, so such an app was refused
    // as it was installed (for a capability it never asked for) and would run on no other SoftN
    // host. Said here by the name to write, as the server says it.
    for (const [alias, key] of [['engine', 'runtime'], ['entrypoint', 'entry']] as const) {
      if (alias in backend && !(key in backend)) return `manifest.json's backend names its ${key} as "${alias}", which SoftN does not read, so the app would run on no SoftN host. Rename "${alias}" to "${key}".`;
    }
    const runtime = String(backend.runtime ?? '').trim().toLowerCase();
    if (!CONTAINER_BACKEND_RUNTIMES.includes(runtime as typeof CONTAINER_BACKEND_RUNTIMES[number])) {
      return `manifest.json's backend.runtime must be one of: ${CONTAINER_BACKEND_RUNTIMES.join(', ')}.`;
    }
    const entry = backend.entry;
    if (typeof entry !== 'string' || !entry || entry.includes('..') || !Object.hasOwn(files, entry)) {
      return 'manifest.json\'s backend.entry must name an existing file in the project.';
    }
    // The folder the backend lives in, which stays on the server: a folder of the project, named as
    // its folders are (no "..", no leading "/", no drive letter), at most as long as a file's name
    // may be (240). Empty is none declared; then the entry's own folder is the backend's.
    const root = backend.root;
    if (root !== undefined && root !== null && root !== '' && (typeof root !== 'string' || root.length > 240 || !/^(?:[a-zA-Z0-9_-]+\/)*[a-zA-Z0-9_-]+\/?$/.test(root))) {
      return 'manifest.json\'s backend.root must name a folder in the project, such as "api" or "server/api": no "..", no leading "/" or drive letter, and at most 240 characters.';
    }
    if ('routes' in backend) {
      if (!Array.isArray(backend.routes) || backend.routes.length > 64 || backend.routes.some(r => typeof r !== 'string' || !r.startsWith('/') || r.length > 256)) {
        return 'Each entry in manifest.json\'s backend.routes must be a path starting with "/".';
      }
    }
    if ('databases' in manifest) {
      if (!Array.isArray(manifest.databases) || manifest.databases.length > 8) {
        return 'manifest.json\'s databases must be a list of database definitions.';
      }
      for (const dbDef of manifest.databases) {
        const dbObj = record(dbDef);
        if (!dbObj) return 'Each entry in manifest.json\'s databases must be an object.';
        if (dbObj.seedSql !== undefined && dbObj.seedSql !== null) {
          if (typeof dbObj.seedSql !== 'string' || !dbObj.seedSql || dbObj.seedSql.includes('..') || !Object.hasOwn(files, dbObj.seedSql)) {
            return 'A database seedSql must name an existing .sql file in the project.';
          }
        }
      }
    }
    return null;
  }
  if (!hasServer) return null;
  const server = record(manifest.server);
  const requires = record(server?.requires);
  const database = record(server?.database);
  const lead = 'This app\'s backend is not one FormLogic runs';
  const needs = 'A hosted backend needs a project whose manifest.json server block has "requires": { "apiVersion": 1, "capabilities": [...] }, an "entry" under server/ ending in .logic, and "database": { "kind": "private-sqlite" }.';
  if (!server || requires?.apiVersion !== 1) return `${lead}: its API version is unsupported. ${needs}`;
  // JSON reads 1.0 as 1 here, but the server reads it as a fraction and refuses it.
  if (typeof files['manifest.json'] === 'string' && /"apiVersion"\s*:\s*1[.eE]/.test(files['manifest.json'])) return `${lead}: write its "apiVersion" as 1, a whole number.`;
  const entry = server.entry;
  if (typeof entry !== 'string' || !entry.startsWith('server/') || !entry.endsWith('.logic') || !(entry in files)) return `${lead}: its entry should be a server/….logic file in the app. ${needs}`;
  const capabilities = requires.capabilities;
  const unknown = Array.isArray(capabilities) ? capabilities.filter(name => !NATIVE_CAPABILITIES.includes(String(name))) : null;
  if (!unknown) return `${lead}: it lists no capabilities. ${needs}`;
  if (unknown.length) return `${lead}: it asks for ${unknown.map(String).join(', ')}, which this host does not offer (it offers ${NATIVE_CAPABILITIES.join(', ')}).`;
  if (record(server.sync)?.enabled) return `${lead}: it turns on server sync, which this host does not offer.`;
  if (database?.kind !== 'private-sqlite') return `${lead}: it needs "database": { "kind": "private-sqlite" }. ${needs}`;
  const migrations = database.migrations ?? [];
  if (!Array.isArray(migrations)) return `${lead}: server.database.migrations must be a list of SQL files under server/migrations/.`;
  const seen = new Set<string>();
  for (const path of migrations) {
    if (typeof path !== 'string') return `${lead}: each migration must name a SQL file under server/migrations/.`;
    if (!path.startsWith('server/migrations/') || !path.endsWith('.sql') || !Object.hasOwn(files, path)) {
      return `${lead}: its migration ${path} is not a server/migrations/….sql file in the app.`;
    }
    if (seen.has(path)) return `${lead}: ${path} is listed more than once in server.database.migrations.`;
    seen.add(path);
  }
  return null;
}

/**
 * A .softn file as a project this host installs: a SoftN app with a backend of its own, or one
 * with none (all client, run in the member's page). Every refusal names the file it is about.
 */
export async function importNativeProject(file: File): Promise<NativeProjectBytes> {
  const { files, review } = reviewAppArchive(new Uint8Array(await file.arrayBuffer()));
  // FormLogic's own named backend actions belong to a Forms app's App Studio.
  if (review.backend === 'actions') throw new Error('This project uses named backend actions. Import it from your Forms app in App Studio → Screens → Hosting & app tools.');
  const source: Record<string,string> = {};
  const assets: Record<string,string> = {};
  const sourceDecoder = new TextDecoder('utf-8', { fatal: true });
  // The project's .htaccess files, whose place is decided once the manifest is read (below).
  const rules: Record<string, Uint8Array> = {};
  // Pre-parse manifest.json so valid `applicationRuntime` guest binaries (e.g. .exe, .swf, .apk,
  // .xlsx) declared in the manifest can be accepted alongside normal assets without weakening the
  // strict media allowlist on ordinary apps.
  let earlyManifest: Record<string, unknown> | null = null;
  if (files['manifest.json']) {
    try { earlyManifest = record(JSON.parse(sourceDecoder.decode(files['manifest.json']))); } catch { earlyManifest = null; }
  }
  // The server's limits, read here first so a file it would refuse makes no app.
  let total = 0;
  for (const [path, bytes] of Object.entries(files)) {
    // A previous host's key can accompany a database import, separately from its source.
    if (isHostConfig(path)) continue;
    if (HTACCESS_PATH.test(path)) {
      rules[path] = bytes;
      continue;
    }
    // .xdb is the app's seed data: JSON text kept with it.
    if (SOURCE_KINDS.test(path)) {
      if (!SOURCE_PATH.test(path) || path.includes('..')) throw new Error(`${path}: this host keeps file names made of letters, digits, '-', '_' and '.' (never two dots together). Rename it and try again.`);
      if (bytes.length > NATIVE_LIMITS.sourceFileBytes) throw new Error(`${path} is larger than this host keeps (1.5 MB per source file).`);
      if (path.startsWith('server/migrations/') && path.endsWith('.sql') && bytes.length > NATIVE_LIMITS.migrationBytes) throw new Error(`${path} is larger than a migration may be (1 MB). Split it into two migrations.`);
      try {
        source[path] = sourceDecoder.decode(bytes);
      } catch {
        throw new Error(`${path} is not UTF-8 text. Save the source file as UTF-8 and import it again.`);
      }
    } else if (path.startsWith('assets/') || isExtensionRuntimeAsset(path, earlyManifest)) {
      if (path.includes('..')) throw new Error(`${path}: this host keeps file names without two dots together. Rename it and try again.`);
      if (!HOSTED_MEDIA.test(path) && !isExtensionRuntimeAsset(path, earlyManifest)) throw new Error(`${path} cannot be hosted with this app: its media can be pictures (PNG, JPEG, GIF, WebP, AVIF, ICO, BMP, SVG, HDR, EXR), sound (MP3, WAV, Ogg, Opus, AAC, FLAC, M4A), video (MP4, WebM), fonts (WOFF, WOFF2, TTF, OTF), 3D models (glTF, GLB, BIN, OBJ, STL, FBX), WebAssembly modules (WASM), Flash movies (SWF, ZBC), apps its page nests (SOFTN), and WGSL, text and Markdown files.`);
      if (bytes.length > NATIVE_LIMITS.mediaFileBytes) throw new Error(`${path} is larger than this host keeps (${NATIVE_LIMITS.mediaFileBytes / 1024 / 1024} MB per media file).`);
      let binary = '';
      for (let offset=0;offset<bytes.length;offset+=8192) binary += String.fromCharCode(...bytes.subarray(offset,offset+8192));
      assets[path] = btoa(binary);
    } else if (!/^(README|LICENSE|NOTICE)(\.|$)/.test(path)) {
      // A picture, sound, video, font or model outside assets/ (an icon beside the manifest is the
      // usual one): said as that, with where it goes, since removing it would leave the app
      // without it. Only for what can be nothing but media: a .txt, .md or .bin may be notes or
      // a backend's data, and nothing under the private tree is ever advised into assets/, which
      // every visitor is sent.
      if (MEDIA_BY_KIND.test(path) && !PRIVATE_TREE.test(path) && !path.startsWith('site/') && !path.includes('..') && HOSTED_MEDIA.test(`assets/${path}`)) throw new Error(`${path} is a kind of file this host cannot keep with an app where it is: an app's pictures, sound, video, fonts, models and WebAssembly modules go under assets/. Move it to assets/${path}, change what names it (manifest.json's "icon", or the page that uses it), and try again.`);
      // An app the page nests, kept where SoftN's own example keeps one (widgets/clock.softn): this
      // host keeps it with the app's media, and the page names it by that path.
      if (NESTED_APP.test(path) && !PRIVATE_TREE.test(path) && !path.startsWith('site/') && !path.includes('..') && HOSTED_MEDIA.test(`assets/${path}`)) throw new Error(`${path} is an app this one nests, which this host keeps with the app's media, under assets/. Move it to assets/${path}, have the page that runs it name it there (<softn-app src="/assets/${path}">), and try again.`);
      throw new Error(`${path} is a kind of file this host cannot keep with an app. Remove it from the project ZIP and try again.`);
    } else continue;
    total += bytes.length;
  }
  let manifest: Record<string, unknown> = {};
  try { manifest = record(JSON.parse(source['manifest.json'] ?? '{}')) ?? {}; } catch { /* the review above read it */ }
  // An app with a container backend keeps its .htaccess files: the host applies their rules to
  // requests for the backend's scripts and never sends a page what they deny (or the rules
  // themselves). Dropped, as they once were, what their author protected was protected by nothing.
  // Any other app's is the one a static package carries for the web server it was made for: left
  // out where it sits beside the manifest, and refused in a folder, as before.
  for (const [path, bytes] of Object.entries(rules)) {
    if (!record(manifest.backend)) {
      if (path === '.htaccess') continue;
      throw new Error(`${path} is a kind of file this host cannot keep with an app. Remove it from the project ZIP and try again.`);
    }
    if (bytes.length > HTACCESS_BYTES) throw new Error(`${path} is larger than this host reads of an .htaccess (64 KB), so none of its rules would be applied. Shorten it.`);
    try {
      source[path] = sourceDecoder.decode(bytes);
    } catch {
      throw new Error(`${path} is not UTF-8 text. Save the source file as UTF-8 and import it again.`);
    }
    total += bytes.length;
  }
  const sources = Object.keys(source).length, media = Object.keys(assets).length;
  if (sources > NATIVE_LIMITS.sourceFiles) throw new Error(`This app has ${sources} source files; this host keeps up to ${NATIVE_LIMITS.sourceFiles}.`);
  if (media > NATIVE_LIMITS.mediaFiles) throw new Error(`This app has ${media} media files; this host keeps up to ${NATIVE_LIMITS.mediaFiles}.`);
  if (total > NATIVE_LIMITS.projectBytes) throw new Error(`This app is ${(total / 1024 / 1024).toFixed(1)} MB; this host keeps apps up to ${NATIVE_LIMITS.projectBytes / 1024 / 1024} MB.`);
  // The lengths are the server's (NativeAppService::MAX_MANIFEST_ID, MAX_BACKEND_IDENTITY). An
  // editable copy FormLogic exports of its own app is named `formlogic_` and the hex of where it
  // came from (lib/softn/project.ts), 134 characters and more: at 120 it could not be imported
  // back. An app with a server block runs under its id, and its keys are named after it.
  if (manifest.id != null && (typeof manifest.id !== 'string' || !/^[a-zA-Z0-9._-]{1,256}$/.test(manifest.id))) throw new Error('manifest.json\'s id can only be letters, digits, \'.\', \'_\' and \'-\' (up to 256 of them).');
  if ('server' in manifest && typeof manifest.id === 'string' && manifest.id.length > 120) throw new Error('manifest.json\'s id is longer than an app with a server block can run under (120 characters): its keys are named after it. Give it a shorter id.');
  const backendRecord = record(manifest.backend);
  const backendRuntime = backendRecord ? String(backendRecord.runtime ?? backendRecord.engine ?? '').trim().toLowerCase() : '';
  const hasContainerBackend = CONTAINER_BACKEND_RUNTIMES.includes(backendRuntime as typeof CONTAINER_BACKEND_RUNTIMES[number]);
  const badPy = Object.keys(source).find(path => path.endsWith('.py') && PRIVATE_TREE.test(path) && !(hasContainerBackend && backendRuntime === 'python' && /^backend\//i.test(path)));
  if (badPy) throw new Error('Python is a client logic language; the app backend stays JavaScript.');
  if (!('server' in manifest) && !('backend' in manifest)) {
    const backendFile = Object.keys(source).find(path => PRIVATE_TREE.test(path));
    if (backendFile) throw new Error(`${backendFile} is backend code, but manifest.json has no server block to run it. Add one, or remove the file.`);
  }
  const problem = backendProblem(manifest, source);
  if (problem) throw new Error(problem);
  return { version: 0, files: source, assets, access: 'application' };
}

/**
 * Owner project export: source and media, without databases or host credentials. Every media
 * file's bytes are needed: a project from its owner's page has them read first (withMediaBytes).
 */
export function exportNativeProject(project: NativeProjectBytes): Uint8Array {
  const files: Record<string, Uint8Array> = Object.fromEntries(Object.entries(project.files).filter(([path]) => !isHostConfig(path)).map(([path, source]) => [path, strToU8(source)]));
  for (const [path, encoded] of Object.entries(project.assets)) files[path] = Uint8Array.from(atob(encoded), character => character.charCodeAt(0));
  return zipSync(files);
}
