import { createContext, useContext } from 'react';

// The workspace shell supplies the action. Studio and standalone editors own
// their shortcuts and may have a pending-changes guard of their own.
export const WorkspaceSearchAction = createContext<(() => void) | null>(null);
export function useWorkspaceSearch() {
  return useContext(WorkspaceSearchAction);
}
