import type { AppForm } from '../../types/app';

// Use the same stable aliases as AppRuntimeShell, never a translated or edited form title.
export function formId(forms: AppForm[], key: string) {
  const matches = forms.filter(form => form.settings?.packFormId === key);
  return matches.length === 1 ? matches[0].formId : undefined;
}

// Both native apps added owner-only lookups in version 1.1.
export function supportsSourceLookup(manifest: string | undefined, expected: 'food-orders' | 'dog-walking') {
  try {
    const { id, version } = JSON.parse(manifest ?? '{}');
    const [major, minor] = String(version).split('.').map(Number);
    return id === expected && (major > 1 || (major === 1 && minor >= 1));
  } catch { return false; }
}
