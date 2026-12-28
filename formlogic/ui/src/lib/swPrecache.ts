// What the service worker leaves out of its precache (vite.config.ts), read from the build's own graph.
//
// The precache is downloaded on every first visit and again, for what changed, on every update, so
// it holds what works with no connection: forms, the app runtime, Home, the form builder. The parts
// listed here are nothing without the server. They are not downloaded until somebody opens one, and
// are kept from then on (the build cache rule beside the precache).
//
// By the graph and not by file name: a chunk these parts share with any other page stays in.

/** Loaded on demand (`import()`), from src/. swPrecache.test.ts holds each to a file that exists. */
export const SERVER_ONLY_PARTS = [
  'components/admin/AdminActingBoundary.tsx', 'components/admin/AdminConfirmHost.tsx', 'components/admin/AdminRecordCounts.tsx',
  'components/builder/PackImportModal.tsx',
  'components/ui/MonacoEditorImpl.tsx',
  'pages/admin/AdminActivity.tsx', 'pages/admin/AdminDoctor.tsx', 'pages/admin/AdminLayout.tsx', 'pages/admin/AdminOverview.tsx',
  'pages/admin/AdminPlatform.tsx', 'pages/admin/AdminUpgrade.tsx', 'pages/admin/AdminUserDetail.tsx', 'pages/admin/AdminUsers.tsx',
  'pages/AiSetupPage.tsx', 'pages/AokieGuidePage.tsx', 'pages/Billing.tsx', 'pages/ConnectAiWizard.tsx', 'pages/DatabaseImportPage.tsx',
  'pages/Docs.tsx', 'pages/Industries.tsx', 'pages/OAuthAuthorize.tsx', 'pages/OAuthDeviceApprove.tsx', 'pages/PackDetailPage.tsx',
  'pages/PackGalleryPage.tsx', 'pages/SoftnDirectoryApprove.tsx', 'pages/Suites.tsx', 'pages/verify/PluginVerifyPage.tsx',
  'pages/apps/AppCreateStart.tsx', 'pages/apps/AppDeploySettings.tsx', 'pages/apps/AppRelationsManager.tsx', 'pages/apps/AppRoleEditor.tsx',
  'pages/apps/AppStudio.tsx', 'pages/apps/AppUserManager.tsx', 'pages/apps/IndependentReview.tsx', 'pages/apps/SoftnAppWorkspace.tsx',
  'pages/apps/SuiteHandoff.tsx',
  'pages/diagrams/DiagramPage.tsx', 'pages/diagrams/DiagramsEntry.tsx', 'pages/diagrams/DiagramsIndex.tsx', 'pages/flows/FlowsWorkspace.tsx',
];

export interface BuiltChunk {
  fileName: string;
  isEntry: boolean;
  /** The module an `import()` of this chunk names. */
  facadeModuleId: string | null;
  imports: readonly string[];
  dynamicImports: readonly string[];
  css: Iterable<string>;
}

/** The build's files that only a server-only part reaches. */
export function serverOnlyFiles(chunks: readonly BuiltChunk[], parts: readonly string[] = SERVER_ONLY_PARTS): Set<string> {
  const byName = new Map(chunks.map((chunk) => [chunk.fileName, chunk]));
  const isPart = (chunk: BuiltChunk) => {
    const module = chunk.facadeModuleId?.replaceAll('\\', '/');
    return !!module && parts.some((part) => module.endsWith(`/src/${part}`));
  };
  const kept = new Set<BuiltChunk>();
  const queue = chunks.filter((chunk) => chunk.isEntry);
  for (let chunk = queue.pop(); chunk; chunk = queue.pop()) {
    if (kept.has(chunk)) continue;
    kept.add(chunk);
    for (const name of chunk.imports) if (byName.has(name)) queue.push(byName.get(name)!);
    for (const name of chunk.dynamicImports) {
      const target = byName.get(name);
      if (target && !isPart(target)) queue.push(target);
    }
  }
  const filesOf = (chunk: BuiltChunk) => [chunk.fileName, ...chunk.css];
  const keptFiles = new Set([...kept].flatMap(filesOf));
  return new Set(chunks.filter((chunk) => !kept.has(chunk)).flatMap(filesOf).filter((file) => !keptFiles.has(file)));
}
