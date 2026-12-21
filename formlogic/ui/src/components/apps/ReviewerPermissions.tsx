import { useState } from 'react';
import { APP_WIDE_RESPONSE_PERMISSIONS, type PermissionAction } from '../../types/app';

type Grant = { formId: string | null; permission: PermissionAction };
type Props = {
  permissions: Grant[];
  roleName: string;
  allowNew: boolean;
  disabled: boolean;
  onChange: (permissions: Grant[]) => void;
};

export function ReviewerPermissions({ permissions, roleName, allowNew, disabled, onChange }: Props) {
  const [editing, setEditing] = useState(false);
  const has = (name: PermissionAction) => permissions.some(p => p.formId == null && p.permission === name);
  // An owner can still remove saved grants if the host disables suite review.
  // Keep the original set so they can also undo an unsaved removal.
  const [saved] = useState(() => APP_WIDE_RESPONSE_PERMISSIONS.filter(has));
  if (!allowNew && !saved.length) return null;
  const count = APP_WIDE_RESPONSE_PERMISSIONS.filter(has).length;
  return <details className="rounded-xl border border-slate-200 text-sm dark:border-slate-700">
    <summary className="cursor-pointer p-4 font-medium">
      App-wide response access <span className="ml-1 font-normal text-slate-600 dark:text-slate-300">
        {count === 0 ? 'Off' : count === 2 ? 'View and edit' : has('edit_responses') ? 'Edit only' : 'View only'}
      </span>
    </summary>
    <div className="space-y-3 px-4 pb-4 leading-6">
      <p className="rounded-lg bg-amber-50 p-3 text-amber-950 dark:bg-amber-950/60 dark:text-amber-100">
        <strong>These permissions cover every response in this app.</strong> They apply to all current and future members of
        the <strong className="break-words">{roleName}</strong> role, across all forms, including future forms. They extend beyond individual review requests.
      </p>
      <p>For independent reviews, use a dedicated role. A reviewer needs both permissions and active membership in both apps.
        Removing access can interrupt pending reviews.</p>
      {!allowNew && <p>New reviewer permissions are unavailable. You can still remove existing access.</p>}
      {!editing && <button type="button" disabled={disabled} onClick={() => setEditing(true)}
        className="min-h-11 rounded-lg border border-slate-300 px-3 py-2 font-medium hover:bg-slate-50 dark:border-slate-600 dark:hover:bg-slate-800">
        I understand the scope. Edit app-wide access
      </button>}
      <fieldset className="flex flex-wrap gap-x-6" disabled={disabled || !editing}>
        <legend className="sr-only">App-wide response permissions</legend>
        {APP_WIDE_RESPONSE_PERMISSIONS.map(permission => {
          const checked = has(permission);
          const available = allowNew || saved.includes(permission);
          return <label key={permission} className="flex min-h-11 items-center gap-2">
            <input type="checkbox" className="size-5 accent-primary-600" checked={checked} disabled={!available}
              onChange={() => {
                if (!editing || disabled || !available) return;
                onChange(checked
                  ? permissions.filter(p => p.formId != null || p.permission !== permission)
                  : [...permissions, { formId:null, permission }]);
              }}/>
            {permission === 'view_all_responses' ? 'View all responses in this app' : 'Edit all responses in this app'}
          </label>;
        })}
      </fieldset>
    </div>
  </details>;
}
