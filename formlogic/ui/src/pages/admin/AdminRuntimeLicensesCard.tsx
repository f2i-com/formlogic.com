// Admin → Platform: "Runtime extensions" card (/api/admin/runtime-extensions/* and /api/admin/runtime-licenses/*).
//
// 1) Installs, updates, configures, and removes optional proprietary ZIPP Runtime Extensions
//    from https://github.com/f2i-com/zipp-extensions after explicit operator acceptance of
//    `LicenseRef-ZIPP-Runtime-Proprietary` v1.1 (Website Live Pty Ltd, ABN 71 656 677 280).
// 2) Issues, inspects, revokes/suspends, and reinstates Ed25519-signed commercial entitlement
//    tokens for FormLogic Hosted / Self-Hosted / OEM deployments.
import { useCallback, useEffect, useMemo, useState } from 'react';
import {
  AlertTriangle,
  Ban,
  CheckCircle2,
  Copy,
  DownloadCloud,
  ExternalLink,
  KeyRound,
  Package,
  RefreshCw,
  RotateCcw,
  Save,
  ShieldCheck,
  Trash2,
} from 'lucide-react';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { ConfirmDialog } from '../../components/ui/ConfirmDialog';
import { Panel } from '../../components/ui/Panel';
import { HELP, ROW_BOX } from '../../components/ui/listLook';
import { invalidateRuntimeExtensionsConfigCache } from '../../lib/runtimeExtensionsConfig';
import {
  api,
  type RuntimeExtensionsStatus,
  type RuntimeLicenseAudience,
  type RuntimeLicenseOverview,
  type RuntimeLicenseRecord,
  type RuntimeLicenseUsageClass,
  type RuntimeLicenseVerifyResult,
  type ZippExtensionModuleId,
  type ZippExtensionRuntimeId,
} from '../../lib/api';
import { formatDateTimeInZone, useAdminTimezone } from '../../lib/timezone';
import { cn } from '../../lib/utils';
import { toast } from '../../stores/toastStore';
import { AdminError, AdminSpinner } from './adminUi';

const FIELD =
  'block w-full rounded-lg border border-gray-300 bg-white px-2.5 py-2 text-sm text-gray-900 focus:border-transparent focus:outline-none focus:ring-2 focus:ring-primary-500 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100';

const RUNTIME_LABELS: Record<ZippExtensionRuntimeId, { name: string; note: string; experimental?: boolean }> = {
  'zipp-dotnet': { name: 'ZIPP-.NET', note: 'WinForms / CIL (.exe, .dll, VB6)' },
  'zipp-flash': { name: 'ZIPP-Flash', note: 'Player-only AVM1/AVM2 (.swf, .zbc)' },
  'zipp-android': { name: 'ZIPP-Android', note: 'Dedicated-Worker APK / DEX / JAR' },
  'zipp-office': { name: 'ZIPP-Office', note: 'Microsoft Access / Excel / Word / PowerPoint' },
  'zipp-bi': { name: 'ZIPP-BI', note: 'Power BI / Tableau / Qlik / Looker' },
  'zipp-ios': { name: 'ZIPP-iOS', note: 'Unencrypted ARM64 research runtime', experimental: true },
};

const MODULE_RUNTIME_OWNER: Record<ZippExtensionModuleId, ZippExtensionRuntimeId> = {
  vb6: 'zipp-dotnet',
  zbc: 'zipp-flash',
  access: 'zipp-office',
  excel: 'zipp-office',
};

const USAGE_CLASS_LABELS: Record<RuntimeLicenseUsageClass, string> = {
  'formlogic-hosted': 'FormLogic Hosted (eligible paid plan)',
  'commercial-self-hosted': 'Commercial Self-Hosted (annual licence)',
  'commercial-dev': 'Commercial Development & Testing',
  enterprise: 'Enterprise Licence',
  oem: 'OEM & Redistribution Licence',
};

const AUDIENCE_LABELS: Record<RuntimeLicenseAudience, string> = {
  formlogic: 'FormLogic (hosted & self-hosted FormLogic installs)',
  'self-hosted': 'Custom non-FormLogic self-hosted embed',
  softn: 'SoftN desktop / web IDE',
  oaiy: 'OAIY host',
  oem: 'Third-party OEM product',
};

type FilterTab = 'all' | 'active' | 'revoked' | 'expired';

function formatBytes(bytes: number | null): string {
  if (!bytes || bytes <= 0) return '';
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(0)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

async function copyText(text: string, label: string): Promise<void> {
  try {
    await navigator.clipboard.writeText(text);
    toast.success(`Copied ${label}`);
  } catch {
    toast.error(`Could not copy ${label}`, 'Select and copy the text manually.');
  }
}

export function AdminRuntimeLicensesCard() {
  const tz = useAdminTimezone();

  // --- Panel 1: ZIPP Runtime Extensions installer state ---
  const [extStatus, setExtStatus] = useState<RuntimeExtensionsStatus | null>(null);
  const [extLoadError, setExtLoadError] = useState<string | null>(null);
  const [extChecking, setExtChecking] = useState(false);
  const [extInstalling, setExtInstalling] = useState(false);
  const [extUpdatingTarget, setExtUpdatingTarget] = useState<string | null>(null);
  const [extRemoving, setExtRemoving] = useState<string | null>(null);
  const [extSavingSettings, setExtSavingSettings] = useState(false);
  const [extSelected, setExtSelected] = useState<ZippExtensionRuntimeId[]>([]);
  const [extSelectedDirty, setExtSelectedDirty] = useState(false);
  const [extAcceptLicense, setExtAcceptLicense] = useState(false);
  const [extAutoUpdate, setExtAutoUpdate] = useState(true);
  const [extAllowExperimental, setExtAllowExperimental] = useState(false);
  const [extTokenInput, setExtTokenInput] = useState('');

  // --- Panel 2: Commercial entitlement issuer & ledger state ---
  const [data, setData] = useState<RuntimeLicenseOverview | null>(null);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [reloadTick, setReloadTick] = useState(0);

  // Issuance form state
  const [customerId, setCustomerId] = useState('');
  const [licenseeName, setLicenseeName] = useState('');
  const [usageClass, setUsageClass] = useState<RuntimeLicenseUsageClass>('commercial-self-hosted');
  const [audience, setAudience] = useState<RuntimeLicenseAudience>('formlogic');
  const [selectedRuntimes, setSelectedRuntimes] = useState<ZippExtensionRuntimeId[]>(['zipp-dotnet']);
  const [selectedModules, setSelectedModules] = useState<ZippExtensionModuleId[]>(['vb6']);
  const [domainsRaw, setDomainsRaw] = useState('');
  const [validDays, setValidDays] = useState('365');
  const [offlineGraceDays, setOfflineGraceDays] = useState('7');
  const [notes, setNotes] = useState('');
  const [recordAcceptance, setRecordAcceptance] = useState(true);
  const [issuing, setIssuing] = useState(false);
  const [latestIssued, setLatestIssued] = useState<RuntimeLicenseRecord | null>(null);

  // Filter & revoke state
  const [filter, setFilter] = useState<FilterTab>('all');
  const [revokeTarget, setRevokeTarget] = useState<string | null>(null);
  const [revokeReason, setRevokeReason] = useState('');
  const [mutatingId, setMutatingId] = useState<string | null>(null);

  // Token verifier state
  const [verifyTokenRaw, setVerifyTokenRaw] = useState('');
  const [verifyRuntime, setVerifyRuntime] = useState('');
  const [verifyHostname, setVerifyHostname] = useState('');
  const [verifying, setVerifying] = useState(false);
  const [verifyResult, setVerifyResult] = useState<RuntimeLicenseVerifyResult | null>(null);

  const applyExtStatus = useCallback((next: RuntimeExtensionsStatus, resetSelection = false) => {
    setExtStatus(next);
    setExtLoadError(null);
    setExtAutoUpdate(next.settings.autoUpdateOnUpgrade);
    setExtAllowExperimental(next.settings.allowExperimental);
    setExtSelected((prev) => {
      if (!resetSelection && prev.length > 0) return prev;
      if (next.installedRuntimes.length > 0) return [...next.installedRuntimes];
      return next.packs.filter((p) => !p.experimental).map((p) => p.runtimeId);
    });
  }, []);

  const loadExtensions = useCallback(
    async (checkRemote = false, resetSelection = false) => {
      if (typeof api.adminGetRuntimeExtensions !== 'function') return;
      if (checkRemote) setExtChecking(true);
      try {
        const r = await api.adminGetRuntimeExtensions(checkRemote);
        if (r.data && Array.isArray(r.data.packs)) {
          applyExtStatus(r.data, resetSelection);
          if (checkRemote && !r.data.remoteError) {
            toast.success(
              'Checked GitHub for runtime extensions',
              r.data.updatesAvailable > 0
                ? `${r.data.updatesAvailable} update${r.data.updatesAvailable === 1 ? '' : 's'} available.`
                : 'Signed registry verified.'
            );
          }
        } else {
          setExtLoadError(r.error || 'Could not load runtime extensions status');
        }
      } finally {
        if (checkRemote) setExtChecking(false);
      }
    },
    [applyExtStatus]
  );

  const load = useCallback(() => {
    setLoadError(null);
    return api.adminGetRuntimeLicenses().then((r) => {
      if (r.data && r.data.key && Array.isArray(r.data.licenses)) {
        setData(r.data);
        setLoadError(null);
      } else {
        setLoadError(r.error || 'Could not load runtime licence records');
      }
    });
  }, []);

  useEffect(() => {
    let active = true;
    api.adminGetRuntimeLicenses().then((r) => {
      if (!active) return;
      if (r.data && r.data.key && Array.isArray(r.data.licenses)) {
        setData(r.data);
        setLoadError(null);
      } else {
        setLoadError(r.error || 'Could not load runtime licence records');
      }
    });
    if (typeof api.adminGetRuntimeExtensions === 'function') {
      api.adminGetRuntimeExtensions(false).then((r) => {
        if (!active) return;
        if (r.data && Array.isArray(r.data.packs)) {
          applyExtStatus(r.data, !extSelectedDirty);
        } else {
          setExtLoadError(r.error || 'Could not load runtime extensions status');
        }
      });
    }
    return () => {
      active = false;
    };
  }, [reloadTick, applyExtStatus, extSelectedDirty]);

  const toggleExtPack = (id: ZippExtensionRuntimeId) => {
    setExtSelectedDirty(true);
    setExtSelected((cur) => (cur.includes(id) ? cur.filter((r) => r !== id) : [...cur, id]));
  };

  const handleInstallExtensions = async () => {
    if (!extStatus || extSelected.length === 0) return;
    const accepted = extStatus.licenseAccepted || extAcceptLicense;
    if (!accepted) {
      toast.error(
        'Licence acceptance required',
        `Read and accept ${extStatus.license.identifier} v${extStatus.license.version} before installing runtime extensions.`
      );
      return;
    }
    setExtInstalling(true);
    try {
      const r = await api.adminInstallRuntimeExtensions({
        runtimes: extSelected,
        acceptLicense: true,
        authorityConfirmed: true,
        autoUpdateOnUpgrade: extAutoUpdate,
        allowExperimental: extAllowExperimental || extSelected.includes('zipp-ios'),
        ...(extTokenInput.trim() ? { entitlementToken: extTokenInput.trim() } : {}),
      });
      if (r.error || !r.data) {
        toast.error('Extension installation failed', r.error || undefined);
        return;
      }
      invalidateRuntimeExtensionsConfigCache();
      setExtTokenInput('');
      applyExtStatus(r.data.status, true);
      setExtSelectedDirty(false);
      const count = r.data.installed.length;
      toast.success(
        'ZIPP Runtime Extensions installed',
        `${count} runtime pack${count === 1 ? '' : 's'} verified with Ed25519 and activated for SoftN containers.`
      );
      await load();
    } finally {
      setExtInstalling(false);
    }
  };

  const handleUpdateExtensions = async (runtimes: ZippExtensionRuntimeId[], targetKey: string) => {
    if (!extStatus || runtimes.length === 0) return;
    const accepted = extStatus.licenseAccepted || extAcceptLicense;
    if (!accepted) {
      toast.error(
        'Licence acceptance required',
        `Read and accept ${extStatus.license.identifier} v${extStatus.license.version} before updating runtime extensions.`
      );
      return;
    }
    setExtUpdatingTarget(targetKey);
    try {
      const r = await api.adminInstallRuntimeExtensions({
        runtimes,
        acceptLicense: true,
        authorityConfirmed: true,
        allowExperimental: extAllowExperimental || runtimes.includes('zipp-ios'),
      });
      if (r.error || !r.data) {
        toast.error('Extension update failed', r.error || undefined);
        return;
      }
      invalidateRuntimeExtensionsConfigCache();
      applyExtStatus(r.data.status, false);
      const updatedSummary = r.data.installed
        .map((item) => `${RUNTIME_LABELS[item.runtimeId]?.name ?? item.runtimeId} v${item.version}`)
        .join(', ');
      toast.success(
        runtimes.length === 1 ? 'Runtime extension updated' : 'Runtime extensions updated',
        updatedSummary || 'Verified with Ed25519 and activated.'
      );
      await load();
    } finally {
      setExtUpdatingTarget(null);
    }
  };

  const [extRemoveAsk, setExtRemoveAsk] = useState<{ runtimes?: ZippExtensionRuntimeId[]; name: string } | null>(null);
  const handleRemoveExtensions = async (runtimes?: ZippExtensionRuntimeId[]) => {
    const key = runtimes?.length === 1 ? runtimes[0] : 'all';
    setExtRemoving(key);
    try {
      const r = await api.adminRemoveRuntimeExtensions(runtimes);
      if (r.error || !r.data) {
        toast.error('Could not remove runtime extensions', r.error || undefined);
        return;
      }
      invalidateRuntimeExtensionsConfigCache();
      applyExtStatus(r.data.status, true);
      setExtSelectedDirty(false);
      toast.success(
        runtimes && runtimes.length > 0 ? `Removed ${runtimes.join(', ')}` : 'Removed all runtime extensions',
        r.data.status.installedCount === 0
          ? 'Installation is back to core Apache-2.0 mode.'
          : `${r.data.status.installedCount} runtime pack(s) remain active.`
      );
    } finally {
      setExtRemoving(null);
    }
  };

  const handleSaveExtensionSettings = async (clearToken = false) => {
    setExtSavingSettings(true);
    try {
      const r = await api.adminUpdateRuntimeExtensionsSettings({
        autoUpdateOnUpgrade: extAutoUpdate,
        allowExperimental: extAllowExperimental,
        ...(clearToken
          ? { clearEntitlementToken: true }
          : extTokenInput.trim()
            ? { entitlementToken: extTokenInput.trim() }
            : {}),
      });
      if (r.error || !r.data) {
        toast.error('Could not save runtime extension settings', r.error || undefined);
        return;
      }
      invalidateRuntimeExtensionsConfigCache();
      setExtTokenInput('');
      applyExtStatus(r.data, false);
      toast.success(clearToken ? 'Site entitlement token cleared' : 'Runtime extension settings saved');
    } finally {
      setExtSavingSettings(false);
    }
  };

  const handleApplyIssuedTokenToSite = async (record: RuntimeLicenseRecord) => {
    if (typeof api.adminUpdateRuntimeExtensionsSettings !== 'function') return;
    setExtSavingSettings(true);
    try {
      const r = await api.adminUpdateRuntimeExtensionsSettings({
        entitlementToken: record.token,
      });
      if (r.error || !r.data) {
        toast.error('Could not apply entitlement token to this site', r.error || undefined);
        return;
      }
      invalidateRuntimeExtensionsConfigCache();
      applyExtStatus(r.data, false);
      toast.success('Site entitlement updated', `${record.licenseId} is now configured for hosted SoftN containers.`);
    } finally {
      setExtSavingSettings(false);
    }
  };

  const filteredLicenses = useMemo(() => {
    const list = data?.licenses ?? [];
    if (filter === 'all') return list;
    return list.filter((l) => l.status === filter);
  }, [data, filter]);

  const toggleRuntime = (id: ZippExtensionRuntimeId) => {
    setSelectedRuntimes((cur) => (cur.includes(id) ? cur.filter((r) => r !== id) : [...cur, id]));
  };

  const toggleModule = (mod: ZippExtensionModuleId) => {
    setSelectedModules((cur) => (cur.includes(mod) ? cur.filter((m) => m !== mod) : [...cur, mod]));
  };

  const applicableModules = useMemo(() => {
    const opts = data?.options.modules ?? [];
    return opts.filter((mod) => {
      const owner = MODULE_RUNTIME_OWNER[mod];
      return !owner || selectedRuntimes.includes(owner);
    });
  }, [data, selectedRuntimes]);

  const handleIssue = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!customerId.trim() || selectedRuntimes.length === 0) return;
    setIssuing(true);
    try {
      const allowedDomains = domainsRaw
        .split(/[\s,;]+/)
        .map((s) => s.trim().toLowerCase())
        .filter(Boolean);
      const parsedDays = Math.max(1, Math.min(3650, Math.round(Number(validDays) || 365)));
      const parsedGrace = Math.max(0, Math.min(30, Math.round(Number(offlineGraceDays) || 0))) * 86400;
      const filteredModules = selectedModules.filter((m) => applicableModules.includes(m));
      const r = await api.adminIssueRuntimeLicense({
        customerId: customerId.trim(),
        licenseeName: licenseeName.trim() || undefined,
        audience,
        usageClass,
        allowedRuntimes: selectedRuntimes,
        allowedModules: filteredModules,
        allowedDomains,
        validDays: parsedDays,
        offlineGraceSeconds: parsedGrace,
        notes: notes.trim() || undefined,
        recordLicenseAcceptance: recordAcceptance,
      });
      if (r.error || !r.data?.license) {
        toast.error('Could not issue entitlement token', r.error || undefined);
        return;
      }
      setLatestIssued(r.data.license);
      setCustomerId('');
      setLicenseeName('');
      setDomainsRaw('');
      setNotes('');
      toast.success('Entitlement token issued', `${r.data.license.licenseId} signed with Ed25519.`);
      await load();
    } finally {
      setIssuing(false);
    }
  };

  const handleRevoke = async (licenseId: string) => {
    if (revokeReason.trim().length < 3) {
      toast.error('Reason required', 'Provide a brief reason (at least 3 characters) for the audit log.');
      return;
    }
    setMutatingId(licenseId);
    try {
      const r = await api.adminRevokeRuntimeLicense(licenseId, revokeReason.trim());
      if (r.error || !r.data?.license) {
        toast.error('Could not suspend licence', r.error || undefined);
        return;
      }
      toast.success('Licence suspended', licenseId);
      setRevokeTarget(null);
      setRevokeReason('');
      await load();
    } finally {
      setMutatingId(null);
    }
  };

  const handleReinstate = async (licenseId: string) => {
    setMutatingId(licenseId);
    try {
      const r = await api.adminReinstateRuntimeLicense(licenseId);
      if (r.error || !r.data?.license) {
        toast.error('Could not reinstate licence', r.error || undefined);
        return;
      }
      toast.success('Licence reinstated', licenseId);
      await load();
    } finally {
      setMutatingId(null);
    }
  };

  const handleVerify = async () => {
    if (!verifyTokenRaw.trim()) return;
    setVerifying(true);
    try {
      const r = await api.adminVerifyRuntimeLicense({
        token: verifyTokenRaw.trim(),
        runtimeId: verifyRuntime || undefined,
        hostname: verifyHostname.trim() || undefined,
      });
      if (r.error || !r.data) {
        toast.error('Verification failed', r.error || undefined);
        return;
      }
      setVerifyResult(r.data);
    } finally {
      setVerifying(false);
    }
  };

  const statusBadge = (status: RuntimeLicenseRecord['status']) => {
    if (status === 'active') return <Badge variant="success">active</Badge>;
    if (status === 'revoked') return <Badge variant="error">suspended</Badge>;
    return <Badge variant="warning">expired</Badge>;
  };

  const outdatedPackIds = useMemo(
    () => (extStatus ? extStatus.packs.filter((p) => p.installed && p.updateAvailable).map((p) => p.runtimeId) : []),
    [extStatus]
  );
  const extBusy = extInstalling || extUpdatingTarget !== null || extRemoving !== null;
  const canInstallExtensions =
    Boolean(extStatus?.supported) &&
    extSelected.length > 0 &&
    Boolean(extStatus?.licenseAccepted || extAcceptLicense) &&
    !extBusy;

  return (
    <div className="space-y-4">
      {/* Panel 1: Proprietary ZIPP Runtime Extensions installer & licence acceptance */}
      {typeof api.adminGetRuntimeExtensions === 'function' && (
        <Panel
          title="ZIPP Runtime Extensions (SoftN container)"
          icon={<Package className="h-4 w-4" />}
          description="Install optional proprietary WebAssembly runtimes from f2i-com/zipp-extensions so SoftN containers can run Flash (.swf/.zbc), .NET/VB6 (.exe/.dll), Android (.apk), Office, BI, and experimental iOS apps. FormLogic ships core Apache-2.0 only by default; every downloaded pack is verified with Ed25519 signatures and SHA-256 checksums before activation."
          actions={
            <div className="flex flex-wrap items-center gap-2">
              {extStatus && (
                <>
                  <Badge variant={extStatus.installedCount > 0 ? 'success' : 'default'}>
                    {extStatus.installedCount > 0 ? `${extStatus.installedCount} installed` : 'Core only (Apache-2.0)'}
                  </Badge>
                  {extStatus.installedCount > 0 && extStatus.active && (
                    <Badge variant="success">
                      {extStatus.authorizationMode === 'commercial-token'
                        ? 'Commercial licence active'
                        : extStatus.authorizationMode === 'server-key-auto'
                          ? 'Active (FormLogic host key)'
                          : `Active (licence v${extStatus.license.version} accepted)`}
                    </Badge>
                  )}
                  {extStatus.updatesAvailable > 0 && (
                    <Badge variant="info">
                      {extStatus.updatesAvailable} update{extStatus.updatesAvailable === 1 ? '' : 's'}
                    </Badge>
                  )}
                </>
              )}
              <Button
                size="sm"
                variant="outline"
                isLoading={extChecking}
                disabled={extBusy}
                onClick={() => void loadExtensions(true)}
                leftIcon={<RefreshCw className="h-3.5 w-3.5" />}
              >
                Check GitHub for updates
              </Button>
            </div>
          }
        >
          {extStatus === null && !extLoadError && <AdminSpinner label="Loading runtime extensions status" />}
          {extLoadError && <AdminError message={extLoadError} onRetry={() => void loadExtensions(false)} />}

          {extStatus && (
            <div className="space-y-4">
              {!extStatus.supported && (
                <div className="flex items-start gap-2 rounded-lg border border-amber-300 bg-amber-50 p-3 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
                  <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />
                  <div>
                    <strong>Server prerequisite missing for runtime extensions:</strong>{' '}
                    {[
                      !extStatus.webRootResolved && 'FORMLOGIC_WEB_ROOT not resolved',
                      !extStatus.sodiumAvailable && 'PHP sodium extension',
                      !extStatus.curlAvailable && 'PHP curl extension',
                      !extStatus.zipAvailable && 'PHP zip extension',
                    ]
                      .filter(Boolean)
                      .join(', ')}
                    .
                  </div>
                </div>
              )}

              {extStatus.remoteError && (
                <div
                  role="alert"
                  className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200"
                >
                  Could not reach GitHub releases for <code>{extStatus.license.repository}</code>: {extStatus.remoteError}
                </div>
              )}

              {/* Licence agreement acceptance box */}
              <div className="space-y-2.5 rounded-xl border border-gray-200 bg-gray-50 p-3.5 text-xs dark:border-slate-700 dark:bg-slate-800/60">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="font-semibold text-gray-900 dark:text-white">
                      {extStatus.license.identifier} v{extStatus.license.version}
                    </span>
                    {extStatus.licenseAccepted ? (
                      <Badge variant="success">Licence accepted</Badge>
                    ) : (
                      <Badge variant="warning">Acceptance required to install</Badge>
                    )}
                  </div>
                  <a
                    href={extStatus.license.url}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="inline-flex items-center gap-1 font-medium text-primary-600 hover:underline dark:text-primary-400"
                  >
                    Read full LICENSE-RUNTIMES.txt <ExternalLink className="h-3 w-3" />
                  </a>
                </div>
                <div className="text-[11px] text-gray-600 dark:text-slate-300">
                  Licensor: <strong>{extStatus.license.licensor}</strong> · ABN {extStatus.license.abn} · ACN{' '}
                  {extStatus.license.acn} · SHA-256 <code>{extStatus.license.sha256.slice(0, 16)}…</code>
                </div>

                {extStatus.licenseAccepted && extStatus.licenseAcceptance ? (
                  <div className="space-y-2">
                    <div className="flex items-center gap-1.5 text-emerald-800 dark:text-emerald-300">
                      <CheckCircle2 className="h-4 w-4 shrink-0" />
                      <span>
                        Accepted on {formatDateTimeInZone(extStatus.licenseAcceptance.acceptedAt, tz)} (
                        {extStatus.licenseAcceptance.source}).
                      </span>
                    </div>
                    <details className="text-gray-600 dark:text-slate-300">
                      <summary className="cursor-pointer font-medium text-gray-700 dark:text-slate-200">
                        Review licence summary
                      </summary>
                      <ul className="mt-2 list-disc space-y-1 pl-5 text-[11px]">
                        {extStatus.license.summaryPoints.map((pt, i) => (
                          <li key={i}>{pt}</li>
                        ))}
                      </ul>
                    </details>
                  </div>
                ) : (
                  <>
                    <div tabIndex={0} role="region" aria-label="Licence summary" className="max-h-36 overflow-y-auto rounded-lg border border-gray-200 bg-white p-2.5 text-[11px] leading-relaxed text-gray-700 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-300">
                      <ul className="list-disc space-y-1 pl-4">
                        {extStatus.license.summaryPoints.map((pt, i) => (
                          <li key={i}>{pt}</li>
                        ))}
                      </ul>
                    </div>
                    <label
                      htmlFor="ext-accept-license"
                      className="flex cursor-pointer items-start gap-2 rounded-lg border border-amber-300 bg-amber-50/70 p-2.5 text-xs text-gray-900 dark:border-amber-700/60 dark:bg-amber-950/30 dark:text-slate-100"
                    >
                      <input
                        id="ext-accept-license"
                        type="checkbox"
                        checked={extAcceptLicense}
                        onChange={(e) => setExtAcceptLicense(e.target.checked)}
                        className="mt-0.5"
                      />
                      <span>
                        I have read and accept the <strong>{extStatus.license.identifier}</strong> (v
                        {extStatus.license.version}) from {extStatus.license.licensor} (ABN {extStatus.license.abn}),
                        and confirm I have authority to accept it for this installation.
                      </span>
                    </label>
                  </>
                )}
              </div>

              {/* Runtime pack selector */}
              <div className="space-y-2">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <div className="text-xs font-semibold text-gray-800 dark:text-slate-200">
                    Runtime extension packs ({extStatus.packs.length})
                  </div>
                  <div className="flex items-center gap-2 text-xs">
                    <button
                      type="button"
                      onClick={() => {
                        setExtSelectedDirty(true);
                        setExtSelected(extStatus.packs.filter((p) => !p.experimental).map((p) => p.runtimeId));
                      }}
                      className="text-primary-600 hover:underline dark:text-primary-400"
                    >
                      Select stable (5)
                    </button>
                    <span className="text-gray-300 dark:text-slate-600">·</span>
                    <button
                      type="button"
                      onClick={() => {
                        setExtSelectedDirty(true);
                        setExtSelected(extStatus.packs.map((p) => p.runtimeId));
                      }}
                      className="text-primary-600 hover:underline dark:text-primary-400"
                    >
                      Select all
                    </button>
                  </div>
                </div>

                <div className="grid gap-2 sm:grid-cols-2">
                  {extStatus.packs.map((pack) => {
                    const checked = extSelected.includes(pack.runtimeId);
                    return (
                      <div
                        key={pack.runtimeId}
                        className={cn(
                          'flex items-start justify-between gap-2 rounded-lg border p-2.5 text-xs',
                          checked
                            ? 'border-primary-500 bg-primary-50/50 dark:border-primary-400 dark:bg-primary-950/20'
                            : 'border-gray-200 dark:border-slate-700'
                        )}
                      >
                        <label className="flex min-w-0 flex-1 cursor-pointer items-start gap-2">
                          <input
                            type="checkbox"
                            checked={checked}
                            disabled={extBusy}
                            onChange={() => toggleExtPack(pack.runtimeId)}
                            className="mt-0.5"
                          />
                          <span className="min-w-0">
                            <span className="flex flex-wrap items-center gap-1.5">
                              <span className="font-semibold text-gray-900 dark:text-white">{pack.displayName}</span>
                              {pack.experimental && <Badge variant="warning">experimental</Badge>}
                              {pack.installed && pack.installedVersion && (
                                <Badge variant="success">v{pack.installedVersion}</Badge>
                              )}
                              {pack.updateAvailable && pack.latestVersion && (
                                <Badge variant="info">update → v{pack.latestVersion}</Badge>
                              )}
                            </span>
                            <span className="mt-0.5 block text-gray-600 dark:text-slate-400">{pack.description}</span>
                            <span className="mt-0.5 block font-mono text-[11px] text-gray-500 dark:text-slate-400">
                              {pack.formats.join(', ')}
                              {pack.latestArchiveBytes ? ` · ${formatBytes(pack.latestArchiveBytes)}` : ''}
                            </span>
                          </span>
                        </label>
                        {pack.installed && (
                          <div className="flex shrink-0 items-center gap-1.5">
                            {pack.updateAvailable && (
                              <Button
                                size="sm"
                                isLoading={extUpdatingTarget === pack.runtimeId}
                                disabled={extBusy || !(extStatus.licenseAccepted || extAcceptLicense)}
                                onClick={() => void handleUpdateExtensions([pack.runtimeId], pack.runtimeId)}
                                leftIcon={<DownloadCloud className="h-3.5 w-3.5" />}
                                aria-label={`Update ${pack.displayName}`}
                              >
                                Update
                              </Button>
                            )}
                            <Button
                              size="sm"
                              variant="outline"
                              isLoading={extRemoving === pack.runtimeId}
                              disabled={extBusy}
                              onClick={() => setExtRemoveAsk({ runtimes: [pack.runtimeId], name: pack.displayName })}
                              aria-label={`Remove ${pack.displayName}`}
                            >
                              <Trash2 className="h-3.5 w-3.5" />
                            </Button>
                          </div>
                        )}
                      </div>
                    );
                  })}
                </div>

                <div className="flex flex-wrap items-center gap-2 pt-1">
                  {outdatedPackIds.length > 0 && (
                    <Button
                      size="sm"
                      isLoading={extUpdatingTarget === 'outdated'}
                      disabled={extBusy || !(extStatus.licenseAccepted || extAcceptLicense)}
                      onClick={() => void handleUpdateExtensions(outdatedPackIds, 'outdated')}
                      leftIcon={<RefreshCw className="h-4 w-4" />}
                    >
                      {extUpdatingTarget === 'outdated'
                        ? 'Updating packs…'
                        : `Update available (${outdatedPackIds.length})`}
                    </Button>
                  )}
                  <Button
                    size="sm"
                    variant={outdatedPackIds.length > 0 ? 'outline' : 'primary'}
                    isLoading={extInstalling}
                    disabled={!canInstallExtensions}
                    onClick={() => void handleInstallExtensions()}
                    leftIcon={<DownloadCloud className="h-4 w-4" />}
                  >
                    {extInstalling
                      ? 'Downloading & verifying…'
                      : extStatus.installedCount > 0
                        ? `Install / update selected (${extSelected.length})`
                        : `Accept & install selected (${extSelected.length})`}
                  </Button>
                  {extStatus.installedCount > 0 && (
                    <Button
                      size="sm"
                      variant="outline"
                      isLoading={extRemoving === 'all'}
                      disabled={extBusy}
                      onClick={() => setExtRemoveAsk({ name: 'every runtime extension' })}
                      leftIcon={<Trash2 className="h-3.5 w-3.5" />}
                    >
                      Remove all (core-only)
                    </Button>
                  )}
                  <span className={HELP}>
                    Updates fetch directly from signed <code>f2i-com/zipp-extensions</code> releases (no FormLogic release required).
                  </span>
                </div>
              </div>

              {/* Site upgrade behaviour & optional commercial entitlement token */}
              <div className="space-y-3 rounded-xl border border-gray-200 p-3.5 text-xs dark:border-slate-700">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <span className="font-semibold text-gray-900 dark:text-white">
                    Site runtime licensing &amp; upgrade settings
                  </span>
                  {extStatus.settings.entitlementConfigured ? (
                    <Badge variant={extStatus.settings.entitlementValid ? 'success' : 'error'}>
                      {extStatus.settings.entitlementValid
                        ? `Commercial token active (${extStatus.settings.entitlementSource})`
                        : 'Commercial token invalid'}
                    </Badge>
                  ) : extStatus.authorizationMode === 'server-key-auto' ? (
                    <Badge variant="success">Auto-signed by FormLogic host key</Badge>
                  ) : extStatus.authorizationMode === 'license-accepted' ? (
                    <Badge variant="success">Active via accepted licence (v{extStatus.license.version})</Badge>
                  ) : (
                    <Badge variant="default">Not yet activated</Badge>
                  )}
                </div>

                {extStatus.installedCount > 0 && extStatus.authorizationMode === 'license-accepted' && (
                  <p className="rounded-lg border border-emerald-200 bg-emerald-50/70 px-3 py-2 text-[11px] text-emerald-900 dark:border-emerald-800/60 dark:bg-emerald-950/30 dark:text-emerald-200">
                    Installed runtime extensions are <strong>ready to use</strong> in SoftN containers under your accepted{' '}
                    <code>{extStatus.license.identifier}</code> v{extStatus.license.version} agreement. Commercial
                    production or public hosting under §6 can optionally attach an official Website Live Pty Ltd
                    entitlement token below.
                  </p>
                )}

                <div className="space-y-1.5">
                  <label className="flex cursor-pointer items-center gap-2 text-gray-700 dark:text-slate-300">
                    <input
                      type="checkbox"
                      checked={extAutoUpdate}
                      onChange={(e) => setExtAutoUpdate(e.target.checked)}
                    />
                    <span>Automatically refresh installed ZIPP Runtime Extensions during FormLogic upgrades</span>
                  </label>
                  <label className="flex cursor-pointer items-center gap-2 text-gray-700 dark:text-slate-300">
                    <input
                      type="checkbox"
                      checked={extAllowExperimental}
                      onChange={(e) => setExtAllowExperimental(e.target.checked)}
                    />
                    <span>Allow experimental runtimes (ZIPP-iOS) inside hosted SoftN containers</span>
                  </label>
                </div>

                <div className="space-y-1.5">
                  <label
                    htmlFor="ext-site-entitlement"
                    className="block font-medium text-gray-700 dark:text-slate-300"
                  >
                    Official commercial entitlement token (optional — for commercial / public hosting under §6)
                  </label>
                  <p className={HELP}>
                    Paste an Ed25519-signed token issued from <code>https://formlogic.com</code> with audience{' '}
                    <code>formlogic</code> (or set <code>ZIPP_EXT_ENTITLEMENT_TOKEN</code> in <code>backend/.env</code>).
                    When configured, it replaces the local licence-acceptance token automatically.
                  </p>
                  {extStatus.settings.entitlementReason && (
                    <p
                      className={cn(
                        'text-[11px]',
                        extStatus.settings.entitlementValid
                          ? 'text-emerald-700 dark:text-emerald-300'
                          : 'text-red-700 dark:text-red-300'
                      )}
                    >
                      {extStatus.settings.entitlementReason}
                    </p>
                  )}
                  <textarea
                    id="ext-site-entitlement"
                    aria-label="Site commercial entitlement token"
                    rows={2}
                    value={extTokenInput}
                    onChange={(e) => setExtTokenInput(e.target.value)}
                    placeholder='Paste signed entitlement token JSON envelope ({ "tokenVersion": 1, "algorithm": "Ed25519", ... })'
                    className={cn(FIELD, 'font-mono text-xs')}
                  />
                </div>

                <div className="flex flex-wrap items-center gap-2">
                  <Button
                    size="sm"
                    variant="outline"
                    isLoading={extSavingSettings}
                    disabled={extInstalling || extRemoving !== null}
                    onClick={() => void handleSaveExtensionSettings(false)}
                    leftIcon={<Save className="h-3.5 w-3.5" />}
                  >
                    Save extension settings
                  </Button>
                  {extStatus.settings.entitlementSource === 'admin' && (
                    <Button
                      size="sm"
                      variant="outline"
                      disabled={extSavingSettings}
                      onClick={() => void handleSaveExtensionSettings(true)}
                    >
                      Clear saved token
                    </Button>
                  )}
                </div>
              </div>
            </div>
          )}
        </Panel>
      )}

      {/* Panel 2: Commercial entitlement token issuer, ledger & verifier */}
      <Panel
        title="ZIPP Runtime Extension Licences"
        icon={<KeyRound className="h-4 w-4" />}
        description="Issue, verify, suspend, and reinstate Ed25519-signed commercial entitlement tokens for proprietary WebAssembly runtimes (ZIPP-.NET/VB6, ZIPP-Flash, ZIPP-Android, ZIPP-Office, ZIPP-BI, ZIPP-iOS). Apache-2.0 SoftN Core and ZIPP Core never require entitlements."
        actions={
          data && (
            <Badge variant={data.key.configured ? 'success' : 'warning'}>
              {data.key.configured ? 'Signing key active' : 'Verify-only (key not mounted)'}
            </Badge>
          )
        }
      >
        {data === null && !loadError && <AdminSpinner label="Loading runtime licence ledger" />}
        {loadError && <AdminError message={loadError} onRetry={() => setReloadTick((t) => t + 1)} />}

        {data && (
          <div className="space-y-5">
            {/* Licensor & Ed25519 key status */}
            <div className="rounded-lg border border-gray-200 bg-gray-50 p-3 text-xs dark:border-slate-700 dark:bg-slate-800/60">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                  <span className="font-semibold text-gray-900 dark:text-white">{data.key.licensor}</span>
                  <span className="text-gray-600 dark:text-slate-300">
                    {' '}
                    · ABN {data.key.abn} · ACN {data.key.acn} · {data.key.licenseIdentifier} v{data.key.licenseVersion}
                  </span>
                </div>
                <a
                  href={data.key.licenseUrl}
                  target="_blank"
                  rel="noopener noreferrer"
                  className="inline-flex items-center gap-1 font-medium text-primary-600 hover:underline dark:text-primary-400"
                >
                  Full licence text <ExternalLink className="h-3 w-3" />
                </a>
              </div>
              <div className="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 font-mono text-[11px] text-gray-600 dark:text-slate-300">
                <span>keyId: {data.key.keyId}</span>
                <span>pubkey: {data.key.publicKeyBase64Url}</span>
                <button
                  type="button"
                  onClick={() => void copyText(data.key.publicKeyBase64Url, 'public key')}
                  className="inline-flex items-center gap-1 font-sans text-primary-600 hover:underline dark:text-primary-400"
                >
                  <Copy className="h-3 w-3" /> Copy key
                </button>
              </div>
              {!data.key.configured && (
                <p className="mt-2 text-gray-600 dark:text-slate-300">
                  <strong>Verify-only mode</strong> — this server does not hold the Website Live Pty Ltd licensor
                  private key (normal for local and self-hosted FormLogic installs; extensions installed above work
                  automatically once you accept the licence). To issue commercial tokens for customers, mount{' '}
                  <code className="rounded bg-gray-200 px-1 dark:bg-slate-700">ZIPP_EXT_ENTITLEMENT_PRIVATE_KEY_FILE</code>{' '}
                  or{' '}
                  <code className="rounded bg-gray-200 px-1 dark:bg-slate-700">ZIPP_EXT_ENTITLEMENT_PRIVATE_KEY</code> in{' '}
                  <code>backend/.env</code>.
                </p>
              )}
              {data.key.error && <p className="mt-1 text-red-700 dark:text-red-300">{data.key.error}</p>}
            </div>

            {/* Summary counters */}
            <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
              {([
                ['Total', data.counts.total],
                ['Active', data.counts.active],
                ['Suspended', data.counts.revoked],
                ['Expired', data.counts.expired],
              ] as const).map(([label, count]) => (
                <div
                  key={label}
                  className="rounded-lg border border-gray-200 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-900"
                >
                  <div className="text-[11px] font-medium uppercase tracking-wide text-gray-500 dark:text-slate-400">
                    {label}
                  </div>
                  <div className="text-lg font-bold text-gray-900 dark:text-white">{count}</div>
                </div>
              ))}
            </div>

            {/* Issue new entitlement token form (collapsed when licensor key isn't mounted on this host) */}
            <details open={data.key.configured} className="rounded-xl border border-gray-200 p-4 dark:border-slate-700">
              <summary className="cursor-pointer text-sm font-semibold text-gray-900 dark:text-white">
                Issue commercial entitlement token
                {!data.key.configured && (
                  <span className="ml-2 text-xs font-normal text-gray-500 dark:text-slate-400">
                    (licensor server only — requires signing key)
                  </span>
                )}
              </summary>
              <form onSubmit={(e) => void handleIssue(e)} className="mt-3 space-y-3">
              <div className="grid gap-3 sm:grid-cols-2">
                <div>
                  <label htmlFor="rl-customer" className="mb-1 block text-xs font-medium text-gray-600 dark:text-slate-300">
                    Customer ID *
                  </label>
                  <input
                    id="rl-customer"
                    required
                    maxLength={120}
                    value={customerId}
                    onChange={(e) => setCustomerId(e.target.value)}
                    placeholder="e.g. CUST-ACME-001"
                    className={FIELD}
                  />
                </div>
                <div>
                  <label htmlFor="rl-licensee" className="mb-1 block text-xs font-medium text-gray-600 dark:text-slate-300">
                    Organisation / licensee name
                  </label>
                  <input
                    id="rl-licensee"
                    maxLength={160}
                    value={licenseeName}
                    onChange={(e) => setLicenseeName(e.target.value)}
                    placeholder="e.g. Acme Holdings Pty Ltd"
                    className={FIELD}
                  />
                </div>
                <div>
                  <label htmlFor="rl-usage" className="mb-1 block text-xs font-medium text-gray-600 dark:text-slate-300">
                    Licensing tier / usage class
                  </label>
                  <select
                    id="rl-usage"
                    value={usageClass}
                    onChange={(e) => setUsageClass(e.target.value as RuntimeLicenseUsageClass)}
                    className={FIELD}
                  >
                    {data.options.usageClasses.map((u) => (
                      <option key={u} value={u}>
                        {USAGE_CLASS_LABELS[u] ?? u}
                      </option>
                    ))}
                  </select>
                </div>
                <div>
                  <label htmlFor="rl-audience" className="mb-1 block text-xs font-medium text-gray-600 dark:text-slate-300">
                    Target host audience
                  </label>
                  <select
                    id="rl-audience"
                    value={audience}
                    onChange={(e) => setAudience(e.target.value as RuntimeLicenseAudience)}
                    className={FIELD}
                  >
                    {data.options.audiences.map((a) => (
                      <option key={a} value={a}>
                        {AUDIENCE_LABELS[a] ?? a}
                      </option>
                    ))}
                  </select>
                </div>
              </div>

              <div>
                <div className="mb-1.5 text-xs font-medium text-gray-600 dark:text-slate-300">Allowed runtimes *</div>
                <div className="grid gap-2 sm:grid-cols-2">
                  {data.options.runtimes.map((rt) => {
                    const meta = RUNTIME_LABELS[rt] ?? { name: rt, note: '' };
                    const checked = selectedRuntimes.includes(rt);
                    return (
                      <label
                        key={rt}
                        className={cn(
                          'flex cursor-pointer items-start gap-2 rounded-lg border px-3 py-2 text-xs',
                          checked
                            ? 'border-primary-500 bg-primary-50/60 dark:border-primary-400 dark:bg-primary-950/30'
                            : 'border-gray-200 dark:border-slate-700'
                        )}
                      >
                        <input
                          type="checkbox"
                          checked={checked}
                          onChange={() => toggleRuntime(rt)}
                          className="mt-0.5"
                        />
                        <span>
                          <span className="font-semibold text-gray-900 dark:text-white">{meta.name}</span>
                          {meta.experimental && (
                            <span className="ml-1.5 rounded bg-amber-100 px-1 py-0.5 text-[10px] font-semibold text-amber-800 dark:bg-amber-900/50 dark:text-amber-200">
                              experimental
                            </span>
                          )}
                          {meta.note && <span className="block text-gray-500 dark:text-slate-400">{meta.note}</span>}
                        </span>
                      </label>
                    );
                  })}
                </div>
              </div>

              {applicableModules.length > 0 && (
                <div className="flex flex-wrap items-center gap-4 text-xs">
                  <span className="font-medium text-gray-600 dark:text-slate-300">Optional runtime modules:</span>
                  {applicableModules.map((mod) => (
                    <label key={mod} className="inline-flex cursor-pointer items-center gap-1.5">
                      <input
                        type="checkbox"
                        checked={selectedModules.includes(mod)}
                        onChange={() => toggleModule(mod)}
                      />
                      <span className="font-mono">{mod}</span>
                    </label>
                  ))}
                </div>
              )}

              <div className="grid gap-3 sm:grid-cols-3">
                <div className="sm:col-span-1">
                  <label htmlFor="rl-days" className="mb-1 block text-xs font-medium text-gray-600 dark:text-slate-300">
                    Validity (days, 1–3650)
                  </label>
                  <input
                    id="rl-days"
                    type="number"
                    min={1}
                    max={3650}
                    value={validDays}
                    onChange={(e) => setValidDays(e.target.value)}
                    className={FIELD}
                  />
                </div>
                <div className="sm:col-span-1">
                  <label htmlFor="rl-grace" className="mb-1 block text-xs font-medium text-gray-600 dark:text-slate-300">
                    Offline grace (days, 0–30)
                  </label>
                  <input
                    id="rl-grace"
                    type="number"
                    min={0}
                    max={30}
                    value={offlineGraceDays}
                    onChange={(e) => setOfflineGraceDays(e.target.value)}
                    className={FIELD}
                  />
                </div>
                <div className="sm:col-span-1">
                  <label htmlFor="rl-domains" className="mb-1 block text-xs font-medium text-gray-600 dark:text-slate-300">
                    Allowed domains (comma-separated)
                  </label>
                  <input
                    id="rl-domains"
                    value={domainsRaw}
                    onChange={(e) => setDomainsRaw(e.target.value)}
                    placeholder="app.acme.com, *.staging.acme.com"
                    className={FIELD}
                  />
                </div>
              </div>

              <div>
                <label htmlFor="rl-notes" className="mb-1 block text-xs font-medium text-gray-600 dark:text-slate-300">
                  Internal notes / contract reference
                </label>
                <input
                  id="rl-notes"
                  maxLength={500}
                  value={notes}
                  onChange={(e) => setNotes(e.target.value)}
                  placeholder="e.g. Annual invoice #INV-2026-042"
                  className={FIELD}
                />
              </div>

              <label className="flex cursor-pointer items-center gap-2 text-xs text-gray-700 dark:text-slate-300">
                <input
                  type="checkbox"
                  checked={recordAcceptance}
                  onChange={(e) => setRecordAcceptance(e.target.checked)}
                />
                <span>Record server-side Licence v{data.key.licenseVersion} acceptance for this customer (§16)</span>
              </label>

              <div className="flex items-center gap-2">
                <Button
                  type="submit"
                  size="sm"
                  isLoading={issuing}
                  disabled={!data.key.configured || !customerId.trim() || selectedRuntimes.length === 0}
                  leftIcon={<KeyRound className="h-4 w-4" />}
                >
                  Issue signed token
                </Button>
                <span className={HELP}>Authorised end users inherit coverage under §6.1.</span>
              </div>
            </form>
            </details>

            {latestIssued && (
              <div className="rounded-lg border border-emerald-300 bg-emerald-50 p-3 text-xs dark:border-emerald-800 dark:bg-emerald-950/40">
                <div className="flex flex-wrap items-center justify-between gap-2 font-semibold text-emerald-900 dark:text-emerald-200">
                  <span className="inline-flex items-center gap-1.5">
                    <CheckCircle2 className="h-4 w-4" /> Issued {latestIssued.licenseId} ({latestIssued.customerId})
                  </span>
                  <div className="flex flex-wrap gap-1.5">
                    {extStatus && (
                      <Button
                        size="sm"
                        variant="outline"
                        isLoading={extSavingSettings}
                        onClick={() => void handleApplyIssuedTokenToSite(latestIssued)}
                      >
                        Apply to this site
                      </Button>
                    )}
                    <Button
                      size="sm"
                      variant="outline"
                      onClick={() => void copyText(JSON.stringify(latestIssued.token, null, 2), `${latestIssued.licenseId} token`)}
                      leftIcon={<Copy className="h-3.5 w-3.5" />}
                    >
                      Copy signed token
                    </Button>
                  </div>
                </div>
                <pre className="mt-2 max-h-36 overflow-auto rounded bg-white p-2 font-mono text-[11px] text-gray-800 dark:bg-slate-900 dark:text-slate-200">
                  {JSON.stringify(latestIssued.token, null, 2)}
                </pre>
              </div>
            )}

            {/* Issued licences ledger */}
            <div className="space-y-2">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="text-sm font-semibold text-gray-900 dark:text-white">Issued licences</div>
                <div className="flex gap-1 text-xs">
                  {(['all', 'active', 'revoked', 'expired'] as const).map((tab) => (
                    <button
                      key={tab}
                      type="button"
                      onClick={() => setFilter(tab)}
                      className={cn(
                        'rounded-md px-2.5 py-1 capitalize',
                        filter === tab
                          ? 'bg-primary-600 text-primary-foreground'
                          : 'bg-gray-100 text-gray-700 hover:bg-gray-200 dark:bg-slate-800 dark:text-slate-300'
                      )}
                    >
                      {tab === 'revoked' ? 'suspended' : tab}
                    </button>
                  ))}
                </div>
              </div>

              {filteredLicenses.length === 0 ? (
                <p className={HELP}>No runtime licences in this view yet.</p>
              ) : (
                <div className={ROW_BOX}>
                  {filteredLicenses.map((lic) => (
                    <div key={lic.licenseId} className="space-y-2 px-3 py-2.5 text-xs">
                      <div className="flex flex-wrap items-start justify-between gap-2">
                        <div className="min-w-0">
                          <div className="flex flex-wrap items-center gap-2">
                            <span className="font-mono font-semibold text-gray-900 dark:text-white">{lic.licenseId}</span>
                            {statusBadge(lic.status)}
                            <span className="font-medium text-gray-800 dark:text-slate-200">
                              {lic.licenseeName ? `${lic.licenseeName} (${lic.customerId})` : lic.customerId}
                            </span>
                          </div>
                          <div className="mt-0.5 text-gray-600 dark:text-slate-400">
                            {lic.usageClass} · aud: <code>{lic.audience}</code> · runtimes:{' '}
                            <code>{lic.allowedRuntimes.join(', ')}</code>
                            {lic.allowedModules.length > 0 && (
                              <>
                                {' '}
                                · modules: <code>{lic.allowedModules.join(', ')}</code>
                              </>
                            )}
                          </div>
                          <div className="mt-0.5 text-gray-500 dark:text-slate-400">
                            Expires {formatDateTimeInZone(lic.expiresAt, tz)}
                            {lic.allowedDomains.length > 0 && ` · domains: ${lic.allowedDomains.join(', ')}`}
                            {lic.notes && ` · ${lic.notes}`}
                          </div>
                          {lic.revocationReason && (
                            <div className="mt-0.5 text-red-700 dark:text-red-300">
                              Suspended: {lic.revocationReason}
                            </div>
                          )}
                        </div>
                        <div className="flex flex-wrap gap-1.5">
                          <Button
                            size="sm"
                            variant="outline"
                            onClick={() => void copyText(JSON.stringify(lic.token), `${lic.licenseId} token`)}
                            leftIcon={<Copy className="h-3.5 w-3.5" />}
                          >
                            Copy token
                          </Button>
                          {lic.status === 'revoked' ? (
                            <Button
                              size="sm"
                              variant="outline"
                              isLoading={mutatingId === lic.licenseId}
                              onClick={() => void handleReinstate(lic.licenseId)}
                              leftIcon={<RotateCcw className="h-3.5 w-3.5" />}
                            >
                              Reinstate
                            </Button>
                          ) : (
                            <Button
                              size="sm"
                              variant="danger"
                              disabled={mutatingId === lic.licenseId}
                              onClick={() => {
                                setRevokeTarget(revokeTarget === lic.licenseId ? null : lic.licenseId);
                                setRevokeReason('');
                              }}
                              leftIcon={<Ban className="h-3.5 w-3.5" />}
                            >
                              Suspend
                            </Button>
                          )}
                        </div>
                      </div>
                      {revokeTarget === lic.licenseId && (
                        <div className="flex flex-wrap items-center gap-2 pt-1">
                          <input
                            value={revokeReason}
                            onChange={(e) => setRevokeReason(e.target.value)}
                            placeholder="Reason for suspension / revocation (§9.1 or §9.2)"
                            className={cn(FIELD, 'max-w-md py-1.5 text-xs')}
                          />
                          <Button
                            size="sm"
                            variant="danger"
                            isLoading={mutatingId === lic.licenseId}
                            onClick={() => void handleRevoke(lic.licenseId)}
                          >
                            Confirm suspend
                          </Button>
                          <Button size="sm" variant="outline" onClick={() => setRevokeTarget(null)}>
                            Cancel
                          </Button>
                        </div>
                      )}
                    </div>
                  ))}
                </div>
              )}
            </div>

            {/* Token verifier */}
            <div className="space-y-2 rounded-xl border border-gray-200 p-4 dark:border-slate-700">
              <div className="flex items-center gap-1.5 text-sm font-semibold text-gray-900 dark:text-white">
                <ShieldCheck className="h-4 w-4" /> Verify entitlement token
              </div>
              <textarea
                id="rl-verify-token"
                aria-label="Entitlement token to verify"
                rows={3}
                value={verifyTokenRaw}
                onChange={(e) => setVerifyTokenRaw(e.target.value)}
                placeholder='Paste signed token JSON envelope ({ "tokenVersion": 1, "algorithm": "Ed25519", ... })'
                className={cn(FIELD, 'font-mono text-xs')}
              />
              <div className="flex flex-wrap items-center gap-2">
                <select
                  aria-label="Check runtime"
                  value={verifyRuntime}
                  onChange={(e) => setVerifyRuntime(e.target.value)}
                  className={cn(FIELD, 'w-auto py-1.5 text-xs')}
                >
                  <option value="">Any runtime</option>
                  {data.options.runtimes.map((rt) => (
                    <option key={rt} value={rt}>
                      {rt}
                    </option>
                  ))}
                </select>
                <input
                  aria-label="Check hostname"
                  value={verifyHostname}
                  onChange={(e) => setVerifyHostname(e.target.value)}
                  placeholder="Optional hostname (e.g. app.acme.com)"
                  className={cn(FIELD, 'max-w-xs py-1.5 text-xs')}
                />
                <Button size="sm" variant="outline" isLoading={verifying} disabled={!verifyTokenRaw.trim()} onClick={() => void handleVerify()}>
                  Verify signature
                </Button>
              </div>
              {verifyResult && (
                <div
                  role="status"
                  className={cn(
                    'rounded-lg border p-2.5 text-xs',
                    verifyResult.valid
                      ? 'border-emerald-300 bg-emerald-50 text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200'
                      : 'border-red-300 bg-red-50 text-red-900 dark:border-red-800 dark:bg-red-950/40 dark:text-red-200'
                  )}
                >
                  <div className="font-semibold">{verifyResult.valid ? 'VALID' : 'INVALID'}: {verifyResult.reason}</div>
                  {verifyResult.claims && (
                    <pre className="mt-1.5 max-h-36 overflow-auto rounded bg-white/80 p-2 font-mono text-[11px] dark:bg-slate-900/80">
                      {JSON.stringify(verifyResult.claims, null, 2)}
                    </pre>
                  )}
                </div>
              )}
            </div>

            {/* Server-side acceptance audit trail (§16) */}
            {data.acceptances.length > 0 && (
              <div className="space-y-1.5">
                <div className="text-xs font-semibold text-gray-700 dark:text-slate-300">
                  Recent server-side licence acceptances ({data.acceptances.length})
                </div>
                <div className={ROW_BOX}>
                  {data.acceptances.slice(0, 10).map((acc) => (
                    <div key={acc.id} className="flex flex-wrap items-center justify-between gap-2 px-3 py-1.5 text-[11px] text-gray-600 dark:text-slate-300">
                      <span>
                        <strong className="text-gray-900 dark:text-white">{acc.customerId}</strong> ·{' '}
                        <code>{acc.runtimeId}</code> · v{acc.licenseVersion} (
                        <code>{acc.licenseSha256.slice(0, 12)}…</code>)
                        {acc.licenseId && ` · ${acc.licenseId}`}
                      </span>
                      <span>{formatDateTimeInZone(acc.acceptedAt, tz)}</span>
                    </div>
                  ))}
                </div>
              </div>
            )}
          </div>
        )}
      </Panel>
      <ConfirmDialog
        isOpen={extRemoveAsk !== null}
        onClose={() => setExtRemoveAsk(null)}
        onConfirm={() => { const ask = extRemoveAsk; setExtRemoveAsk(null); if (ask) void handleRemoveExtensions(ask.runtimes); }}
        title={`Remove ${extRemoveAsk?.name ?? 'this extension'}?`}
        message="Apps on this site that need it stop working until it is installed again. The apps themselves and their data stay."
        confirmLabel="Remove"
        variant="danger"
      />
    </div>
  );
}
