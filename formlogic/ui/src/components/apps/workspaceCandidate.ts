import { workspaceManifests } from './workspaceManifests.generated';
import { workspaceRelease } from './workspaceRelease.generated';

const knownManifests = [...workspaceManifests, ...workspaceRelease];

/**
 * Avoid discovery calls on unrelated standalone apps. Public manifests omit database metadata.
 * The host still checks installation, backend bytes, schema, ownership and every grant.
 */
export function workspaceCandidate(raw: string | undefined, appId: string | undefined): boolean {
  if (!raw || !appId) return false;
  try {
    const manifest: unknown=JSON.parse(raw);
    if (!manifest || typeof manifest!=='object' || Array.isArray(manifest)) return false;
    const data=manifest as Record<string,unknown>;
    const backend=data.backend as { runtime?:unknown; entry?:unknown } | undefined;
    if (backend?.runtime!=='php' || (backend.entry!==undefined && backend.entry!=='backend/index.php')) return false;
    return knownManifests.some(([slug,version,schema,kind,mining])=>{
      if (data.version!==version) return false;
      if ('databases' in data && (!Array.isArray(data.databases) || data.databases[0]?.schemaVersion!==schema)) return false;
      if ('workspace' in data && (!mining || (data.workspace as {version?:unknown}|null)?.version!==1)) return false;
      if (kind==='id') return data.id===slug;
      return data.slug===slug && (!('id' in data) || data.id==='formlogic.app.'+appId);
    });
  } catch {
    return false;
  }
}
