import { useSyncExternalStore } from 'react';
import { Link, useParams } from 'react-router-dom';
import { LinkView } from '../../components/apps/WorkspaceConnections';
import type { Overview } from '../../components/apps/workspaceModel';
import { Load, Note, Title } from '../../components/suites/Shared';
import { api } from '../../lib/api';
import { currentSessionGeneration, subscribeSessionGeneration } from '../../lib/sessionGeneration';
import { useAuthStore } from '../../stores/authStore';
import { useFormStore } from '../../stores/formStore';
import '../../styles/suites.css';

// Member review stays in the authenticated host. Never open the guest, suite
// management or a fallback link if the assigned record is no longer available.
export default function IndependentReview() {
  const { appId, linkId } = useParams();
  const user = useAuthStore(state => state.user);
  const storage = useFormStore(state => state.storageMode);
  const session = useSyncExternalStore(subscribeSessionGeneration, currentSessionGeneration, currentSessionGeneration);
  return <main className="min-w-0 overflow-y-auto px-4 py-6 sm:px-8">
    <div className="su mx-auto max-w-3xl" key={JSON.stringify([session,user?.id,appId,linkId])}>
      <Link className="su-link" to="/apps">My apps</Link>
      <Title eyebrow="Assigned request">Independent review</Title>
      {!appId || !linkId || !user || user.isDemo || storage !== 'api'
        ? <Note>Use your assigned account and server storage to open this review.</Note>
        : <Load label="review" fetch={() => api.workspace<Overview>(appId, { operation:'overview', link:linkId })}>
          {(overview, refresh) => {
            const link = overview.links?.find(item => item.id === linkId && item.destination === appId);
            const recipe = link && overview.recipes[link.recipe];
            if (!overview.enabled || overview.owner || !link || !['read','commands'].includes(link.status) ||
                !recipe?.desk || !(recipe.requiresReviewer || recipe.finance)) {
              return <Note>This review is unavailable. Check that you signed in with the assigned account and that access is current.</Note>;
            }
            return <section className="su-panel su-stack min-w-0 [overflow-wrap:anywhere]" data-bot-showcase="suite-independent">
              <h2>{recipe.title}</h2>
              <LinkView app={appId} link={link} overview={overview} refresh={refresh}/>
            </section>;
          }}
        </Load>}
    </div>
  </main>;
}
