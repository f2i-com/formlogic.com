import { Suspense, useEffect, useState } from 'react';
import { subscribeAppAccessRequests, type AppAccessRequest } from '../../client-runtime/appLocalAccess';
import { lazyWithRetry } from '../../lib/lazyWithRetry';

// Mounted on every page and shown on few, so the dialog is loaded by the first request.
const ConfirmDialog = lazyWithRetry(() => import('../ui/ConfirmDialog').then(m => ({ default: m.ConfirmDialog })));

/** Asks whether an app someone else manages may use this person's AI and OAIY (client-runtime/appLocalAccess.ts). */
export function AppLocalAccessPrompt() {
  const [request, setRequest] = useState<AppAccessRequest | null>(null);
  useEffect(() => subscribeAppAccessRequests(setRequest), []);
  if (!request) return null;
  return (
    <Suspense fallback={null}><ConfirmDialog
      isOpen
      title={`Let ${request.app.name} use this computer?`}
      message="This app wants to use your AI, OAIY and location on this computer. If you allow it, whoever runs this app can use your plugins, such as your phone, see what they report, such as calls and texts, spend your AI and see where you are. Only allow apps you trust. You can take this back in Settings."
      confirmLabel="Allow"
      cancelLabel="Not now"
      onConfirm={() => request.decide(true)}
      onClose={() => request.decide(false)}
    /></Suspense>
  );
}
