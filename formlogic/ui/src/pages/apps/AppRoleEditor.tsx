import { useState, useEffect, useRef } from 'react';
import { useParams, useNavigate } from 'react-router-dom';
import { useReturnTo, type ReturnToState } from '../../hooks/useReturnTo';
import { Plus, Trash2, Shield, X, Pencil, Check, ChevronDown, Search, Lock, Save } from 'lucide-react';
import { useAuthStore } from '../../stores/authStore';
import { ReviewerPermissions } from '../../components/apps/ReviewerPermissions';
import type { Overview } from '../../components/apps/workspaceModel';
import { useAppStore } from '../../stores/appStore';
import { useResourcePaths } from '../../components/admin/AdminActingContext';
import { Header } from '../../components/layout/Header';
import { useAppNavigationGuard } from '../../components/layout/useAppSectionSidebar';
import { useLinkGuard } from '../../hooks/useLinkGuard';
import { PageBody } from '../../components/layout/PageBody';
import { Button } from '../../components/ui/Button';
import { Input } from '../../components/ui/Input';
import { ConfirmDialog } from '../../components/ui/ConfirmDialog';
import { LoadFailure } from '../../components/ui/LoadFailure';
import { PermissionMatrix } from '../../components/ui/PermissionMatrix';
import { cn } from '../../lib/utils';
import { api } from '../../lib/api';
import { deferEffect } from '../../lib/deferredEffect';
import { toast } from '../../stores/toastStore';
import type { AppRole, AppForm, PermissionAction } from '../../types/app';
import { useViewerOwnsApp } from '../../hooks/useViewerOwnsApp';

export function AppRoleEditor() {
  const { appId } = useParams<{ appId: string }>();
  return <AppRoleEditorContent key={appId} />;
}

function AppRoleEditorContent() {
  const { appId } = useParams<{ appId: string }>();
  const navigate = useNavigate();
  const paths = useResourcePaths();
  // Origin-relative Back: opened from the App Studio this returns to its step.
  const backTo = useReturnTo(paths.appSub(`${appId}`, 'settings?tab=access'));
  const { fetchRoles, createRole, deleteRole, updateRole, fetchAppForms, getApp } = useAppStore();
  const [roles, setRoles] = useState<AppRole[]>([]);
  const [loadFailed, setLoadFailed] = useState(false);
  const [roleListOpen, setRoleListOpen] = useState(false);
  const [roleSearch, setRoleSearch] = useState('');
  const roleToggle = useRef<HTMLButtonElement>(null);
  const roleSearchInput = useRef<HTMLInputElement>(null);
  const [selectedRoleId, setSelectedRoleId] = useState<string | null>(null);
  const [editingRoleId, setEditingRoleId] = useState<string | null>(null);
  const [editRoleName, setEditRoleName] = useState('');
  const [appForms, setAppForms] = useState<AppForm[]>([]);
  const [permissions, setPermissions] = useState<Array<{ formId: string | null; permission: PermissionAction }>>([]);
  /** True only after a SUCCESSFUL read — gates rendering and saving the matrix. */
  const [permsLoaded, setPermsLoaded] = useState(false);
  const [permsError, setPermsError] = useState<string | null>(null);
  const [permsReloadToken, setPermsReloadToken] = useState(0);
  const [newRoleName, setNewRoleName] = useState('');
  const [saving, setSaving] = useState(false);
  const [saveSuccess, setSaveSuccess] = useState(false);
  const [roleError, setRoleError] = useState<string | null>(null);
  const [rolesLoading, setRolesLoading] = useState(true);
  const [deleteRoleId, setDeleteRoleId] = useState<string | null>(null);
  const [dirty, setDirty] = useState(false);
  const [pendingRoleId, setPendingRoleId] = useState<string | null>(null);
  const [pendingCreateRole, setPendingCreateRole] = useState<string | null>(null);
  const [pendingNav, setPendingNav] = useState<{ to: string; state?: ReturnToState } | null>(null);
  const nextPermissionKey = `${appId ?? ''}/${selectedRoleId ?? ''}/${permsReloadToken}`;
  const [permissionKey, setPermissionKey] = useState(nextPermissionKey);
  if (permissionKey !== nextPermissionKey) {
    setPermissionKey(nextPermissionKey);
    setPermissions([]);
    setPermsLoaded(false);
    setPermsError(null);
    setDirty(false);
    setSaveSuccess(false);
  }

  const navGuarded = (to: string, state?: ReturnToState) => {
    if (dirty) setPendingNav({ to, state }); else navigate(to, { state });
  };
  useAppNavigationGuard(navGuarded);
  useLinkGuard(dirty, (to) => navGuarded(to));

  const loadData = async (isCancelled: () => boolean = () => false) => {
    if (!appId) return;
    setRolesLoading(true);
    try {
      const [r, f] = await Promise.all([fetchRoles(appId), fetchAppForms(appId)]);
      if (isCancelled()) return;
      // No forms read would leave every form's row out of the matrix below, as if it had none.
      setLoadFailed(!r || !f);
      if (!r || !f) return;
      setRoles(r);
      setAppForms(f);
      // Preserve an already-selected role if it still exists; otherwise select the first role.
      setSelectedRoleId((prev) => (prev && r.some((role) => role.id === prev) ? prev : (r[0]?.id ?? null)));
    } catch {
      if (!isCancelled()) setLoadFailed(true);
    } finally {
      if (!isCancelled()) setRolesLoading(false);
    }
  };

  useEffect(() => {
    let cancelled = false;
    const cancelStart = deferEffect(() => { void loadData(() => cancelled); });
    return () => { cancelled = true; cancelStart(); };
    // eslint-disable-next-line react-hooks/exhaustive-deps -- re-run only on appId change; loadData is recreated every render so including it would re-fetch on each render (fetch storm)
  }, [appId]);

  useEffect(() => {
    if (!appId || !selectedRoleId) return;
    let cancelled = false;
    // api.request NEVER throws — it returns { error } — so the error branch has to be
    // read here. Rendering an unread set as an empty matrix looked exactly like a
    // correctly-loaded empty role: ticking one box to enable Save then replaced the
    // role's ENTIRE real permission set with that single row, and every member holding
    // the role silently lost access.
    api.getAppRolePermissions(appId, selectedRoleId).then((result) => {
      if (cancelled) return;
      if (result.error) {
        setPermsError(typeof result.error === 'string' ? result.error : 'Could not read this role.');
        return;
      }
      setPermissions(((result.data?.permissions ?? []) as Array<{ formId: string | null; permission: PermissionAction }>).map((p) => ({
        formId: (p as Record<string, unknown>).formId as string | null,
        permission: (p as Record<string, unknown>).permission as PermissionAction,
      })));
      setPermsLoaded(true);
    }).catch(() => {
      if (!cancelled) setPermsError('Could not read this role.');
    });
    return () => { cancelled = true; };
  }, [appId, selectedRoleId, permsReloadToken]);

  const selectedRole = roles.find((r) => r.id === selectedRoleId);
  const matchingRoles = roles.length > 5 ? roles.filter(role => role.name.toLowerCase().includes(roleSearch.trim().toLowerCase())) : roles;
  const selectRole = (roleId: string) => {
    if (saving) return;
    if (dirty && roleId !== selectedRoleId) {
      setPendingRoleId(roleId);
      return;
    }
    setSelectedRoleId(roleId);
    setRoleListOpen(false);
    if (roleListOpen) {
      setRoleSearch('');
      roleToggle.current?.focus();
    }
  };
  // The immutable Owner role is identified by identity (system role named Owner),
  // not the display string alone — a custom role literally named "Owner" must
  // remain editable.
  const isOwnerRole = !!selectedRole?.isSystem && selectedRole?.name === 'Owner';
  // App-level permission grants are owner-only on the backend, so their toggles are locked for
  // anyone known not to be the owner. The owner is known from the apps list (canManage / ownerId),
  // or from the app itself when the list does not hold it: a draft or archived app is not listed
  // to a member, and taking a missing row as the owner's offered a delegated manager the toggles
  // and then a refusal, while taking it as someone else's locked an owner whose list was late or
  // had failed to load, and a platform admin acting for the owner (see useViewerOwnsApp).
  const app = appId ? getApp(appId) : undefined;
  const viewerOwns = useViewerOwnsApp(appId, app);
  const viewerIsNotOwner = viewerOwns === false;
  const user = useAuthStore(state => state.user);
  const mayEditResponses = viewerOwns === true && !!user?.id && !user.isDemo;
  const checkWorkspace = mayEditResponses && (!app || app.settings?.softnApp === true);
  const [reviewOwner, setReviewOwner] = useState<string>();
  const [reviewRevision, setReviewRevision] = useState(0);
  useEffect(() => {
    if (!checkWorkspace || !appId || !user?.id) return;
    let current = true;
    void api.workspace<Overview>(appId).then(({ data }) => {
      if (!current || !data?.enabled || !data.owner) return;
      const type = data.instances.find(item => item.id === appId)?.type;
      if (type && Object.values(data.recipes).some(recipe => recipe.requiresReviewer &&
          (recipe.source === type || recipe.destination === type))) setReviewOwner(user.id);
    }).catch(() => { /* Keep new permissions unavailable when the workspace cannot be checked. */ });
    return () => { current = false; };
  }, [appId, checkWorkspace, user?.id]);

  const startRenameRole = (role: AppRole) => {
    setEditingRoleId(role.id);
    setEditRoleName(role.name);
  };

  const saveRenameRole = async (roleId: string) => {
    if (!appId) return;
    const name = editRoleName.trim();
    const current = roles.find((r) => r.id === roleId)?.name ?? '';
    setEditingRoleId(null);
    if (!name || name === current) return;
    // Only apply the optimistic rename if the server accepted it.
    const ok = await updateRole(appId, roleId, { name });
    if (ok) {
      setRoles((prev) => prev.map((r) => (r.id === roleId ? { ...r, name } : r)));
    } else {
      void loadData();
    }
  };

  const handleSavePermissions = async () => {
    // Never POST over a set that was never read — that is the write which destroys grants.
    if (!appId || !selectedRoleId || !permsLoaded || saving || !dirty || isOwnerRole) return;
    setSaving(true);
    setSaveSuccess(false);
    setRoleError(null);
    try {
      const result = await api.setAppRolePermissions(appId, selectedRoleId, permissions);
      if (result.error) {
        toast.error('Save failed', result.error);
      } else {
        setSaveSuccess(true);
        setReviewRevision(previous => previous + 1);
        setDirty(false);
        setTimeout(() => setSaveSuccess(false), 2000);
      }
    } catch {
      toast.error('Save failed', 'Could not save permissions. Please try again.');
    }
    setSaving(false);
  };

  const performCreateRole = async (name: string) => {
    if (!appId || !name) return;
    const role = await createRole(appId, { name });
    if (role) {
      setRoles((prev) => [...prev, role]);
      setDirty(false);
      setSelectedRoleId(role.id);
      setNewRoleName('');
      setRoleSearch('');
      setRoleListOpen(false);
      if (roleListOpen) roleToggle.current?.focus();
    }
  };

  const handleCreateRole = async () => {
    const trimmed = newRoleName.trim();
    if (!appId || !trimmed || saving) return;
    // Creating a role SWITCHES the selection, which discards an unsaved matrix — confirm
    // with the same styled ConfirmDialog used for role switching.
    if (dirty) {
      setPendingCreateRole(trimmed);
      return;
    }
    await performCreateRole(trimmed);
  };

  const handleDeleteRole = async (roleId: string) => {
    if (!appId) return;
    setRoleError(null);
    // deleteRole resolves (never throws) and returns false on backend rejection,
    // so only remove the role from the UI when the delete actually succeeded.
    const ok = await deleteRole(appId, roleId);
    if (!ok) {
      setRoleError('Cannot delete this role. It may still have users assigned.');
      return;
    }
    setRoles((prev) => {
      const updated = prev.filter((r) => r.id !== roleId);
      if (selectedRoleId === roleId) setSelectedRoleId(updated[0]?.id ?? null);
      return updated;
    });
  };

  return (
    <div className="min-h-screen">
      <Header
        title="Roles & permissions"
        back={{ onClick: () => navGuarded(backTo.path, backTo.state), label: backTo.label ? `Back to ${backTo.label}` : 'Back to app settings' }}
      />
      {/* Left-aligned and as wide as the page: the roles at the left, the open role's
          permissions taking the rest. On a narrow screen one stands under the other. */}
      <PageBody className="@container/roles">

      {roleError && (
        <div role="alert" className="mb-4 flex items-center justify-between rounded-lg border border-red-100 bg-red-50 px-4 py-2 text-sm text-red-600 dark:border-red-500/20 dark:bg-red-500/10 dark:text-red-400">
          <span>{roleError}</span>
          <button onClick={() => setRoleError(null)} className="ml-2 inline-flex h-8 w-8 flex-none cursor-pointer items-center justify-center rounded-lg text-red-400 hover:text-red-600 max-sm:h-11 max-sm:w-11 dark:hover:text-red-300" aria-label="Dismiss error">
            <X className="h-4 w-4" />
          </button>
        </div>
      )}

      {loadFailed && !roles.length ? (
        <LoadFailure title="We couldn't load this app's roles" onRetry={() => { setLoadFailed(false); void loadData(); }} />
      ) : (
      <div className="grid grid-cols-1 items-start gap-4 @3xl/roles:grid-cols-[minmax(0,17rem)_minmax(0,1fr)] @6xl/roles:grid-cols-[minmax(0,20rem)_minmax(0,1fr)]">
        {/* Role list */}
        <div className="min-w-0 rounded-2xl border border-gray-200 bg-white p-3 shadow-sm dark:border-slate-700 dark:bg-slate-900">
          <h2 className="mb-3 hidden items-center justify-between px-1 text-sm font-semibold text-gray-900 dark:text-white @3xl/roles:flex">
            Roles <span className="text-xs font-medium text-slate-500 dark:text-slate-400">{roles.length}</span>
          </h2>
          <button type="button" ref={roleToggle} aria-controls="app-role-list" aria-expanded={roleListOpen || !roles.length}
            disabled={!roles.length} onClick={() => setRoleListOpen(!roleListOpen)}
            className="flex min-h-11 w-full items-center gap-3 rounded-lg px-1 text-left text-sm font-semibold text-slate-900 focus-visible:outline-2 focus-visible:outline-primary-500 dark:text-white @3xl/roles:hidden">
            <Shield className="size-5 shrink-0 text-primary-700 dark:text-primary-300" aria-hidden="true" />
            <span className="min-w-0 flex-1 [overflow-wrap:anywhere]">{selectedRole?.name ?? 'Roles'}</span>
            <span className="text-xs font-medium text-primary-700 dark:text-primary-300">{roleListOpen ? 'Hide roles' : 'Manage roles'}</span>
            <ChevronDown className={cn('size-4 shrink-0', roleListOpen && 'rotate-180')} aria-hidden="true" />
          </button>
          <div id="app-role-list" className={cn('mt-3 @3xl/roles:mt-0 @3xl/roles:block', !roleListOpen && roles.length > 0 && 'hidden')}>
          {roles.length > 5 && <div className="mb-2">
            <Input ref={roleSearchInput} type="search" value={roleSearch} placeholder="Search roles" aria-label="Search roles"
              className="min-h-11 py-2 text-sm max-sm:text-base" leftIcon={<Search className="size-4" aria-hidden="true" />}
              onChange={event => setRoleSearch(event.target.value)}
              onKeyDown={event => {
                if (event.key === 'Enter' && !event.nativeEvent.isComposing && matchingRoles.length === 1) {
                  event.preventDefault();
                  selectRole(matchingRoles[0].id);
                }
              }} />
          </div>}
          <div className="mb-3 max-h-[45dvh] space-y-1 overflow-y-auto overscroll-contain @3xl/roles:max-h-[55dvh]">
            {rolesLoading && roles.length === 0 ? (
              <p className="px-2 py-2 text-xs text-gray-500 dark:text-slate-400">Loading roles…</p>
            ) : matchingRoles.map((role) => (
              <div key={role.id} className={cn('flex min-h-11 items-center justify-between rounded-lg px-2 transition-colors',
                selectedRoleId === role.id ? 'bg-primary-50 dark:bg-primary-500/15 text-primary-800 dark:text-primary-200' : 'hover:bg-gray-50 dark:hover:bg-slate-800 text-gray-700 dark:text-slate-300'
              )}>
                {editingRoleId === role.id ? (
                  <input
                    autoFocus
                    value={editRoleName}
                    onChange={(e) => setEditRoleName(e.target.value)}
                    onKeyDown={(e) => {
                      if (e.nativeEvent.isComposing) return;
                      if (e.key === 'Enter') void saveRenameRole(role.id);
                      if (e.key === 'Escape') setEditingRoleId(null);
                    }}
                    onBlur={event => {
                      if (event.relatedTarget !== event.currentTarget.nextElementSibling) void saveRenameRole(role.id);
                    }}
                    aria-label="Role name"
                    className="flex-1 min-w-0 text-sm px-2 py-1 rounded-md border border-gray-300 dark:border-slate-600 bg-white dark:bg-slate-900 text-gray-900 dark:text-white focus:ring-2 focus:ring-primary-500 focus:outline-none"
                  />
                ) : (
                  <button
                    onClick={() => selectRole(role.id)}
                    disabled={saving}
                    // Selection was conveyed by background colour only, so a screen-reader
                    // user could not tell which role the matrix on the right belonged to.
                    aria-current={role.id === selectedRoleId ? 'true' : undefined}
                    className="flex min-h-11 min-w-0 flex-1 cursor-pointer items-center gap-2 rounded-md py-1 text-left text-sm focus-visible:outline-2 focus-visible:outline-primary-500"
                  >
                    {selectedRoleId === role.id ? <Check className="size-4 shrink-0" aria-hidden="true" /> : <Shield className="size-4 shrink-0" aria-hidden="true" />}
                    <span className="min-w-0 [overflow-wrap:anywhere]">{role.name}</span>
                    {role.isSystem && <span className="text-xs text-gray-500 dark:text-slate-400 flex-shrink-0">(system)</span>}
                  </button>
                )}
                {/* The row's actions at a size a pointer, and on a phone a finger, can hit: they
                    were 20px squares. */}
                {!role.isSystem && editingRoleId !== role.id && (
                  <button onClick={() => startRenameRole(role)} title="Rename role"
                    className="inline-flex h-8 w-8 flex-none cursor-pointer items-center justify-center rounded-lg text-gray-400 transition-colors hover:bg-primary-50 hover:text-primary-600 max-sm:h-11 max-sm:w-11 dark:hover:bg-primary-500/10 dark:hover:text-primary-400" aria-label="Rename role"><Pencil className="h-3.5 w-3.5" /></button>
                )}
                {!role.isSystem && editingRoleId === role.id && (
                  <button type="button" onMouseDown={event => event.preventDefault()} onClick={() => void saveRenameRole(role.id)} title="Save role name"
                    className="inline-flex h-8 w-8 flex-none cursor-pointer items-center justify-center rounded-lg text-green-600 transition-colors hover:bg-gray-100 max-sm:h-11 max-sm:w-11 dark:hover:bg-slate-700" aria-label="Save role name"><Check className="h-3.5 w-3.5" /></button>
                )}
                {!role.isSystem && (
                  <button onClick={() => setDeleteRoleId(role.id)} disabled={saving} title="Delete role"
                    className="inline-flex h-8 w-8 flex-none cursor-pointer items-center justify-center rounded-lg text-gray-400 transition-colors hover:bg-red-50 hover:text-red-600 max-sm:h-11 max-sm:w-11 dark:hover:bg-red-500/10 dark:hover:text-red-400" aria-label="Delete role"><Trash2 className="h-3.5 w-3.5" /></button>
                )}
              </div>
            ))}
            {!matchingRoles.length && !!roleSearch && <div className="px-2 text-sm text-slate-600 dark:text-slate-400">
              <p role="status">No matching roles</p>
              <button type="button" className="min-h-11 font-medium text-primary-700 hover:underline dark:text-primary-300"
                onClick={() => { setRoleSearch(''); roleSearchInput.current?.focus(); }}>Clear search</button>
            </div>}
          </div>
          <div className="flex gap-2 border-t border-slate-200 pt-3 dark:border-slate-700">
            <input type="text" value={newRoleName} onChange={(e) => setNewRoleName(e.target.value)} placeholder="New role" aria-label="New role name"
              onKeyDown={(e) => { if (e.key === 'Enter' && !e.nativeEvent.isComposing && newRoleName.trim()) handleCreateRole(); }}
              className="min-w-0 flex-1 rounded-lg border border-gray-300 bg-white px-2.5 py-1.5 text-sm text-gray-900 transition-all duration-200 focus:border-transparent focus:ring-2 focus:ring-primary-500 max-sm:min-h-11 max-sm:text-base dark:border-slate-600 dark:bg-slate-800 dark:text-white" />
            <Button type="button" size="sm" onClick={handleCreateRole} disabled={!newRoleName.trim() || saving} aria-label="Add role" leftIcon={<Plus className="size-4" />}>Add</Button>
          </div>
          </div>
        </div>

        {/* Permission matrix */}
        <div className="min-w-0 rounded-2xl border border-gray-200 bg-white p-4 shadow-sm dark:border-slate-700 dark:bg-slate-900">
          {selectedRole ? (
            <>
              <div className={cn('mb-3 flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 bg-white pb-3 dark:border-slate-700 dark:bg-slate-900',
                dirty && 'sticky top-[calc(var(--fl-workspace-header-h,4rem)+var(--fl-nav-top,0px)+var(--fl-system-top,0px)+var(--fl-demo-banner-h,0px))] z-10 pt-2')}>
                <div className="min-w-0 flex-1 basis-40">
                  <h2 className="text-base font-semibold text-gray-900 [overflow-wrap:anywhere] dark:text-white">Permissions for "{selectedRole.name}"</h2>
                  {dirty && <p className="mt-1 text-xs text-amber-700 dark:text-amber-300" role="status">Unsaved changes</p>}
                </div>
                {isOwnerRole ? <span className="inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-600 dark:bg-slate-800 dark:text-slate-300"><Lock className="size-3" />Read only</span> :
                <Button size="sm" onClick={handleSavePermissions} disabled={saving || !dirty || !permsLoaded} leftIcon={<Save className="size-4" />}>
                  {saving ? 'Saving...' : saveSuccess && !dirty ? 'Saved!' : 'Save permissions'}
                </Button>}
              </div>
              {isOwnerRole ? (
                <p className="text-sm text-gray-500 dark:text-slate-400">The Owner role has all permissions and cannot be modified.</p>
              ) : permsError ? (
                /* Nothing is shown or editable until the real set loads — saving over an
                   unknown set would revoke every grant the role actually holds. */
                <div className="flex flex-col items-start gap-2 py-2">
                  <p className="text-sm font-medium text-gray-900 dark:text-white">Couldn't read this role's permissions</p>
                  <p className="max-w-2xl text-sm text-gray-500 dark:text-slate-400">{permsError}</p>
                  <Button variant="outline" size="sm" className="mt-2" onClick={() => setPermsReloadToken((t) => t + 1)}>
                    Try again
                  </Button>
                </div>
              ) : !permsLoaded ? (
                <div className="flex items-center gap-3 py-4 text-sm text-gray-500 dark:text-slate-400">
                  <div className="h-5 w-5 animate-spin rounded-full border-b-2 border-primary-600" role="status" aria-label="Loading permissions" />
                  Loading permissions…
                </div>
              ) : (
                <div className="space-y-6">
                  {mayEditResponses && <ReviewerPermissions key={permissionKey + '/' + reviewRevision}
                    permissions={permissions} roleName={selectedRole.name} disabled={saving}
                    allowNew={checkWorkspace && reviewOwner === user.id}
                    onChange={p => { setPermissions(p); setDirty(true); }}/>}
                  <PermissionMatrix
                    disabled={saving}
                    permissions={permissions}
                    forms={appForms.map((f) => ({ formId: f.formId, displayName: f.displayName }))}
                    onChange={(p) => { setPermissions(p); setDirty(true); }}
                    appLevelDisabled={viewerIsNotOwner}
                  />
                </div>
              )}
            </>
          ) : rolesLoading ? (
            <div className="flex items-center gap-3 py-4 text-sm text-gray-500 dark:text-slate-400">
              <div className="h-5 w-5 animate-spin rounded-full border-b-2 border-primary-600 dark:border-primary-400" role="status" aria-label="Loading roles" />
              Loading roles…
            </div>
          ) : (
            <p className="text-sm text-gray-500 dark:text-slate-400">Select a role to edit permissions</p>
          )}
        </div>
      </div>
      )}
      </PageBody>

      <ConfirmDialog
        isOpen={pendingCreateRole !== null}
        onClose={() => setPendingCreateRole(null)}
        onConfirm={() => { const name = pendingCreateRole; setPendingCreateRole(null); if (name) void performCreateRole(name); }}
        title="Discard unsaved changes?"
        message="You have unsaved permission changes for this role. Create the new role and discard them?"
        confirmLabel="Discard & create"
        variant="danger"
      />

      <ConfirmDialog
        isOpen={deleteRoleId !== null}
        onClose={() => setDeleteRoleId(null)}
        onConfirm={() => { if (deleteRoleId) { handleDeleteRole(deleteRoleId); setDeleteRoleId(null); } }}
        title="Delete role"
        message={`Are you sure you want to delete the role "${roles.find((r) => r.id === deleteRoleId)?.name}"? Users with this role will need to be reassigned.`}
        confirmLabel="Delete role"
        variant="danger"
      />
      <ConfirmDialog
        isOpen={pendingRoleId !== null}
        onClose={() => setPendingRoleId(null)}
        onConfirm={() => { if (pendingRoleId) { setSelectedRoleId(pendingRoleId); setDirty(false); setRoleListOpen(false); } setPendingRoleId(null); }}
        title="Discard unsaved changes?"
        message="You have unsaved permission changes for this role. Switch roles and discard them?"
        confirmLabel="Discard changes"
        variant="danger"
      />
      <ConfirmDialog
        isOpen={pendingNav !== null}
        onClose={() => setPendingNav(null)}
        onConfirm={() => { const target = pendingNav; setPendingNav(null); setDirty(false); if (target) navigate(target.to, { state: target.state }); }}
        title="Discard unsaved changes?"
        message="You have unsaved permission changes. If you leave now, they'll be lost."
        confirmLabel="Discard changes"
        variant="danger"
      />
    </div>
  );
}
