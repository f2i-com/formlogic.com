// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({
  getOverview: vi.fn(),
  issue: vi.fn(),
  revoke: vi.fn(),
  reinstate: vi.fn(),
  verify: vi.fn(),
  getExtensions: vi.fn(),
  installExtensions: vi.fn(),
  removeExtensions: vi.fn(),
  updateExtensionSettings: vi.fn(),
  success: vi.fn(),
  error: vi.fn(),
}));

vi.mock('../../lib/api', () => ({
  api: {
    adminGetRuntimeLicenses: mocks.getOverview,
    adminIssueRuntimeLicense: mocks.issue,
    adminRevokeRuntimeLicense: mocks.revoke,
    adminReinstateRuntimeLicense: mocks.reinstate,
    adminVerifyRuntimeLicense: mocks.verify,
    adminGetRuntimeExtensions: mocks.getExtensions,
    adminInstallRuntimeExtensions: mocks.installExtensions,
    adminRemoveRuntimeExtensions: mocks.removeExtensions,
    adminUpdateRuntimeExtensionsSettings: mocks.updateExtensionSettings,
  },
}));
vi.mock('../../lib/timezone', () => ({
  useAdminTimezone: () => 'UTC',
  formatDateTimeInZone: (d: string) => d,
}));
vi.mock('../../stores/toastStore', () => ({
  toast: { success: mocks.success, error: mocks.error },
}));

import { AdminRuntimeLicensesCard } from './AdminRuntimeLicensesCard';

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;

const BASE_EXTENSIONS_STATUS = {
  supported: true,
  webRootResolved: true,
  sodiumAvailable: true,
  curlAvailable: true,
  zipAvailable: true,
  installedCount: 0,
  installedRuntimes: [],
  catalogueReady: false,
  catalogueUrl: '/extensions/catalogue.json',
  updatesAvailable: 0,
  checkedRemote: false,
  remoteRegistrySequence: null,
  remoteError: null,
  license: {
    identifier: 'LicenseRef-ZIPP-Runtime-Proprietary',
    version: '1.1',
    sha256: 'ea2f3a011efb858b90249ef89ada6b54c50c9ab99549ce786df8b4e9af98beec',
    url: 'https://github.com/f2i-com/zipp-extensions/blob/main/LICENSE-RUNTIMES.txt',
    repository: 'https://github.com/f2i-com/zipp-extensions',
    licensor: 'Website Live Pty Ltd',
    abn: '71 656 677 280',
    acn: '656 677 280',
    summaryPoints: [
      'Open-source core stays open source.',
      'Proprietary runtime packs belong to Website Live Pty Ltd.',
    ],
  },
  licenseAcceptance: null,
  licenseAccepted: false,
  settings: {
    autoUpdateOnUpgrade: true,
    allowExperimental: false,
    entitlementConfigured: false,
    entitlementSource: 'none',
    entitlementValid: false,
    entitlementReason: null,
    entitlementClaims: null,
  },
  packs: [
    {
      runtimeId: 'zipp-dotnet',
      displayName: 'ZIPP-.NET',
      description: '.NET WinForms / CIL (.exe, .dll) with lazy Classic VB6 submodule',
      formats: ['pe-managed', 'vb6'],
      optionalModules: ['vb6'],
      experimental: false,
      installed: false,
      installedVersion: null,
      installedTag: null,
      installedAt: null,
      latestVersion: null,
      latestTag: null,
      latestArchiveBytes: null,
      updateAvailable: false,
    },
    {
      runtimeId: 'zipp-flash',
      displayName: 'ZIPP-Flash',
      description: 'Player-only Flash AVM1/AVM2 (.swf, .zbc) WebAssembly runtime',
      formats: ['swf', 'zbc'],
      optionalModules: [],
      experimental: false,
      installed: false,
      installedVersion: null,
      installedTag: null,
      installedAt: null,
      latestVersion: null,
      latestTag: null,
      latestArchiveBytes: null,
      updateAvailable: false,
    },
    {
      runtimeId: 'zipp-ios',
      displayName: 'ZIPP-iOS',
      description: 'Experimental ARM64 research runtime',
      formats: ['ipa', 'macho-arm64'],
      optionalModules: [],
      experimental: true,
      installed: false,
      installedVersion: null,
      installedTag: null,
      installedAt: null,
      latestVersion: null,
      latestTag: null,
      latestArchiveBytes: null,
      updateAvailable: false,
    },
  ],
};

const BASE_OVERVIEW = {
  key: {
    configured: true,
    source: 'file',
    algorithm: 'Ed25519',
    keyId: 'zipp-ext-entitlement-2026-1',
    issuer: 'https://formlogic.com',
    publicKeyBase64Url: 'JR9MkvH1JY6p7tmOPl-HJVMggPTs7PUuYVvB_2sWOK4',
    sodiumAvailable: true,
    error: null,
    licenseIdentifier: 'LicenseRef-ZIPP-Runtime-Proprietary',
    licenseVersion: '1.1',
    licenseSha256: 'ea2f3a011efb858b90249ef89ada6b54c50c9ab99549ce786df8b4e9af98beec',
    licenseUrl: 'https://github.com/f2i-com/zipp-extensions/blob/main/LICENSE-RUNTIMES.txt',
    licensor: 'Website Live Pty Ltd',
    abn: '71 656 677 280',
    acn: '656 677 280',
  },
  counts: { total: 1, active: 1, revoked: 0, expired: 0 },
  licenses: [
    {
      licenseId: 'LIC-2026-ABCD1234',
      customerId: 'CUST-ACME',
      licenseeName: 'Acme Pty Ltd',
      audience: 'self-hosted',
      usageClass: 'commercial-self-hosted',
      allowedRuntimes: ['zipp-dotnet'],
      allowedModules: ['vb6'],
      allowedDomains: ['app.acme.com'],
      offlineGraceSeconds: 86400,
      licenseIdentifier: 'LicenseRef-ZIPP-Runtime-Proprietary',
      licenseVersion: '1.1',
      licenseSha256: 'ea2f3a011efb858b90249ef89ada6b54c50c9ab99549ce786df8b4e9af98beec',
      keyId: 'zipp-ext-entitlement-2026-1',
      issuedAt: '2026-12-09T00:00:00Z',
      expiresAt: '2027-12-09T00:00:00Z',
      iat: 1800000000,
      exp: 1831536000,
      issuedBy: 'admin-1',
      notes: 'Annual plan',
      revokedAt: null,
      revokedBy: null,
      revocationReason: null,
      reinstatedAt: null,
      reinstatedBy: null,
      status: 'active',
      token: {
        tokenVersion: 1,
        algorithm: 'Ed25519',
        keyId: 'zipp-ext-entitlement-2026-1',
        payloadBase64Url: 'e30',
        signature: 'sig',
      },
    },
  ],
  acceptances: [],
  options: {
    runtimes: ['zipp-dotnet', 'zipp-flash', 'zipp-android', 'zipp-office', 'zipp-bi', 'zipp-ios'],
    modules: ['vb6', 'zbc', 'access', 'excel'],
    audiences: ['formlogic', 'self-hosted', 'softn', 'oaiy', 'oem'],
    usageClasses: ['formlogic-hosted', 'commercial-self-hosted', 'commercial-dev', 'enterprise', 'oem'],
    maxOfflineGraceSeconds: 2592000,
  },
};

let root: Root;
let container: HTMLDivElement;

beforeEach(() => {
  vi.resetAllMocks();
  mocks.getExtensions.mockResolvedValue({ data: BASE_EXTENSIONS_STATUS });
  container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
});

afterEach(async () => {
  await act(async () => root.unmount());
  container.remove();
});

it('requires accepting the proprietary licence before installing ZIPP runtime extensions', async () => {
  mocks.getOverview.mockResolvedValue({ data: BASE_OVERVIEW });
  mocks.installExtensions.mockResolvedValue({
    data: {
      installed: [
        { runtimeId: 'zipp-dotnet', version: '0.0.2', tag: 'dotnet-v0.0.2' },
        { runtimeId: 'zipp-flash', version: '0.0.3', tag: 'flash-v0.0.3' },
      ],
      status: {
        ...BASE_EXTENSIONS_STATUS,
        installedCount: 2,
        installedRuntimes: ['zipp-dotnet', 'zipp-flash'],
        catalogueReady: true,
        active: true,
        authorizationMode: 'license-accepted',
        licenseAccepted: true,
        licenseAcceptance: {
          schemaVersion: 1,
          license: 'LicenseRef-ZIPP-Runtime-Proprietary',
          licenseVersion: '1.1',
          licenseSha256: BASE_EXTENSIONS_STATUS.license.sha256,
          acceptedAt: '2026-12-10T01:00:00Z',
          acceptedBy: 'admin-1',
          authorityConfirmed: true,
          source: 'admin-panel',
        },
      },
    },
  });

  await act(async () => root.render(<AdminRuntimeLicensesCard />));
  expect(container.textContent).toContain('ZIPP Runtime Extensions (SoftN container)');
  expect(container.textContent).toContain('Core only (Apache-2.0)');
  expect(container.textContent).toContain('Acceptance required to install');

  const installBtn = () =>
    [...container.querySelectorAll('button')].find((b) =>
      b.textContent?.includes('Accept & install selected')
    ) as HTMLButtonElement;
  expect(installBtn().disabled).toBe(true);

  const acceptBox = container.querySelector('#ext-accept-license') as HTMLInputElement;
  await act(async () => acceptBox.click());
  expect(installBtn().disabled).toBe(false);

  await act(async () => installBtn().click());
  expect(mocks.installExtensions).toHaveBeenCalledWith(
    expect.objectContaining({
      runtimes: ['zipp-dotnet', 'zipp-flash'],
      acceptLicense: true,
      authorityConfirmed: true,
    })
  );
  expect(container.textContent).toContain('2 installed');
  expect(container.textContent).toContain('Licence accepted');
});

it('renders Website Live Pty Ltd key status, issued licence, and runs token verification', async () => {
  mocks.getOverview.mockResolvedValue({ data: BASE_OVERVIEW });
  mocks.verify.mockResolvedValue({ data: { valid: true, reason: 'Signature and claims verified.' } });

  await act(async () => root.render(<AdminRuntimeLicensesCard />));
  expect(container.textContent).toContain('Website Live Pty Ltd');
  expect(container.textContent).toContain('71 656 677 280');
  expect(container.textContent).toContain('LIC-2026-ABCD1234');
  expect(container.textContent).toContain('Signing key active');

  const ta = container.querySelector('#rl-verify-token') as HTMLTextAreaElement;
  await act(async () => {
    Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype, 'value')!.set!.call(ta, '{"tokenVersion":1}');
    ta.dispatchEvent(new Event('input', { bubbles: true }));
  });
  const verifyBtn = [...container.querySelectorAll('button')].find((b) => b.textContent?.includes('Verify signature'))!;
  await act(async () => verifyBtn.click());
  expect(mocks.verify).toHaveBeenCalledTimes(1);
  expect(container.textContent).toContain('VALID: Signature and claims verified.');
});

it('disables issuance when private key is unconfigured and surfaces setup guidance', async () => {
  mocks.getOverview.mockResolvedValue({
    data: { ...BASE_OVERVIEW, key: { ...BASE_OVERVIEW.key, configured: false, source: 'unconfigured' } },
  });
  await act(async () => root.render(<AdminRuntimeLicensesCard />));
  expect(container.textContent).toContain('Verify-only');
  expect(container.textContent).toContain('ZIPP_EXT_ENTITLEMENT_PRIVATE_KEY_FILE');
  const issueBtn = [...container.querySelectorAll('button')].find((b) => b.textContent?.includes('Issue signed token')) as HTMLButtonElement;
  expect(issueBtn.disabled).toBe(true);
});

it('updates an individual outdated extension pack in one click without re-downloading other packs', async () => {
  mocks.getOverview.mockResolvedValue({ data: BASE_OVERVIEW });
  const withUpdate = {
    ...BASE_EXTENSIONS_STATUS,
    installedCount: 2,
    installedRuntimes: ['zipp-dotnet', 'zipp-flash'],
    catalogueReady: true,
    active: true,
    authorizationMode: 'license-accepted',
    licenseAccepted: true,
    licenseAcceptance: {
      schemaVersion: 1,
      license: 'LicenseRef-ZIPP-Runtime-Proprietary',
      licenseVersion: '1.1',
      licenseSha256: BASE_EXTENSIONS_STATUS.license.sha256,
      acceptedAt: '2026-04-20T00:00:00Z',
      acceptedBy: 'admin-1',
      authorityConfirmed: true,
      source: 'admin',
    },
    updatesAvailable: 1,
    checkedRemote: true,
    packs: [
      { ...BASE_EXTENSIONS_STATUS.packs[0], installed: true, installedVersion: '0.0.2', latestVersion: '0.0.2', updateAvailable: false },
      { ...BASE_EXTENSIONS_STATUS.packs[1], installed: true, installedVersion: '0.0.3', latestVersion: '0.0.4', updateAvailable: true },
      BASE_EXTENSIONS_STATUS.packs[2],
    ],
  };
  const afterUpdate = {
    ...withUpdate,
    updatesAvailable: 0,
    packs: [
      withUpdate.packs[0],
      { ...withUpdate.packs[1], installedVersion: '0.0.4', latestVersion: '0.0.4', updateAvailable: false },
      withUpdate.packs[2],
    ],
  };
  mocks.getExtensions.mockResolvedValue({ data: withUpdate });
  mocks.installExtensions.mockResolvedValue({
    data: { installed: [{ runtimeId: 'zipp-flash', version: '0.0.4', tag: 'flash-v0.0.4' }], status: afterUpdate },
  });

  await act(async () => root.render(<AdminRuntimeLicensesCard />));
  expect(container.textContent).toContain('Update available (1)');

  const singleUpdateBtn = container.querySelector('button[aria-label="Update ZIPP-Flash"]') as HTMLButtonElement;
  expect(singleUpdateBtn).toBeTruthy();
  await act(async () => singleUpdateBtn.click());

  expect(mocks.installExtensions).toHaveBeenCalledWith(
    expect.objectContaining({
      runtimes: ['zipp-flash'],
      acceptLicense: true,
      authorityConfirmed: true,
    })
  );
  expect(container.textContent).toContain('v0.0.4');
  expect(container.textContent).not.toContain('Update available (1)');
});
