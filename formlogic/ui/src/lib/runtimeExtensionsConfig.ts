import { api, type RuntimeExtensionsPublicConfig } from './api';

/** Session cache for `/api/runtime-extensions/config` so web-container mounts don't repeat the lookup. */
let runtimeExtConfigCache: Promise<RuntimeExtensionsPublicConfig | null> | null = null;

export function invalidateRuntimeExtensionsConfigCache(): void {
  runtimeExtConfigCache = null;
}

export function loadRuntimeExtensionsConfig(): Promise<RuntimeExtensionsPublicConfig | null> {
  if (typeof api.getRuntimeExtensionsConfig !== 'function') {
    return Promise.resolve(null);
  }
  if (!runtimeExtConfigCache) {
    runtimeExtConfigCache = api
      .getRuntimeExtensionsConfig()
      .then((res) => (res.data && typeof res.data.installed === 'boolean' ? res.data : null))
      .catch(() => null);
  }
  return runtimeExtConfigCache;
}
