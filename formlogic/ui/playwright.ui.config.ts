import { defineConfig } from '@playwright/test';

// Run the responsive UI checks against a fresh copy of the production SPA.
// The full-stack suite still runs these specs with the rest of e2e/ on release.
const baseURL = 'http://127.0.0.1:4173';

export default defineConfig({
  testDir: './e2e',
  testMatch: [
    'landing-responsive.spec.ts',
    'demo-catalogue.spec.ts',
    'industries.spec.ts',
    'suites.spec.ts',
    'marketplace-sandbox.spec.ts',
    'guide-voice.spec.ts',
    'auth-responsive.spec.ts',
    'form-creation-project.spec.ts',
    'builder-fields.spec.ts',
    'workspace-redesign.spec.ts',
    'app-studio-design.spec.ts',
    'app-settings-design.spec.ts',
    'automations-design.spec.ts',
    'settings-design.spec.ts',
    'account-tools-design.spec.ts',
    'admin-panel-ui.spec.ts',
    'public-docs-navigation.spec.ts',
    'public-form-layout.spec.ts',
    'packs-dashboard.spec.ts',
  ],
  webServer: {
    command: 'npm run preview -- --host 127.0.0.1 --port 4173 --strictPort',
    url: baseURL,
    env: { VITE_API_PROXY_TARGET: 'off' },
  },
  use: {
    baseURL,
    browserName: 'chromium',
    serviceWorkers: 'block',
    screenshot: 'only-on-failure',
    trace: 'retain-on-failure',
  },
  reporter: 'list',
  timeout: 60_000,
  expect: { timeout: 15_000 },
});
