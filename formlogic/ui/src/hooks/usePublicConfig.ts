import { useEffect, useState } from 'react';
import { api, DEFAULT_PLATFORM_PLANS, type PlatformPlans } from '../lib/api';

/**
 * Public, pre-auth instance configuration refreshed on mount from /api/health (so it works on the
 * landing / signup / forgot-password screens before login). Cached at module scope to seed the next view while it refreshes.
 */
export interface PublicConfig {
  /** BETA_MODE=true: Cloud is free and payments are disabled. */
  betaMode: boolean;
  /** The server accepts passwordless entry to the shared demo workspace. */
  demoEnabled: boolean;
  plans: PlatformPlans;
  /** Whether transactional email can actually be sent (MAIL_FROM_ADDRESS + a delivery path). */
  emailConfigured: boolean;
  /** Address to contact for manual help when email isn't configured. */
  supportEmail: string;
  /** The admin closed the site for maintenance (file-backed flag on the server). */
  maintenanceMode: boolean;
  /** The admin's visitor-facing maintenance message (shown on embeds + the app shell). */
  maintenanceMessage: string | null;
}

// Defaults are the "don't scare anyone" values: assume email works (so we don't wrongly tell users
// to email support on an instance that can send mail, e.g. when /health is unreachable or old).
const DEFAULTS: PublicConfig = {
  betaMode: false,
  demoEnabled: false,
  plans: DEFAULT_PLATFORM_PLANS,
  emailConfigured: true,
  supportEmail: 'hello@formlogic.com',
  maintenanceMode: false,
  maintenanceMessage: null,
};

let cached: PublicConfig | null = null;
/** The read on its way: parts of one page that mount together ask once (the landing page has two). */
let reading: ReturnType<typeof api.healthCheck> | null = null;

function readHealth(): ReturnType<typeof api.healthCheck> {
  reading ??= api.healthCheck().finally(() => { reading = null; });
  return reading;
}

export function usePublicConfig(): PublicConfig {
  // Only advertise the workspace demo when the current server confirms it.
  const [cfg, setCfg] = useState<PublicConfig>(() => ({ ...(cached ?? DEFAULTS), demoEnabled: false }));
  useEffect(() => {
    /* Refresh on mount so admin edits appear without restarting the SPA. */
    let active = true;
    readHealth()
      .then((res) => {
        if (!active) return;
        cached = {
          betaMode: !!res.data?.betaMode,
          demoEnabled: res.data?.demoEnabled === true,
          plans: res.data?.plans ?? DEFAULT_PLATFORM_PLANS,
          // Only treat email as unconfigured when the backend explicitly says so.
          emailConfigured: res.data?.emailConfigured !== false,
          supportEmail: res.data?.supportEmail || DEFAULTS.supportEmail,
          maintenanceMode: !!res.data?.maintenanceMode,
          maintenanceMessage: res.data?.maintenanceMessage || null,
        };
        setCfg(cached);
      })
      .catch(() => { /* health unreachable — keep safe defaults */ });
    return () => { active = false; };
  }, []);
  return cfg;
}
