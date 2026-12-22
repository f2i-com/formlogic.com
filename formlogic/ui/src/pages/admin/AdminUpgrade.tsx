import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { AlertTriangle, Database, DownloadCloud, ExternalLink, History, Package, UploadCloud } from 'lucide-react';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { ConfirmDialog } from '../../components/ui/ConfirmDialog';
import { Panel } from '../../components/ui/Panel';
import { invalidateRuntimeExtensionsConfigCache } from '../../lib/runtimeExtensionsConfig';
import { api, type AdminOfficialRelease, type AdminUpgradeStatus } from '../../lib/api';
import { reloadOntoNewRelease } from '../../lib/newRelease';
import { formatDateTimeInZone, useAdminTimezone } from '../../lib/timezone';
import { toast } from '../../stores/toastStore';
import { AdminError, AdminSpinner } from './adminUi';
import { HELP, ROW_BOX } from '../../components/ui/listLook';

/**
 * /admin/upgrade — in-place release upgrades: upload a release zip →
 * checksum-verified staging → apply (auto DB export + code snapshot +
 * maintenance window) → roll back / restore from the backup.
 */
export function AdminUpgrade() {
  const tz = useAdminTimezone();
  const [status, setStatus] = useState<AdminUpgradeStatus | null>(null);
  const [release, setRelease] = useState<AdminOfficialRelease | null | undefined>(undefined);
  const [checking, setChecking] = useState(false);
  const [releaseError, setReleaseError] = useState<string | null>(null);
  const [uploading, setUploading] = useState(false);
  const [applying, setApplying] = useState(false);
  const [confirmApply, setConfirmApply] = useState(false);
  const [rollbackId, setRollbackId] = useState<string | null>(null);
  const [restoreDbId, setRestoreDbId] = useState<string | null>(null);
  const [journal, setJournal] = useState<string[] | null>(null);
  const [upgradedTo, setUpgradedTo] = useState<string | null>(null);
  const [syncExtensions, setSyncExtensions] = useState<boolean>(false);
  const [syncExtensionsTouched, setSyncExtensionsTouched] = useState<boolean>(false);
  const [acceptExtensionLicense, setAcceptExtensionLicense] = useState<boolean>(false);

  const [loadError, setLoadError] = useState<string | null>(null);
  const load = useCallback(() => {
    api.adminUpgradeStatus().then((r) => {
      if (r.data) {
        setStatus(r.data);
        if (!syncExtensionsTouched && r.data.extensions) {
          setSyncExtensions(
            r.data.extensions.installedCount > 0 &&
              r.data.extensions.licenseAccepted &&
              r.data.extensions.autoUpdateOnUpgrade
          );
        }
        setLoadError(null);
      }
      else { setLoadError(r.error || 'Could not load the upgrade status'); }
    });
  }, [syncExtensionsTouched]);
  useEffect(() => { load(); }, [load]);

  // What was last done to the installation: these take a while and matter afterwards, and a toast
  // is gone in seconds. One runs at a time.
  const [operation, setOperation] = useState<{ name: string; state: 'running' | 'done' | 'failed'; text: string; at: string; reload?: boolean } | null>(null);
  const running = operation?.state === 'running';
  const operate = async (name: string, work: () => Promise<{ error?: string; text?: string; reload?: boolean }>) => {
    if (running) return;
    setOperation({ name, state: 'running', text: 'Keep this page open until it finishes.', at: new Date().toISOString() });
    let result: { error?: string; text?: string; reload?: boolean };
    try { result = await work(); } catch { result = { error: 'The connection was lost. Reload this page to see whether it finished.' }; }
    setOperation({ name, state: result.error ? 'failed' : 'done', text: result.error ?? result.text ?? '', at: new Date().toISOString(), reload: result.reload });
    load();
  };

  const upload = async (file: File) => {
    setUploading(true);
    setJournal(null);
    const r = await api.adminUpgradeUpload(file);
    setUploading(false);
    if (r.error || !r.data?.staged) toast.error('Package rejected', r.error || 'Unexpected empty server response.');
    else toast.success(`Package v${r.data.staged.version} staged`, r.data.staged.integrity === 'signed' ? 'Release signature and every file checksum verified.' : 'Unsigned development package — allowed only by the local override.');
    load();
  };

  const checkForUpdates = async () => {
    setChecking(true);
    setReleaseError(null);
    const result = await api.adminUpgradeLatest();
    setChecking(false);
    if (result.error || !result.data) {
      setRelease(undefined);
      setReleaseError(result.error || 'Unexpected empty server response.');
    } else {
      setRelease(result.data.release);
    }
  };

  const downloadRelease = async () => {
    if (!release) return;
    setUploading(true);
    setJournal(null);
    setReleaseError(null);
    const result = await api.adminUpgradeDownload(release);
    setUploading(false);
    if (result.error || !result.data?.staged) setReleaseError(result.error || 'Unexpected empty server response.');
    else toast.success(`Version ${result.data.staged.version} is ready`, 'Official GitHub release and every file checksum verified. Review it below before installing.');
    load();
  };

  const apply = async () => {
    setConfirmApply(false);
    const staged = status?.staged;
    if (!staged) return;
    setApplying(true);
    setJournal(null);
    // Bind the apply to the exact reviewed package (id + digest) so a
    // concurrent re-stage 409s instead of silently applying other bytes.
    const ext = status.extensions;
    const extOpts = ext?.supported
      ? {
          syncExtensions,
          ...(syncExtensions && !ext.licenseAccepted ? { acceptExtensionLicense } : {}),
        }
      : undefined;
    const r = extOpts
      ? await api.adminUpgradeApply(staged.packageId, staged.digest, false, staged.isDowngrade, extOpts)
      : await api.adminUpgradeApply(staged.packageId, staged.digest, false, staged.isDowngrade);
    setApplying(false);
    if (r.error || !r.data) {
      toast.error('Upgrade failed', r.error || 'Unexpected empty server response.');
    } else {
      invalidateRuntimeExtensionsConfigCache();
      setJournal(r.data.journal);
      setUpgradedTo(r.data.toVersion);
      toast.success(`Upgraded to v${r.data.toVersion}`, 'Reload to load the new interface cleanly.');
    }
    load();
  };

  const rollback = async () => {
    if (!rollbackId) return;
    const id = rollbackId;
    setRollbackId(null);
    setJournal(null);
    await operate('Code rollback', async () => {
      // Confirmed only when the dialog said what it would break.
      const r = await api.adminUpgradeRollback(id, !!status?.backups.find((b) => b.id === id)?.rollbackWarning);
      if (r.error || !r.data) return { error: r.error || 'Unexpected empty server response.' };
      setJournal(r.data.journal);
      setUpgradedTo(null);
      return { text: `The code is back at v${r.data.restoredVersion}. Reload this page to use its interface.`, reload: true };
    });
  };

  const restoreDb = async () => {
    if (!restoreDbId) return;
    const id = restoreDbId;
    setRestoreDbId(null);
    await operate('Database restore', async () => {
      const r = await api.adminUpgradeRestoreDb(id);
      if (r.error || !r.data) return { error: r.error || 'Unexpected empty server response.' };
      return { text: `Restored from ${id}: ${r.data.statements.toLocaleString()} statements ran.` };
    });
  };
  const exportDb = () => operate('Database export', async () => {
    const r = await api.adminUpgradeExportDb();
    if (r.error || !r.data) return { error: r.error || 'Unexpected empty server response.' };
    return { text: `Backup ${r.data.backupId} created.` };
  });

  if (!status) {
    return loadError
      ? <AdminError message={loadError} onRetry={load} />
      : <AdminSpinner label="Loading upgrade status" />;
  }
  const rollbackWarning = status.backups.find((b) => b.id === rollbackId)?.rollbackWarning;
  const { layout } = status;
  const split = layout.supported && (layout.split ?? layout.mode === 'split');

  return (
    <>
    {/* Wide: getting an update at the left, the backups to go back to beside it. Narrower: one
        under the other, each the page's whole width. */}
    <div className="grid items-start gap-4 xl:grid-cols-2">
      <Panel
        title={`Current version: ${status.currentVersion}`}
        icon={<Package className="h-4 w-4" />}
        actions={
          <Badge variant={layout.supported ? 'success' : 'warning'}>
            {!layout.supported ? 'Check folders' : split ? 'Split layout' : `layout: ${layout.mode}`}
          </Badge>
        }
      >
        <div className="space-y-3">
          {!layout.supported && (
            <div role="alert" className="flex items-start gap-2 text-sm text-amber-800 dark:text-amber-300">
              <AlertTriangle aria-hidden="true" className="mt-0.5 h-4 w-4 shrink-0" />
              <div className="min-w-0 space-y-1 [overflow-wrap:anywhere]">
                <p className="font-medium">Upgrades and code rollbacks are paused.</p>
                {layout.error && <p>{layout.error}</p>}
                <p>
                  Check <code>FORMLOGIC_WEB_ROOT</code> in the backend <code>.env</code>. It should point to the
                  folder containing <code>index.html</code>, such as <code>/var/www/site/public</code>. Reload this page after correcting the path.
                </p>
              </div>
            </div>
          )}
          {split && (
            <div className="space-y-2">
              <dl className={ROW_BOX}>
                {([['Public web root', layout.webRoot], ['Private backend', layout.apiRoot]] as const).map(([label, path]) => (
                  <div key={label} className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 px-3 py-2 text-xs">
                    <dt className="font-medium text-gray-700 dark:text-slate-200">{label}</dt>
                    <dd className="min-w-0 text-gray-600 [overflow-wrap:anywhere] dark:text-slate-300"><code>{path}</code></dd>
                  </div>
                ))}
              </dl>
              <p className={HELP}>Upgrades and code rollbacks keep the backend outside the public web root.</p>
            </div>
          )}
          {layout.mode === 'dev' && (
            <p className={HELP}>
              Dev checkout detected — applying here overwrites <code className="fl-mono">ui/dist</code> and the backend source (both recoverable via git/rebuild).
            </p>
          )}

          <p className="text-sm text-gray-600 dark:text-slate-300">
            Get the latest published release from the official FormLogic GitHub repository. We verify the download,
            then let you review it before installing. Installation automatically backs up your database and code.
            Your settings, uploads and app databases are preserved.
          </p>
          {status.extensions && (
            <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 text-xs dark:border-slate-700 dark:bg-slate-800/60">
              <span className="text-gray-700 dark:text-slate-300">
                <strong>ZIPP Runtime Extensions:</strong>{' '}
                {status.extensions.installedCount > 0
                  ? `${status.extensions.installedCount} installed (${status.extensions.installedRuntimes.join(', ')})`
                  : 'Not installed (Apache-2.0 core only)'}
              </span>
              <Link
                to="/admin/platform#runtime-licenses"
                className="font-medium text-primary-600 hover:underline dark:text-primary-400"
              >
                Manage extensions
              </Link>
            </div>
          )}
          <Button variant="outline" size="sm" onClick={() => void checkForUpdates()} isLoading={checking}
            disabled={uploading || applying} leftIcon={<DownloadCloud className="h-4 w-4" />}>
            {checking ? 'Checking GitHub…' : 'Check for updates'}
          </Button>
          {releaseError && <p role="alert" className="text-sm text-red-600 dark:text-red-400">{releaseError}</p>}
          {release === null && (
            <p className="text-sm text-gray-600 dark:text-slate-300">No installable stable release is published yet. Check again after a release ZIP is published.</p>
          )}
          {release && (
            <div className="space-y-2 rounded-xl border border-gray-200 p-3 dark:border-slate-700">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="text-sm font-semibold text-gray-900 dark:text-white">FormLogic {release.version}</p>
                <a href={release.url} target="_blank" rel="noreferrer" className="text-sm text-primary-600 dark:text-primary-400 underline">Release notes</a>
              </div>
              <p className="text-sm tabular-nums text-gray-600 dark:text-slate-300">
                {(release.sizeBytes / 1024 / 1024).toFixed(1)} MB · Published {formatDateTimeInZone(release.publishedAt, tz)}
              </p>
              {release.isNewer ? (
                <Button size="sm" onClick={() => void downloadRelease()} isLoading={uploading} disabled={applying || checking}>
                  {uploading ? 'Downloading and verifying…' : 'Download and verify'}
                </Button>
              ) : <p className="text-sm text-gray-600 dark:text-slate-300">Your installation is up to date.</p>}
              <p className={HELP}>Verified against GitHub’s SHA-256 digest. No signing-key setup required.</p>
            </div>
          )}
          <details className="text-sm text-gray-600 dark:text-slate-300">
            <summary className="cursor-pointer py-1 font-medium max-sm:py-3">Upload a signed package instead</summary>
            <p className="mb-2 mt-1 text-xs leading-5 text-gray-500 dark:text-slate-400">For offline or custom releases, upload a ZIP signed with your configured release key.</p>
            <label className="inline-flex min-h-9 cursor-pointer items-center gap-2 rounded-lg border border-gray-300 px-3 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-slate-600 dark:text-slate-300 dark:hover:bg-slate-800 max-sm:min-h-11">
              <UploadCloud className="h-4 w-4" />
              {uploading ? 'Validating…' : 'Upload signed ZIP'}
              <input type="file" accept=".zip" className="hidden" disabled={uploading || applying || checking}
                onChange={(e) => { const f = e.target.files?.[0]; if (f) void upload(f); e.target.value = ''; }} />
            </label>
          </details>

          {status.staged && (
            <div className="space-y-2 rounded-xl border border-primary-200 bg-primary-50/50 p-3 dark:border-primary-500/30 dark:bg-primary-500/10">
              <p className="text-sm font-semibold text-gray-900 dark:text-white">
                Ready to install: v{status.staged.version}
                <span className="ml-2 text-xs font-normal text-gray-500 dark:text-slate-400">
                  (currently v{status.staged.currentVersion} · {status.staged.integrity === 'github-release' ? 'GitHub verified' : status.staged.integrity}
                  {['signed', 'github-release'].includes(status.staged.integrity) && ` · ${status.staged.verifiedFiles} files checked`})
                </span>
              </p>
              {status.staged.isDowngrade && (
                <p className="text-sm text-amber-600 dark:text-amber-400 flex items-center gap-2">
                  <AlertTriangle className="h-4 w-4 flex-none" /> This package is OLDER than the running version.
                </p>
              )}
              {status.extensions?.supported && (
                <div className="space-y-2 rounded-lg border border-gray-200 bg-white/80 p-2.5 text-xs dark:border-slate-700 dark:bg-slate-900/60">
                  <label className="flex cursor-pointer items-start gap-2 text-gray-800 dark:text-slate-200">
                    <input
                      type="checkbox"
                      checked={syncExtensions}
                      onChange={(e) => {
                        setSyncExtensionsTouched(true);
                        setSyncExtensions(e.target.checked);
                      }}
                      className="mt-0.5"
                    />
                    <span>
                      {status.extensions.installedCount > 0 && status.extensions.licenseAccepted
                        ? `Also refresh installed ZIPP Runtime Extensions (${status.extensions.installedRuntimes.join(', ')}) from GitHub`
                        : 'Also install ZIPP Runtime Extensions (Flash, .NET, Android, Office, BI) from f2i-com/zipp-extensions'}
                    </span>
                  </label>
                  {syncExtensions && !status.extensions.licenseAccepted && (
                    <div className="space-y-1.5 rounded-md border border-amber-300 bg-amber-50/70 p-2 text-xs text-gray-900 dark:border-amber-700/60 dark:bg-amber-950/30 dark:text-slate-100">
                      <div className="flex flex-wrap items-center justify-between gap-2 text-[11px]">
                        <span>
                          <strong>{status.extensions.license.identifier}</strong> v{status.extensions.license.version} ·{' '}
                          {status.extensions.license.licensor} (ABN {status.extensions.license.abn})
                        </span>
                        <a
                          href={status.extensions.license.url}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="inline-flex items-center gap-1 font-medium text-primary-600 hover:underline dark:text-primary-400"
                        >
                          Read licence <ExternalLink className="h-3 w-3" />
                        </a>
                      </div>
                      <label className="flex cursor-pointer items-start gap-2">
                        <input
                          type="checkbox"
                          checked={acceptExtensionLicense}
                          onChange={(e) => setAcceptExtensionLicense(e.target.checked)}
                          className="mt-0.5"
                        />
                        <span>
                          I have read and accept {status.extensions.license.identifier} v{status.extensions.license.version} and confirm authority to accept it for this installation.
                        </span>
                      </label>
                    </div>
                  )}
                </div>
              )}
              <div className="flex flex-wrap gap-2">
                <Button
                  size="sm"
                  onClick={() => setConfirmApply(true)}
                  isLoading={applying}
                  disabled={
                    !layout.supported ||
                    uploading ||
                    checking ||
                    running ||
                    Boolean(status.extensions?.supported && syncExtensions && !status.extensions.licenseAccepted && !acceptExtensionLicense)
                  }
                  leftIcon={<Package className="h-4 w-4" />}
                >
                  {applying ? 'Applying…' : `Install v${status.staged.version}`}
                </Button>
                <Button size="sm" variant="outline" disabled={uploading || applying || running} onClick={async () => { const result = await api.adminUpgradeDiscard(); if (result.error) toast.error('Could not discard package', result.error); load(); }}>Discard</Button>
              </div>
            </div>
          )}

          {upgradedTo && (
            <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-emerald-200 bg-emerald-50/80 px-3.5 py-2.5 text-xs text-emerald-900 dark:border-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-200">
              <span>
                <strong>v{upgradedTo} installed.</strong> Reload this page to switch to the updated interface and clear the old cached shell.
              </span>
              <Button size="sm" onClick={() => void reloadOntoNewRelease()}>
                Reload now
              </Button>
            </div>
          )}

          {journal && (
            <div className="rounded-lg bg-gray-900 text-gray-100 p-3 text-xs font-mono space-y-1">
              {journal.map((line, i) => <p key={i}>✓ {line}</p>)}
            </div>
          )}
        </div>
      </Panel>

      <Panel
        title="Backups"
        icon={<Database className="h-4 w-4" />}
        actions={
          <Button size="sm" variant="outline" leftIcon={<DownloadCloud className="h-4 w-4" />}
            isLoading={running && operation?.name === 'Database export'} disabled={running || applying} onClick={() => void exportDb()}>
            Export database now
          </Button>
        }
      >
        <div className="space-y-3">
          {operation && (
            <div role={operation.state === 'failed' ? 'alert' : 'status'} className={`flex flex-wrap items-center justify-between gap-x-3 gap-y-2 rounded-xl border px-3 py-2.5 text-sm ${operation.state === 'failed'
              ? 'border-red-200 bg-red-50/60 text-red-800 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-200'
              : operation.state === 'done' ? 'border-emerald-200 bg-emerald-50/80 text-emerald-900 dark:border-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-200'
                : 'border-primary-200 bg-primary-50/50 text-gray-900 dark:border-primary-500/30 dark:bg-primary-500/10 dark:text-white'}`}>
              <div className="min-w-0 flex-1 basis-56 [overflow-wrap:anywhere]">
                <p className="font-medium">{operation.name} {operation.state === 'running' ? 'is running…' : operation.state === 'done' ? 'finished' : 'failed'} <span className="text-xs font-normal opacity-80">{operation.state === 'running' ? 'since ' : ''}{formatDateTimeInZone(operation.at, tz)}</span></p>
                {operation.text && <p className="text-xs leading-5">{operation.text}</p>}
              </div>
              {operation.reload && <Button size="sm" onClick={() => void reloadOntoNewRelease()}>Reload now</Button>}
            </div>
          )}
          {status.backups.length === 0 ? (
            <p className={HELP}>No backups yet — one is created automatically before every upgrade.</p>
          ) : (
            <div className={ROW_BOX}>
              {status.backups.map((b) => (
                <div key={b.id} className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1.5 px-3 py-1.5">
                  <div className="min-w-0 flex-1 basis-56">
                    <p className="break-all font-mono text-xs font-medium text-gray-900 dark:text-white">{b.id}</p>
                    <p className="text-xs tabular-nums text-gray-500 dark:text-slate-400">
                      {b.version ? `v${b.version} · ` : ''}{b.at ? formatDateTimeInZone(b.at, tz) : ''} · {(b.sizeBytes / (1024 * 1024)).toFixed(1)} MB
                      {b.hasCode ? ' · code' : ''}{b.hasDatabase ? ' · database' : ''}{b.manual ? ' · manual' : ''}
                    </p>
                  </div>
                  <div className="flex flex-wrap gap-2">
                    {b.hasCode && (
                      <Button size="sm" variant="outline" disabled={!layout.supported || running || applying} onClick={() => setRollbackId(b.id)} leftIcon={<History className="h-3.5 w-3.5" />}>
                        Roll back code
                      </Button>
                    )}
                    {b.hasDatabase && (
                      <Button size="sm" variant="outline" disabled={running || applying} onClick={() => setRestoreDbId(b.id)}>Restore DB…</Button>
                    )}
                  </div>
                </div>
              ))}
            </div>
          )}
          {status.history.length > 0 && (
            <div>
              <h3 className="mb-1 text-xs font-semibold text-gray-700 dark:text-slate-300">History</h3>
              <div className="space-y-0.5 text-xs leading-5 tabular-nums text-gray-500 dark:text-slate-400">
                {status.history.slice(0, 8).map((h, i) => (
                  <p key={i} className="break-words">
                    {formatDateTimeInZone(h.at, tz)} — {h.action}
                    {h.fromVersion ? ` ${h.fromVersion} → ${h.toVersion}` : ''}
                    {h.backupId ? ` (backup ${h.backupId})` : ''}
                  </p>
                ))}
              </div>
            </div>
          )}
        </div>
      </Panel>
    </div>

      <ConfirmDialog
        isOpen={confirmApply}
        onClose={() => setConfirmApply(false)}
        onConfirm={apply}
        title={`Install v${status.staged?.version}?`}
        message={`${status.staged?.isDowngrade ? `This is OLDER than the running v${status.staged.currentVersion}, and can bring back problems a newer release fixed. ` : ''}The site closes for maintenance, the database is exported and the current code is snapshotted automatically, then the new files are applied and the site reopens. User form data (SQLite databases, uploads) and your .env are never touched. You can roll the code back from the backup afterwards.`}
        confirmLabel={status.staged?.isDowngrade ? 'Install older version' : 'Install upgrade'}
      />
      <ConfirmDialog
        isOpen={rollbackId !== null}
        onClose={() => setRollbackId(null)}
        onConfirm={rollback}
        title="Roll back to this code snapshot?"
        message={`${rollbackWarning ? `${rollbackWarning}\n\n` : ''}The backend and frontend files are restored from the backup. The database is NOT touched (records created since the upgrade stay), and user form data is never affected.`}
        confirmLabel={rollbackWarning ? 'Roll back anyway' : 'Roll back code'}
        variant="danger"
      />
      <ConfirmDialog
        isOpen={restoreDbId !== null}
        onClose={() => setRestoreDbId(null)}
        onConfirm={restoreDb}
        title="Restore the database export?"
        message="DESTRUCTIVE: the MySQL database is replaced with this backup's export — anything created after it (accounts, apps, form metadata) is lost. Per-form response databases (SQLite) are not affected. Only do this if an upgrade corrupted the database."
        confirmLabel="Restore database"
        variant="danger"
      />
    </>
  );
}
