import { hasHostedActions, hostedPackageFromArchive } from './hostedActionArchive';
import { unzipSync, strFromU8 } from 'fflate';

export interface AppImportReview {
  name: string;
  root: string;
  fileCount: number;
  expandedBytes: number;
  assets: number;
  backend: 'native' | 'actions' | 'client';
  routes: number;
  migrations: number;
  capabilities: string[];
  blockers: string[];
}

const object = (value: unknown): Record<string, unknown> => value !== null && typeof value === 'object' && !Array.isArray(value) ? value as Record<string, unknown> : {};
const list = (value: unknown): unknown[] => Array.isArray(value) ? value : [];
const textExtensions = /\.(ui|logic|json)$/i;
// Python client logic is lower-case only, matching the backend and runtime.
const isTextSource = (path: string) => textExtensions.test(path) || path.endsWith('.py');
const metadata = /^(README|LICENSE|NOTICE)(\.|$)/i;
const privatePath = /^(server|backend|private)\//i;
const EXTENSION_RUNTIME_EXTENSIONS: Readonly<Record<string, readonly string[]>> = {
  'zipp-dotnet': ['exe', 'dll'],
  'zipp-flash': ['swf', 'zbc'],
  'zipp-android': ['apk', 'dex', 'jar'],
  'zipp-ios': ['ipa'],
  'zipp-office': ['xlsx', 'xlsm', 'xlsb', 'xls', 'mdb', 'accdb', 'bas', 'cls', 'vba'],
  'zipp-bi': ['pbix', 'pbit', 'zip'],
};
const SAFE_RUNTIME_ENTRY = /^(?!private\/|server\/|backend\/|site\/)(?:[a-zA-Z0-9_-]+\/)*[a-zA-Z0-9_.-]+$/i;

/**
 * Whether `manifest` declares a valid standalone `applicationRuntime` bundle (e.g. a `.exe` for
 * `zipp-dotnet`, `.swf` for `zipp-flash`, `.apk` for `zipp-android`, etc.) whose binary entry file
 * is present in the archive, so it does not require a `.html` or `.ui` page as `main`.
 */
function hasStandaloneRuntimeEntry(
  manifest: Record<string, unknown>,
  archive: Record<string, Uint8Array>,
  root: string,
): boolean {
  const ar = object(manifest.applicationRuntime);
  const id = typeof ar.id === 'string' ? ar.id : '';
  const allowedExts = EXTENSION_RUNTIME_EXTENSIONS[id];
  if (!allowedExts || ar.adapterApiVersion !== 1) return false;
  const entry = typeof ar.entry === 'string' ? ar.entry : '';
  if (!entry || entry.length > 240 || entry.includes('..') || !SAFE_RUNTIME_ENTRY.test(entry)) return false;
  const dot = entry.lastIndexOf('.');
  if (dot <= 0 || !allowedExts.includes(entry.slice(dot + 1).toLowerCase())) return false;
  if (!archive[root + entry]) return false;
  if (manifest.main !== undefined && manifest.main !== null && manifest.main !== '') {
    if (typeof manifest.main !== 'string') return false;
    const isPage = /\.(ui|html)$/.test(manifest.main) && Boolean(archive[root + manifest.main]);
    if (manifest.main !== entry && !isPage) return false;
  }
  return true;
}

/** Inspect only; never execute app source, strip a private backend, or mutate a draft. */
export function reviewAppArchive(bytes: Uint8Array): { review: AppImportReview; files: Record<string, Uint8Array> } {
  // Room for the largest project the app host keeps (NATIVE_LIMITS: 64 MB, a thousand media files
  // and two hundred source files) and its folders: a game's pictures and sound barely compress, so
  // its archive is near its expanded size.
  if (bytes.byteLength > 80 * 1024 * 1024) throw new Error('Choose an archive under 80 MB for import review.');
  let size = 0;
  let count = 0;
  const paths = new Set<string>();
  const archive = unzipSync(bytes, { filter(entry) {
    size += entry.originalSize;
    if (++count > 1500 || size > 72 * 1024 * 1024) throw new Error('This archive exceeds the review limit (72 MB expanded / 1,500 entries).');
    const path = entry.name;
    if (path.startsWith('/') || path.includes('\\') || path.includes(':') || path.includes('\0') || path.split('/').some(part => part === '..' || part === '.')) throw new Error('The archive contains an invalid file path.');
    if (paths.has(path)) throw new Error('The archive contains duplicate file paths.');
    paths.add(path);
    return !path.endsWith('/');
  } });
  const candidates = Object.keys(archive).filter(path => /(^|\/)manifest\.json$/.test(path)).flatMap(path => {
    if (archive[path].length > 200000) return [];
    try {
      const manifest = object(JSON.parse(strFromU8(archive[path])));
      const root = path.slice(0, -'manifest.json'.length);
      // A SoftN app's first page: .html, .ui in an app made before SoftN's HTML pages, or a
      // standalone `applicationRuntime` binary entry (e.g. .exe / .swf / .apk / .xlsx / .pbix).
      const hasPageMain = typeof manifest.main === 'string' && /\.(ui|html)$/.test(manifest.main) && Boolean(archive[root + manifest.main]);
      return hasPageMain || hasStandaloneRuntimeEntry(manifest, archive, root) ? [{ manifest, root }] : [];
    } catch { return []; }
  });
  if (candidates.length !== 1) throw new Error(candidates.length ? 'This archive contains several apps. Export one app per project ZIP.' : 'No app manifest that names a page of the app as its main (a .html or .ui file) was found.');
  const { manifest, root } = candidates[0];
  const files = Object.fromEntries(Object.entries(archive).filter(([path]) => path.startsWith(root)).map(([path, data]) => [path.slice(root.length), data]));
  const names = Object.keys(files);
  const server = object(manifest.server);
  const requirements = object(server.requires);
  const namedActions = hasHostedActions(files) && Object.keys(server).length === 0;
  if (namedActions) hostedPackageFromArchive(files);
  const native = Object.keys(server).length > 0 || (!namedActions && names.some(path => privatePath.test(path)));
  const assets = names.filter(path => !isTextSource(path) && !metadata.test(path) && !privatePath.test(path));
  const expandedBytes = Object.values(files).reduce((sum, value) => sum + value.length, 0);
  let permissions: Record<string, unknown> = {};
  try { permissions = object(object(JSON.parse(strFromU8(files['permission.json'] ?? new Uint8Array()))).permissions); } catch { /* backend validation reports malformed source if imported */ }
  const enabledPermissions = Object.entries(permissions).filter(([, value]) => value === true || object(value).enabled === true).map(([name]) => name);
  const blockers: string[] = [];
  if (native) blockers.push('This app uses a native private backend. Use Native app hosting in Hosting & app tools to preserve its routes, application sign-in and SQLite migrations. This editor accepts named FormLogic backend actions.');
  if (assets.length) blockers.push(`${assets.length} media or other asset files need asset hosting. The current host accepts .ui, .logic, .py and .json client files.`);
  if (enabledPermissions.length) blockers.push(`The app requests ${enabledPermissions.join(', ')} access. The current hosted runtime grants only its FormLogic backend bridge; these permissions need an explicit host integration.`);
  if (expandedBytes > 2 * 1024 * 1024 || names.length > 100 || names.some(path => isTextSource(path) && files[path].length > 200000)) blockers.push('This app exceeds the current hosting limits (2 MB total, 100 files, 200 KB per text file).');
  return { files, review: {
    name: typeof manifest.name === 'string' ? manifest.name.slice(0, 120) : 'Imported app', root, fileCount: names.length, expandedBytes,
    assets: assets.length, backend: native ? 'native' : namedActions ? 'actions' : 'client', routes: list(server.routes).length,
    migrations: list(object(server.database).migrations).length,
    capabilities: list(requirements.capabilities).filter((value): value is string => typeof value === 'string'), blockers,
  } };
}
