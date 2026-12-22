import { useState, useEffect, useRef, type ReactNode } from 'react';
import { useLocation, useParams, useNavigate } from 'react-router-dom';
import { useReturnTo } from '../../hooks/useReturnTo';
import { useCurrentTime } from '../../hooks/useCurrentTime';
import { UserPlus, Trash2, Pencil, Users, Check, Copy, Mail, Search } from 'lucide-react';
import { useAppUserStore } from '../../stores/appUserStore';
import { useAppStore } from '../../stores/appStore';
import { useViewerOwnsApp } from '../../hooks/useViewerOwnsApp';
import { useResourcePaths } from '../../components/admin/AdminActingContext';
import { toast } from '../../stores/toastStore';
import { api } from '../../lib/api';
import { Header } from '../../components/layout/Header';
import { PageBody } from '../../components/layout/PageBody';
import { SectionNav } from '../../components/ui/SectionNav';
import { Button } from '../../components/ui/Button';
import { Input } from '../../components/ui/Input';
import { ConfirmDialog } from '../../components/ui/ConfirmDialog';
import { LoadFailure } from '../../components/ui/LoadFailure';
import { Modal } from '../../components/ui/Modal';
import { DataTable, type Column } from '../../components/ui/DataTable';
import { cn, statusBadgeVariant, formatStatusLabel, formatDate, parseServerDate, copyToClipboard } from '../../lib/utils';
import { Badge } from '../../components/ui/Badge';
import { OWNER_ONLY_MEMBER_REASON as OWNER_ONLY_REASON, roleGrantsOwnerGuarded, type AppUser, type AppInvitation, type AppRole, type AppUserGroup } from '../../types/app';

// User groups have full CRUD but group membership is not yet consumed by permission
// resolution, so the tab is hidden until group-based authorization ships (flip to
// re-enable). Keeps the UI honest without dropping the built-out group code.
const GROUPS_ENABLED = false;

// A pending member can have three actions. Give the buttons their own line
// below the card instead of letting them overlap the name or email.
const ACCESS_TABLE = cn(
  '[&_dl+div]:static [&_dl>div:first-child]:pr-0 [&_dl>div:first-child_dt]:sr-only [&_dl>div:first-child_dd]:font-semibold',
  '[&_dl+div:has(button)]:mt-2 [&_dl+div:has(button)]:border-t [&_dl+div:has(button)]:border-slate-200 dark:[&_dl+div:has(button)]:border-slate-800 [&_dl+div:has(button)]:pt-1',
  '[&_dl+div_button]:min-h-11 [&_dl+div_button]:w-auto [&_dl+div_button]:gap-1.5 [&_dl+div_button]:px-2 [&_dl+div_button]:text-xs [&_dl+div_button]:font-medium',
  '[&_thead_th:last-child]:w-40 [&_tbody_td]:whitespace-normal [&_tbody_td]:[overflow-wrap:anywhere] [&_tbody_td]:py-2 [&_table]:bg-white dark:[&_table]:bg-slate-900/60',
  '[&_button:focus-visible]:outline-2 [&_button:focus-visible]:outline-primary-500 [&_table_button>span[data-card-label]]:hidden',
);

function AccessDirectory<T extends AppUser | AppInvitation>({ entries, columns, actions, loading, invitations = false }: {
  entries: T[];
  columns: Column<T>[];
  actions: (entry: T) => ReactNode;
  loading: boolean;
  invitations?: boolean;
}) {
  const [query, setQuery] = useState('');
  const [status, setStatus] = useState('');
  const search = useRef<HTMLInputElement>(null);
  const statuses = invitations ? ['pending', 'accepted', 'expired', 'revoked'] : ['active', 'pending', 'suspended'];
  const term = query.trim().toLowerCase();
  const matches = entries.filter(entry => {
    if (status && entry.status !== status) return false;
    return !term || ['name' in entry ? entry.name : '', entry.email, entry.roleName, entry.status, 'expiresAt' in entry ? entry.expiresAt : '']
      .some(value => value?.toLowerCase().includes(term));
  });
  const filtered = !!(term || status);
  const noun = invitations ? 'invitations' : 'users';

  return <section aria-label={invitations ? 'App invitations' : 'App users'} className="mt-4">
    <div className="grid items-center gap-2 @sm/access:grid-cols-[minmax(0,1fr)_auto]">
      <Input type="search" ref={search} aria-label={`Search ${noun}`} value={query} onChange={event => setQuery(event.target.value)}
        leftIcon={<Search className="size-4" aria-hidden="true" />} placeholder={invitations ? 'Search by email or role' : 'Search by name, email or role'}
        className="min-h-11 py-2 text-sm max-sm:text-base" />
      <select aria-label={invitations ? 'Invitation status' : 'Member status'} value={status} onChange={event => setStatus(event.target.value)}
        className="min-h-11 w-full rounded-lg border border-slate-300 bg-white px-3 text-sm text-slate-800 focus-visible:outline-2 focus-visible:outline-primary-500 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200">
        <option value="">All statuses</option>
        {statuses.map(value => <option key={value} value={value}>{formatStatusLabel(value)} ({entries.filter(item => item.status === value).length})</option>)}
      </select>
    </div>
    {filtered && <div className="mt-1 flex items-center justify-between gap-2 text-xs text-slate-600 dark:text-slate-400">
      <span role="status">{matches.length} of {entries.length} {noun}</span>
      <button type="button" onClick={() => { setStatus(''); setQuery(''); search.current?.focus(); }}
        className="min-h-11 rounded px-1 font-semibold text-primary-700 hover:underline focus-visible:outline-2 focus-visible:outline-primary-500 dark:text-primary-300">Clear filters</button>
    </div>}
    <DataTable
      className={cn(ACCESS_TABLE, !invitations && '[&_dl>div:nth-child(2)]:col-span-2 [&_dl>div:nth-child(2)_dt]:sr-only [&_dl>div:nth-child(2)_dd]:text-xs [&_dl>div:nth-child(2)_dd]:text-slate-600 dark:[&_dl>div:nth-child(2)_dd]:text-slate-400', !filtered && 'mt-3')}
      data={matches as unknown as Record<string, unknown>[]}
      columns={columns as unknown as Column<Record<string, unknown>>[]}
      actions={entry => actions(entry as unknown as T)}
      cardBreakpoint={770}
      isLoading={loading}
      emptyMessage={filtered ? `No matching ${noun}` : invitations ? 'No invitations yet — invite a user to get started.' : 'No users yet.'}
    />
  </section>;
}

export function AppUserManager() {
  const { appId } = useParams<{ appId: string }>();
  const navigate = useNavigate();
  const location = useLocation();
  // The open section is the address's #hash: Users (none), #invitations, #groups.
  const section = location.hash === '#invitations' ? 'invitations' : GROUPS_ENABLED && location.hash === '#groups' ? 'groups' : 'users';
  const paths = useResourcePaths();
  // Origin-relative Back: opened from the App Studio this returns to its step.
  const backTo = useReturnTo(paths.appSub(`${appId}`, 'settings?tab=access'));
  const [loadedAppId, setLoadedAppId] = useState<string | null>(null);
  const loading = !!appId && loadedAppId !== appId;
  const [failed, setFailed] = useState({ users: false, invitations: false, roles: false });
  const [reloadToken, setReloadToken] = useState(0);
  const { users, invitations, groups, fetchUsers, fetchInvitations, fetchGroups, inviteUser, revokeInvitation, removeUser, updateUser, createGroup, deleteGroup, addGroupMember, removeGroupMember } = useAppUserStore();
  const { fetchRoles, getApp } = useAppStore();
  // Only the Owner may re-role, suspend or remove a member whose role grants an app-level
  // permission, or give a member such a role; the server refuses anyone else, so those controls are
  // disabled, with the reason, for anyone else. The owner is known from the apps list (canManage /
  // ownerId), or from the app itself when the list does not hold it; a platform admin acting for
  // the owner is the owner here. Nothing is locked until it is known that the viewer is not the
  // owner (see useViewerOwnsApp), so a list that is late or failed to load does not tell an owner
  // "Owner only" about their own app.
  const app = appId ? getApp(appId) : undefined;
  const viewerIsNotOwner = useViewerOwnsApp(appId, app) === false;
  const [roles, setRoles] = useState<AppRole[]>([]);
  // A role offered for assignment has no member row to ask, so it is judged here, by the same
  // rule as the server's (roleGrantsOwnerGuarded); a member's own role is the server's flag.
  const ownerOnlyRole = (role: AppRole) => viewerIsNotOwner && roleGrantsOwnerGuarded(role);
  const ownerOnlyMember = (member: AppUser) => viewerIsNotOwner && member.holdsAppLevelRole === true;
  const [showInviteModal, setShowInviteModal] = useState(false);
  const [inviteEmail, setInviteEmail] = useState('');
  const [inviteRoleId, setInviteRoleId] = useState('');
  const [newGroupName, setNewGroupName] = useState('');
  const [creatingGroup, setCreatingGroup] = useState(false);
  const [inviteLoading, setInviteLoading] = useState(false);
  const [inviteError, setInviteError] = useState<string | null>(null);
  const [inviteLink, setInviteLink] = useState<string | null>(null);
  const [linkCopied, setLinkCopied] = useState(false);
  const [confirmAction, setConfirmAction] = useState<{ type: 'removeUser' | 'deleteGroup' | 'revokeInvitation'; id: string; label: string } | null>(null);
  const [confirmLoading, setConfirmLoading] = useState(false);
  const [editingUser, setEditingUser] = useState<AppUser | null>(null);
  const [editRoleId, setEditRoleId] = useState('');
  const [editStatus, setEditStatus] = useState<'active' | 'suspended'>('active');
  const [editSaving, setEditSaving] = useState(false);

  const openEditUser = (user: AppUser) => {
    setEditingUser(user);
    setEditRoleId(user.roleId);
    setEditStatus(user.status === 'suspended' ? 'suspended' : 'active');
  };

  const handleSaveUser = async () => {
    if (!appId || !editingUser) return;
    setEditSaving(true);
    const ok = await updateUser(appId, editingUser.id, { roleId: editRoleId, status: editStatus });
    setEditSaving(false);
    if (ok) {
      toast.success('Member updated', 'Role and status saved.');
      setEditingUser(null);
    }
  };

  // Group membership management
  const [managingGroup, setManagingGroup] = useState<AppUserGroup | null>(null);
  const [groupMemberIds, setGroupMemberIds] = useState<Set<string>>(new Set());
  const [membersLoading, setMembersLoading] = useState(false);

  const openManageMembers = async (group: AppUserGroup) => {
    setManagingGroup(group);
    setMembersLoading(true);
    setGroupMemberIds(new Set());
    if (appId) {
      const result = await api.getAppGroupMembers(appId, group.id);
      if (result.data?.members) {
        setGroupMemberIds(new Set(result.data.members.map((m) => m.appUserId)));
      } else if (result.error) {
        toast.error('Failed to load members', typeof result.error === 'string' ? result.error : 'Please try again.');
      }
    }
    setMembersLoading(false);
  };

  const toggleMember = async (appUserId: string, inGroup: boolean) => {
    if (!appId || !managingGroup) return;
    // Optimistic update
    setGroupMemberIds((prev) => {
      const next = new Set(prev);
      if (inGroup) next.delete(appUserId); else next.add(appUserId);
      return next;
    });
    const ok = inGroup
      ? await removeGroupMember(appId, managingGroup.id, appUserId)
      : await addGroupMember(appId, managingGroup.id, appUserId);
    if (!ok) {
      // Roll back on failure
      setGroupMemberIds((prev) => {
        const next = new Set(prev);
        if (inGroup) next.add(appUserId); else next.delete(appUserId);
        return next;
      });
      toast.error('Update failed', 'Could not update group membership. Please try again.');
    } else {
      fetchGroups(appId).catch(() => {});
    }
  };

  useEffect(() => {
    if (!appId) return;
    let cancelled = false;
    // Groups are behind GROUPS_ENABLED (permanently false today): fetching them cost a
    // request per visit, and a failure of that dead endpoint told the owner their member
    // and invitation data had failed to load when both were fine.
    Promise.allSettled([
      fetchUsers(appId),
      fetchInvitations(appId),
      fetchRoles(appId),
      ...(GROUPS_ENABLED ? [fetchGroups(appId)] : []),
    ]).then(([usersRead, invitationsRead, rolesRead]) => {
      if (cancelled) return;
      const read = rolesRead.status === 'fulfilled' ? rolesRead.value : null;
      if (read) setRoles(read);
      // Said where the list would be: an empty one reads as "nobody has access".
      setFailed({ users: usersRead.status === 'rejected', invitations: invitationsRead.status === 'rejected', roles: !read });
    }).finally(() => { if (!cancelled) setLoadedAppId(appId); });
    return () => { cancelled = true; };
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [appId, reloadToken]);

  const appUsers = users[appId!] || [];
  const now = useCurrentTime();
  // Use the same effective status for sorting, filters and badges. Keep the
  // server's pending flag for the existing revoke action.
  const appInvitations = (invitations[appId!] || []).map(invitation => ({
    ...invitation,
    canRevoke: invitation.status === 'pending',
    status: invitation.status === 'pending' && parseServerDate(invitation.expiresAt).getTime() <= now
      ? 'expired' as const : invitation.status,
  }));
  const appGroups = groups[appId!] || [];

  // What of the open section could not be read. Rows held from an earlier visit still show.
  const unread = loading ? '' : section === 'invitations'
    ? (failed.invitations ? "We couldn't load this app's invitations" : '')
    : failed.users ? "We couldn't load this app's members"
      : failed.roles && !roles.length ? "We couldn't load this app's roles, so nobody can be invited or given another role yet" : '';
  const nothingRead = section === 'invitations' ? failed.invitations && !appInvitations.length : failed.users && !appUsers.length;

  const userColumns: Column<AppUser>[] = [
    { key: 'name', label: 'Name', sortable: true, render: user => <span className="font-semibold">{user.name || 'Unnamed user'}</span> },
    { key: 'email', label: 'Email', sortable: true },
    { key: 'roleName', label: 'Role', sortable: true },
    { key: 'status', label: 'Status', className: 'w-32', sortable: true, render: (u) => (
      <Badge variant={statusBadgeVariant(u.status)} className="rounded-full">{formatStatusLabel(u.status)}</Badge>
    )},
  ];

  const closeInviteModal = () => {
    setShowInviteModal(false);
    setInviteError(null);
    setInviteLink(null);
    setLinkCopied(false);
    setInviteEmail('');
    setInviteRoleId('');
  };

  const handleApprove = async (user: AppUser) => {
    if (!appId) return;
    const ok = await updateUser(appId, user.id, { status: 'active' });
    if (ok) toast.success('Member approved', `${user.name || user.email} is now active.`);
  };

  const handleInvite = async () => {
    if (!appId || !inviteEmail || !inviteRoleId || inviteLoading) return;
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(inviteEmail.trim())) {
      setInviteError('Please enter a valid email address.');
      return;
    }
    setInviteLoading(true);
    setInviteError(null);
    const invitation = await inviteUser(appId, inviteEmail.trim(), inviteRoleId);
    setInviteLoading(false);
    if (invitation) {
      // Surface the one-time token as a shareable accept link so the invitee can
      // be onboarded even when no email service is configured. (If the backend
      // also emails it, the link is still a convenient fallback to copy.)
      if (invitation.token) {
        setInviteLink(`${window.location.origin}/accept-invite?token=${invitation.token}`);
      } else {
        closeInviteModal();
        toast.success('Invitation sent', 'An invite email has been sent to the user.');
      }
    } else {
      // The store has shown the server's reason; guessing one here (the email) could contradict it,
      // e.g. for a role only the owner may give.
      setInviteError('The invitation was not sent.');
    }
  };

  const copyInviteLink = async () => {
    if (!inviteLink) return;
    // Secure-context-safe copy (this deployment is plain HTTP).
    if (await copyToClipboard(inviteLink)) {
      setLinkCopied(true);
      setTimeout(() => setLinkCopied(false), 2000);
    } else {
      toast.error('Copy failed', 'Select and copy the link manually.');
    }
  };

  const handleCreateGroup = async () => {
    if (!appId || !newGroupName.trim() || creatingGroup) return;
    setCreatingGroup(true);
    try {
      await createGroup(appId, { name: newGroupName.trim() });
      setNewGroupName('');
    } finally {
      setCreatingGroup(false);
    }
  };

  return (
    <div className="min-h-screen">
      <Header
        title="Users & access"
        back={{ onClick: () => navigate(backTo.path, { state: backTo.state }), label: backTo.label ? `Back to ${backTo.label}` : 'Back to app settings' }}
        actions={
          <>
            <Button size="sm" aria-label="Invite user" onClick={() => setShowInviteModal(true)} leftIcon={<UserPlus className="h-4 w-4" />}><span className="hidden @xl/header:inline">Invite user</span></Button>
          </>
        }
      />
      {/* Left-aligned and as wide as the page. The page's sections are links in a row, each at
          its own address (#invitations), so a link lands on it; the count stands beside the name.
          The way back this page was opened with (useReturnTo) travels with the link. */}
      <PageBody className="@container/access">
        <SectionNav
          className="max-sm:[&_nav]:w-full max-sm:[&_nav>a]:flex-1 max-sm:[&_nav>a]:justify-center"
          label="User management sections"
          current={section}
          items={[
            { value: 'users', label: 'Users', icon: Users, mark: failed.users && !appUsers.length ? undefined : appUsers.length, to: { search: location.search, hash: '' }, replace: true, state: location.state },
            { value: 'invitations', label: 'Invitations', icon: Mail, mark: failed.invitations && !appInvitations.length ? undefined : appInvitations.length, to: { search: location.search, hash: '#invitations' }, replace: true, state: location.state },
            ...(GROUPS_ENABLED ? [{ value: 'groups', label: 'Groups', mark: appGroups.length, to: { search: location.search, hash: '#groups' }, replace: true, state: location.state }] : []),
          ]}
          end={app ? <p className="hidden max-w-full truncate py-2 text-sm font-semibold text-gray-900 @xl/access:block dark:text-white">{app.name}</p> : undefined}
        />

        {unread && (
          <LoadFailure compact={!nothingRead} className={nothingRead ? 'mt-4' : 'mb-3 mt-4'} title={unread}
            onRetry={() => { setLoadedAppId(null); setReloadToken((t) => t + 1); }} />
        )}

        {section === 'users' && (loading || !nothingRead) && (
          <AccessDirectory
            entries={appUsers}
            columns={userColumns}
            loading={loading}
            actions={(u) => {
              // The immutable Owner is the SYSTEM role named Owner — matching the display
              // name alone froze every member of a custom role someone happened to call
              // "Owner" (e.g. franchise operators), with no explanation.
              const ownerRole = roles.find((r) => r.id === u.roleId);
              const isOwner = !!ownerRole?.isSystem && ownerRole.name === 'Owner';
              const ownerOnly = ownerOnlyMember(u);
              return (
              <div role="group" aria-label={`Actions for ${u.name || u.email || 'member'}`} className="flex flex-wrap items-center justify-end gap-1">
                {u.status === 'pending' && (
                  <button type="button" onClick={() => handleApprove(u)} disabled={ownerOnly} title={ownerOnly ? OWNER_ONLY_REASON : 'Approve member'}
                    className="inline-flex h-8 w-8 max-sm:h-11 max-sm:w-11 items-center justify-center text-gray-500 dark:text-slate-400 hover:text-emerald-600 dark:hover:text-emerald-400 rounded-lg hover:bg-emerald-50 dark:hover:bg-emerald-500/10 transition-colors cursor-pointer disabled:cursor-not-allowed disabled:opacity-40 disabled:hover:bg-transparent disabled:hover:text-gray-400" aria-label={ownerOnly ? `Approve member. ${OWNER_ONLY_REASON}` : 'Approve member'}><Check className="h-4 w-4" /><span data-card-label>Approve</span></button>
                )}
                {ownerOnly && <span className="text-xs text-gray-600 dark:text-slate-400" title={OWNER_ONLY_REASON}>Owner only</span>}
                {!isOwner && (
                  <button type="button" onClick={() => openEditUser(u)} disabled={ownerOnly} title={ownerOnly ? OWNER_ONLY_REASON : 'Edit member role and status'}
                    className="inline-flex h-8 w-8 max-sm:h-11 max-sm:w-11 items-center justify-center text-gray-500 dark:text-slate-400 hover:text-primary-600 dark:hover:text-primary-400 rounded-lg hover:bg-primary-50 dark:hover:bg-primary-500/10 transition-colors cursor-pointer disabled:cursor-not-allowed disabled:opacity-40 disabled:hover:bg-transparent disabled:hover:text-gray-400" aria-label={ownerOnly ? `Edit member role and status. ${OWNER_ONLY_REASON}` : 'Edit member role and status'}><Pencil className="h-4 w-4" /><span data-card-label>Edit</span></button>
                )}
                {!isOwner && (
                  <button type="button" onClick={() => setConfirmAction({ type: 'removeUser', id: u.id, label: String(u.name || u.email) })} disabled={ownerOnly} title={ownerOnly ? OWNER_ONLY_REASON : 'Remove user'}
                    className="inline-flex h-8 w-8 max-sm:h-11 max-sm:w-11 items-center justify-center text-gray-500 dark:text-slate-400 hover:text-red-600 dark:hover:text-red-400 rounded-lg hover:bg-red-50 dark:hover:bg-red-500/10 transition-colors cursor-pointer disabled:cursor-not-allowed disabled:opacity-40 disabled:hover:bg-transparent disabled:hover:text-gray-400" aria-label={ownerOnly ? `Remove user. ${OWNER_ONLY_REASON}` : 'Remove user'}><Trash2 className="h-4 w-4" /><span data-card-label>Remove</span></button>
                )}
              </div>
              );
            }}
          />
        )}

        {section === 'invitations' && (loading || !nothingRead) && (
          <AccessDirectory
            entries={appInvitations}
            invitations
            columns={[
              { key: 'email', label: 'Email', sortable: true },
              { key: 'roleName', label: 'Role', sortable: true },
              { key: 'status', label: 'Status', sortable: true, render: inv => (
                <Badge variant={inv.status === 'expired' ? 'error' : statusBadgeVariant(inv.status)} size="sm">{formatStatusLabel(inv.status)}</Badge>
              ) },
              // Zone-less server timestamps are UTC; `new Date()` reads them as LOCAL,
              // shifting the shown expiry by the viewer's offset (a whole day near midnight).
              { key: 'expiresAt', label: 'Expires', sortable: true, render: inv => formatDate(inv.expiresAt) },
            ]}
            loading={loading}
            actions={(inv) => (
              inv.canRevoke ? (
                <button type="button" onClick={() => setConfirmAction({ type: 'revokeInvitation', id: inv.id, label: inv.email })} className="inline-flex min-h-9 w-auto items-center justify-center gap-2 rounded-lg px-2 text-xs font-medium text-red-700 hover:bg-red-50 dark:text-red-300 dark:hover:bg-red-500/10" aria-label="Revoke invitation" title={`Revoke invitation for ${inv.email}`}><Trash2 className="size-4" /> Revoke</button>
              ) : null
            )}
          />
        )}

        {GROUPS_ENABLED && section === 'groups' && <div className="mt-4">
          <div className="flex gap-2 mb-4">
            <input type="text" value={newGroupName} onChange={(e) => setNewGroupName(e.target.value)} placeholder="New group name"
              className="flex-1 max-w-xs px-3.5 py-2.5 border border-gray-300 dark:border-slate-600 rounded-xl bg-white dark:bg-slate-800 text-gray-900 dark:text-white text-sm transition-all duration-200 focus:ring-2 focus:ring-primary-500 focus:border-transparent" />
            <Button size="sm" onClick={handleCreateGroup} isLoading={creatingGroup} disabled={!newGroupName.trim() || creatingGroup}>Create group</Button>
          </div>
          <DataTable
            data={appGroups as unknown as Record<string, unknown>[]}
            columns={[
              { key: 'name', label: 'Name', sortable: true },
              { key: 'description', label: 'Description' },
              { key: 'memberCount', label: 'Members', sortable: true },
            ] as Column<Record<string, unknown>>[]}
            isLoading={loading}
            emptyMessage="No groups yet — create one above to organize members."
            actions={(group) => (
              <div className="flex items-center justify-end gap-1">
                <button onClick={() => openManageMembers(group as unknown as AppUserGroup)}
                  className="p-1.5 text-gray-400 hover:text-primary-600 dark:hover:text-primary-400 rounded-lg hover:bg-primary-50 dark:hover:bg-primary-500/10 transition-colors cursor-pointer" aria-label="Manage group members"><Users className="h-4 w-4" /></button>
                <button onClick={() => setConfirmAction({ type: 'deleteGroup', id: String(group.id), label: String((group as Record<string, unknown>).name || 'this group') })}
                  className="p-1.5 text-gray-400 hover:text-red-600 dark:hover:text-red-400 rounded-lg hover:bg-red-50 dark:hover:bg-red-500/10 transition-colors cursor-pointer" aria-label="Delete group"><Trash2 className="h-4 w-4" /></button>
              </div>
            )}
          />
        </div>}
      </PageBody>

      <Modal isOpen={showInviteModal} onClose={() => { if (!inviteLoading) closeInviteModal(); }} title="Invite user" size="sm">
        {inviteLink ? (
          <div className="p-6 space-y-4">
            {/* The token is returned once, at creation. Closing without copying leaves the
                invitee with no way in and nothing on screen saying so — the recovery is to
                revoke and invite again, which nobody guesses. */}
            <div className="flex items-center gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-500/20 dark:bg-amber-500/10 dark:text-amber-300">
              <Check className="h-4 w-4 flex-shrink-0" />
              <span>Invitation created. <strong>This link is shown once</strong> — copy it before closing.</span>
            </div>
            <div>
              <label htmlFor="invite-link-input" className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Invite link</label>
              <div className="flex gap-2">
                <input id="invite-link-input" type="text" readOnly value={inviteLink} onFocus={(e) => e.target.select()} aria-label="Invite link"
                  className="flex-1 min-w-0 px-3 py-2.5 border border-gray-200/80 dark:border-slate-700/60 rounded-xl bg-gray-50 dark:bg-slate-800 text-gray-700 dark:text-slate-300 text-xs font-mono focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500" />
                <Button variant="outline" size="sm" onClick={copyInviteLink} leftIcon={linkCopied ? <Check className="h-4 w-4" /> : <Copy className="h-4 w-4" />}>
                  {linkCopied ? 'Copied' : 'Copy'}
                </Button>
              </div>
              <p className="mt-1 text-xs text-gray-500 dark:text-slate-400">
                The user must sign in (or sign up) with the invited email to accept. If the link is
                lost, revoke the invitation and send a new one.
              </p>
            </div>
            <div className="flex justify-end gap-2 pt-2">
              <Button variant="ghost" onClick={() => { setInviteLink(null); setLinkCopied(false); setInviteEmail(''); setInviteError(null); }}>Invite another</Button>
              <Button onClick={closeInviteModal}>Done</Button>
            </div>
          </div>
        ) : (
        <form noValidate onSubmit={event => { event.preventDefault(); void handleInvite(); }} className="space-y-4 p-4 sm:p-6">
          <p className="text-sm text-slate-600 dark:text-slate-400">Choose what this person can access in <strong className="font-semibold text-slate-900 dark:text-white">{app?.name || 'this app'}</strong>.</p>
          {inviteError && (
            <div role="alert" className="flex items-center gap-2 p-3 text-sm text-red-600 dark:text-red-400 bg-red-50 dark:bg-red-500/10 rounded-lg border border-red-200 dark:border-red-500/20">
              <span>{inviteError}</span>
            </div>
          )}
          <div>
            <label htmlFor="invite-user-email" className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Email</label>
            <input id="invite-user-email" autoFocus autoComplete="email" required disabled={inviteLoading} type="email" value={inviteEmail} onChange={(e) => { setInviteEmail(e.target.value); setInviteError(null); }} placeholder="user@example.com"
              className="w-full px-3.5 py-2.5 border border-gray-300 dark:border-slate-600 rounded-xl bg-white dark:bg-slate-800 text-gray-900 dark:text-white focus:ring-2 focus:ring-primary-500 focus:border-transparent transition-all duration-200" />
          </div>
          <div>
            <label htmlFor="invite-user-role" className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Role</label>
            <select id="invite-user-role" required disabled={inviteLoading} value={inviteRoleId} onChange={(e) => { setInviteRoleId(e.target.value); setInviteError(null); }}
              className="w-full px-3.5 py-2.5 border border-gray-300 dark:border-slate-600 rounded-xl bg-white dark:bg-slate-800 text-gray-900 dark:text-white focus:ring-2 focus:ring-primary-500 focus:border-transparent transition-all duration-200">
              <option value="">Select role...</option>
              {roles.filter((r) => !(r.isSystem && r.name === 'Owner')).map((r) => <option key={r.id} value={r.id} disabled={ownerOnlyRole(r)}>{ownerOnlyRole(r) ? `${r.name} (Owner only)` : r.name}</option>)}
            </select>
          </div>
          <div className="flex justify-end gap-2 pt-2">
            <Button type="button" variant="ghost" onClick={closeInviteModal} disabled={inviteLoading}>Cancel</Button>
            <Button type="submit" disabled={!inviteEmail.trim() || !inviteRoleId || inviteLoading} isLoading={inviteLoading}>Send invitation</Button>
          </div>
        </form>
        )}
      </Modal>

      <Modal isOpen={managingGroup !== null} onClose={() => setManagingGroup(null)} title={managingGroup ? `Members of "${managingGroup.name}"` : 'Members'} size="sm">
        <div className="p-6">
          {membersLoading ? (
            <p className="text-sm text-gray-500 dark:text-slate-400 py-4">Loading members…</p>
          ) : appUsers.length === 0 ? (
            <p className="text-sm text-gray-500 dark:text-slate-400 py-4">No members in this app yet. Invite users first.</p>
          ) : (
            <ul className="max-h-80 overflow-y-auto divide-y divide-gray-100 dark:divide-slate-800">
              {appUsers.map((u) => {
                const inGroup = groupMemberIds.has(u.id);
                return (
                  <li key={u.id} className="flex items-center justify-between gap-3 py-2.5">
                    <div className="min-w-0">
                      <p className="text-sm font-medium text-gray-900 dark:text-white truncate">{u.name || u.email}</p>
                      {u.name && <p className="text-xs text-gray-500 dark:text-slate-400 truncate">{u.email}</p>}
                    </div>
                    <label className="flex items-center gap-2 cursor-pointer flex-shrink-0">
                      <span className="text-xs text-gray-500 dark:text-slate-400">{inGroup ? 'Member' : 'Add'}</span>
                      <input
                        type="checkbox"
                        checked={inGroup}
                        onChange={() => toggleMember(u.id, inGroup)}
                        aria-label={`${inGroup ? 'Remove' : 'Add'} ${u.name || u.email} ${inGroup ? 'from' : 'to'} group`}
                        className="h-4 w-4 rounded border-gray-300 dark:border-slate-600 text-primary-600 accent-primary-600 focus:ring-primary-500 cursor-pointer"
                      />
                    </label>
                  </li>
                );
              })}
            </ul>
          )}
          <div className="flex justify-end pt-4">
            <Button variant="ghost" onClick={() => setManagingGroup(null)}>Done</Button>
          </div>
        </div>
      </Modal>

      <Modal isOpen={editingUser !== null} onClose={() => { if (!editSaving) setEditingUser(null); }} title="Edit member" size="sm">
        <div className="p-6 space-y-4">
          <div>
            <p className="text-sm font-medium text-gray-900 dark:text-white">{editingUser?.name || editingUser?.email}</p>
            {editingUser?.status === 'pending' && (
              <p className="mt-1 text-xs text-amber-600 dark:text-amber-400">This member is pending — set status to Active to approve them.</p>
            )}
          </div>
          <div>
            <label htmlFor="edit-member-role" className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Role</label>
            <select id="edit-member-role" value={editRoleId} onChange={(e) => setEditRoleId(e.target.value)}
              className="w-full px-3.5 py-2.5 border border-gray-300 dark:border-slate-600 rounded-xl bg-white dark:bg-slate-800 text-gray-900 dark:text-white focus:ring-2 focus:ring-primary-500 focus:border-transparent transition-all duration-200">
              {roles.filter((r) => !(r.isSystem && r.name === 'Owner')).map((r) => <option key={r.id} value={r.id} disabled={ownerOnlyRole(r)}>{ownerOnlyRole(r) ? `${r.name} (Owner only)` : r.name}</option>)}
            </select>
          </div>
          <div>
            <label htmlFor="edit-member-status" className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Status</label>
            <select id="edit-member-status" value={editStatus} onChange={(e) => setEditStatus(e.target.value as 'active' | 'suspended')}
              className="w-full px-3.5 py-2.5 border border-gray-300 dark:border-slate-600 rounded-xl bg-white dark:bg-slate-800 text-gray-900 dark:text-white focus:ring-2 focus:ring-primary-500 focus:border-transparent transition-all duration-200">
              <option value="active">Active</option>
              <option value="suspended">Suspended</option>
            </select>
          </div>
          <div className="flex justify-end gap-2 pt-2">
            <Button variant="ghost" onClick={() => setEditingUser(null)} disabled={editSaving}>Cancel</Button>
            <Button onClick={handleSaveUser} disabled={!editRoleId || editSaving} isLoading={editSaving}>
              {editingUser?.status === 'pending' && editStatus === 'active' ? 'Approve member' : 'Save'}
            </Button>
          </div>
        </div>
      </Modal>

      <ConfirmDialog
        isOpen={confirmAction !== null}
        onClose={() => { if (!confirmLoading) setConfirmAction(null); }}
        onConfirm={async () => {
          if (!confirmAction || !appId || confirmLoading) return;
          setConfirmLoading(true);
          try {
            // The store surfaces a specific error toast on failure, so don't add a
            // second generic one here.
            if (confirmAction.type === 'removeUser') {
              await removeUser(appId, confirmAction.id);
            } else if (confirmAction.type === 'deleteGroup') {
              await deleteGroup(appId, confirmAction.id);
            } else if (confirmAction.type === 'revokeInvitation') {
              await revokeInvitation(appId, confirmAction.id);
            }
          } finally {
            setConfirmLoading(false);
            setConfirmAction(null);
          }
        }}
        title={confirmAction?.type === 'removeUser' ? 'Remove user' : confirmAction?.type === 'deleteGroup' ? 'Delete group' : 'Revoke invitation'}
        message={confirmAction?.type === 'removeUser'
          ? `Remove "${confirmAction?.label}" from this app? They'll lose access immediately.`
          : confirmAction?.type === 'deleteGroup'
            ? `Delete the group "${confirmAction?.label}"? This can't be undone.`
            : `Revoke the invitation for "${confirmAction?.label}"? The invite link will stop working.`}
        confirmLabel={confirmAction?.type === 'removeUser' ? 'Remove' : confirmAction?.type === 'deleteGroup' ? 'Delete' : 'Revoke'}
        variant="danger"
        isLoading={confirmLoading}
      />
    </div>
  );
}
