// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({ status: vi.fn(), latest: vi.fn(), download: vi.fn(), apply: vi.fn(), rollback: vi.fn(), exportDb: vi.fn(), restoreDb: vi.fn() }));
vi.mock('../../lib/api', () => ({ api: {
  adminUpgradeStatus: mocks.status, adminUpgradeLatest: mocks.latest,
  adminUpgradeDownload: mocks.download, adminUpgradeApply: mocks.apply, adminUpgradeRollback: mocks.rollback,
  adminUpgradeExportDb: mocks.exportDb, adminUpgradeRestoreDb: mocks.restoreDb,
} }));
vi.mock('../../stores/toastStore', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('../../lib/timezone', () => ({ useAdminTimezone: () => 'UTC', formatDateTimeInZone: (date: string) => date }));
import { AdminUpgrade } from './AdminUpgrade';

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;
let root: Root;
let container: HTMLDivElement;
const release = { releaseId: 101, assetId: 202, version: '2.0.0', digest: 'a'.repeat(64),
  sizeBytes: 1048576, publishedAt: '2026-09-12', url: 'https://github.com/f2i-com/formlogic.com/releases/tag/v2.0.0', isNewer: true };
const status = { currentVersion: '1.0.0', layout: { supported: true, mode: 'deployed' },
  staged: null, backups: [], history: [], maintenance: { enabled: false } };

beforeEach(() => {
  vi.resetAllMocks();
  mocks.status.mockResolvedValue({ data: status });
  container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
});
afterEach(async () => { await act(async () => root.unmount()); container.remove(); });
async function mount() { await act(async () => root.render(<AdminUpgrade />)); }
async function click(label: string) {
  const button = [...container.querySelectorAll('button')].find(el => el.textContent === label);
  expect(button, label).toBeTruthy();
  await act(async () => button!.click());
}

describe('upgrade destinations', () => {
  it.each([
    { mode: 'split', webRoot: '/var/www/site/public' },
    { mode: 'env-override', webRoot: '/srv/www/site-assets' },
  ])('shows the actual public and private folders for $mode', async ({ mode, webRoot }) => {
    const layout = { mode, split: true, supported: true, webRoot, apiRoot: '/var/www/site/api' };
    mocks.status.mockResolvedValue({ data: { ...status, layout } });
    await mount();
    expect(container.textContent).toContain('Split layout');
    expect([...container.querySelectorAll('dt')].map(dt => [dt.textContent, dt.nextElementSibling?.textContent])).toEqual([
      ['Public web root', webRoot], ['Private backend', layout.apiRoot],
    ]);
    expect(container.textContent).toContain('keep the backend outside the public web root');
  });

  it('does not promise a private backend for an older server with an override', async () => {
    mocks.status.mockResolvedValue({ data: { ...status, layout: { mode: 'env-override', supported: true } } });
    await mount();
    expect(container.textContent).not.toContain('Private backend');
    expect(container.querySelector('[role="alert"]')).toBeNull();
  });

  it('shows the server reason and blocks both code actions when the layout is unsafe', async () => {
    const layout = { mode: 'unknown', supported: false, error: 'Both public/index.html and index.html exist.' };
    const staged = { version: '2.0.0', currentVersion: '1.0.0', integrity: 'github-release', verifiedFiles: 10 };
    const backups = [{ id: 'snapshot', hasCode: true, hasDatabase: true, sizeBytes: 1024 }];
    mocks.status.mockResolvedValue({ data: { ...status, layout, staged, backups } });
    await mount();
    const alert = container.querySelector('[role="alert"]');
    expect(alert?.textContent).toContain(layout.error);
    expect(alert?.textContent).toContain('FORMLOGIC_WEB_ROOT');
    const button = (name: string) => [...container.querySelectorAll('button')].find(el => el.textContent === name);
    expect(button('Install v2.0.0')?.disabled).toBe(true);
    expect(button('Roll back code')?.disabled).toBe(true);
    expect(button('Export database now')?.disabled).toBe(false);
  });
});

it('checks and stages the reviewed release without automatically installing it', async () => {
  mocks.latest.mockResolvedValue({ data: { release } });
  const staged = { version: '2.0.0', currentVersion: '1.0.0', packageId: 'pkg-test', digest: release.digest,
    integrity: 'github-release', verifiedFiles: 100, isDowngrade: false };
  mocks.download.mockImplementation(async () => {
    mocks.status.mockResolvedValue({ data: { ...status, staged } });
    return { data: { staged } };
  });
  await mount();
  expect(mocks.latest).not.toHaveBeenCalled();
  await click('Check for updates');
  expect(container.textContent).toContain('FormLogic 2.0.0');
  await click('Download and verify');
  expect(mocks.download).toHaveBeenCalledWith(release);
  expect(container.textContent).toContain('Ready to install: v2.0.0');
  expect(container.textContent).toContain('GitHub verified');
  expect(container.textContent).toContain('100 files checked');
  expect(mocks.apply).not.toHaveBeenCalled();
});

it('explains missing releases and lets an unavailable GitHub request be retried', async () => {
  mocks.latest.mockResolvedValueOnce({ error: 'GitHub unavailable' }).mockResolvedValueOnce({ data: { release: null } });
  await mount();
  await click('Check for updates');
  expect(container.querySelector('[role="alert"]')?.textContent).toBe('GitHub unavailable');
  await click('Check for updates');
  expect(container.textContent).toContain('No installable stable release');
  expect(container.querySelector('[role="alert"]')).toBeNull();
});

describe('rolling back', () => {
  const backup = { id: '20260101-000000-aaaaaa', version: '0.1.17', manual: false, hasCode: true, hasDatabase: false, sizeBytes: 1048576 };
  const inDialog = (label: string) => [...document.querySelectorAll('[role="dialog"] button, [role="alertdialog"] button')].find(el => el.textContent === label) as HTMLButtonElement | undefined;

  beforeEach(() => mocks.rollback.mockResolvedValue({ data: { ok: true, restoredVersion: '0.1.17', journal: [] } }));

  it('says what a snapshot would break, and only then sends the confirmation', async () => {
    const warning = 'This snapshot is v0.1.17, and authenticator codes fail.';
    mocks.status.mockResolvedValue({ data: { ...status, backups: [{ ...backup, rollbackWarning: warning }] } });
    await mount();
    await click('Roll back code');
    expect(document.body.textContent).toContain(warning);
    const confirm = inDialog('Roll back anyway');
    expect(confirm, 'the button says this is not the ordinary rollback').toBeTruthy();
    await act(async () => confirm!.click());
    expect(mocks.rollback).toHaveBeenCalledWith(backup.id, true);
  });

  it('asks nothing extra of a snapshot that breaks nothing', async () => {
    mocks.status.mockResolvedValue({ data: { ...status, backups: [{ ...backup, version: '0.1.18', rollbackWarning: null }] } });
    await mount();
    await click('Roll back code');
    await act(async () => inDialog('Roll back code')!.click());
    expect(mocks.rollback).toHaveBeenCalledWith(backup.id, false);
  });

  // A page newer than its server, in the moment after an update failed.
  it('takes a server that says nothing about it', async () => {
    mocks.status.mockResolvedValue({ data: { ...status, backups: [backup] } });
    await mount();
    await click('Roll back code');
    await act(async () => inDialog('Roll back code')!.click());
    expect(mocks.rollback).toHaveBeenCalledWith(backup.id, false);
  });
});

it('runs one operation on the installation at a time, and keeps what became of it on the page', async () => {
  const backup = { id: 'snap-1', version: '0.9.0', manual: false, hasCode: true, hasDatabase: true, sizeBytes: 1048576 };
  mocks.status.mockResolvedValue({ data: { ...status, backups: [backup] } });
  let finish!: (value: unknown) => void;
  mocks.exportDb.mockReturnValue(new Promise((resolve) => { finish = resolve; }));
  await mount();
  const button = (label: string) => [...container.querySelectorAll('button')].find((el) => el.textContent === label)!;
  await click('Export database now');
  expect(container.textContent).toContain('Database export is running');
  expect(button('Roll back code').disabled).toBe(true);
  expect(button('Restore DB…').disabled).toBe(true);
  await act(async () => finish({ data: { backupId: 'snap-2' } }));
  expect(container.textContent).toContain('Database export finished');
  expect(container.textContent).toContain('Backup snap-2 created.');
  expect(button('Roll back code').disabled).toBe(false);
  mocks.exportDb.mockResolvedValue({ error: 'The disk is full.' });
  await click('Export database now');
  expect(container.querySelector('[role="alert"]')?.textContent).toContain('The disk is full.');
});

it('shows an up-to-date state without offering an older release', async () => {
  mocks.latest.mockResolvedValue({ data: { release: { ...release, isNewer: false } } });
  await mount();
  await click('Check for updates');
  expect(container.textContent).toContain('Your installation is up to date');
  expect([...container.querySelectorAll('button')].some(el => el.textContent === 'Download and verify')).toBe(false);
});

it('requires accepting the ZIPP Runtime Extensions licence before installing extensions during an upgrade', async () => {
  const staged = { version: '2.0.0', currentVersion: '1.0.0', packageId: 'pkg-ext', digest: release.digest,
    integrity: 'github-release', verifiedFiles: 100, isDowngrade: false };
  const extStatus = {
    ...status,
    staged,
    extensions: {
      supported: true,
      installedCount: 0,
      installedRuntimes: [],
      licenseAccepted: false,
      autoUpdateOnUpgrade: true,
      license: {
        identifier: 'LicenseRef-ZIPP-Runtime-Proprietary',
        version: '1.1',
        sha256: 'ea2f3a011efb858b90249ef89ada6b54c50c9ab99549ce786df8b4e9af98beec',
        url: 'https://github.com/f2i-com/zipp-extensions/blob/main/LICENSE-RUNTIMES.txt',
        licensor: 'Website Live Pty Ltd',
        abn: '71 656 677 280',
      },
    },
  };
  mocks.status.mockResolvedValue({ data: extStatus });
  mocks.apply.mockResolvedValue({ data: { ok: true, fromVersion: '1.0.0', toVersion: '2.0.0', backupId: 'b1', journal: ['Applied v2.0.0'] } });

  await act(async () => root.render(<MemoryRouter><AdminUpgrade /></MemoryRouter>));
  expect(container.textContent).toContain('ZIPP Runtime Extensions:');
  expect(container.textContent).toContain('Not installed');

  const installBtn = () => [...container.querySelectorAll('button')].find(el => el.textContent?.includes('Install v2.0.0')) as HTMLButtonElement;
  expect(installBtn().disabled).toBe(false);

  // Opt in to installing extensions during upgrade -> requires licence acceptance before installing
  const checkboxes = () => [...container.querySelectorAll('input[type="checkbox"]')] as HTMLInputElement[];
  await act(async () => checkboxes()[0].click());
  expect(container.textContent).toContain('LicenseRef-ZIPP-Runtime-Proprietary');
  expect(installBtn().disabled).toBe(true);

  await act(async () => checkboxes()[1].click());
  expect(installBtn().disabled).toBe(false);

  await act(async () => installBtn().click());
  const confirm = [...document.querySelectorAll('[role="dialog"] button, [role="alertdialog"] button')].find(el => el.textContent === 'Install upgrade') as HTMLButtonElement;
  await act(async () => confirm.click());

  expect(mocks.apply).toHaveBeenCalledWith('pkg-ext', release.digest, false, false, {
    syncExtensions: true,
    acceptExtensionLicense: true,
  });
});
