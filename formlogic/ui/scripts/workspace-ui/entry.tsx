import { createRoot } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import WorkspaceConnections from '../../src/components/apps/WorkspaceConnections';
import '../../src/index.css';

createRoot(document.getElementById('fixture')!).render(
  <MemoryRouter>
    <main className="mx-auto max-w-5xl px-3 py-4 sm:p-6">
      <WorkspaceConnections app="quarry" />
    </main>
  </MemoryRouter>,
);
