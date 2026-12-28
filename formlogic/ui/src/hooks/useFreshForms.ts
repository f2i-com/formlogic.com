import { useEffect } from 'react';
import { api } from '../lib/api';
import { formsJustLoaded, useFormStore } from '../stores/formStore';

/**
 * Read the forms list again each time a page that shows it is opened. The store loads it once per
 * session, so the response counts on Forms and in the search stood still while Home, which asks
 * for its own, moved on. What is held stays on screen meanwhile, and edits not saved yet are kept.
 */
export function useFreshForms(): void {
  useEffect(() => {
    // A visitor's changes to the demo's own forms live only in this copy.
    if (api.isDemoMode()) return;
    const { isInitialized, isLoading, refreshForms } = useFormStore.getState();
    // The first load of the session is a read of its own, and just as new.
    if (isInitialized && !isLoading && !formsJustLoaded()) void refreshForms();
  }, []);
}
