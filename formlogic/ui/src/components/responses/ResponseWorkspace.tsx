import { Outlet, useParams } from 'react-router-dom';
import { useAuthStore } from '../../stores/authStore';
import { useFormStore } from '../../stores/formStore';
import { useVaultStore } from '../../stores/vaultStore';
import { useResponseViewState } from './useResponseWorkspace';

// Keep search terms (potentially private answers) in this route tree only.
// Discard the view immediately on changing form, account, storage or vault.
export default function ResponseWorkspace() {
  const { formId } = useParams();
  const account = useAuthStore(s => s.user?.id);
  const mode = useFormStore(s => s.storageMode);
  const generation = useVaultStore(s => s.generation);
  return <FormVisit key={JSON.stringify([formId, account, mode, generation])} />;
}

function FormVisit() {
  const state = useResponseViewState();
  return <Outlet context={state} />;
}
