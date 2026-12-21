import { useEffect, useState } from 'react';
import { currentSessionGeneration } from '../../../lib/sessionGeneration';
import { Note, Title } from '../Shared';
import { Access } from './Access';
import { setup, type History } from './client';
import { guideFor } from './guidance';
import { validHistory } from './model';

// During a pause the history endpoint exposes only the owner's existing
// decisions. Do not ask for records, field values or potential reviewers.
export function Withdraw({ suite, route, session, refresh }: {
  suite: string; route: string; session: number; refresh: () => void;
}) {
  const [items, setItems] = useState<History[]>();
  const [error, setError] = useState('');
  useEffect(() => {
    let here = true;
    void setup(suite, { operation: 'history', route }).then(response => {
      if (!here || session !== currentSessionGeneration()) return;
      const history = response.data?.history;
      if (Array.isArray(history) && history.every(validHistory)) setItems(history);
      else setError(response.error ?? 'Unable to verify the current permissions.');
    });
    return () => { here = false; };
  }, [route, session, suite]);
  const kind = !guideFor(route)?.target ? 'authority' : route === 'C442' ? 'lookup' : 'review';
  return <>
    <Title eyebrow="Connection history">Manage previous approvals</Title>
    <Note>New sharing is unavailable. You can still withdraw evidence or revoke access.</Note>
    {error ? <div><p role="alert">{error}</p><button className="su-link" onClick={refresh}>Check again</button></div>
      : !items ? <p role="status">Checking history…</p> : !items.length && <p>No previous approvals found.</p>}
    {items?.map(item => <section className="su-panel" key={item.id}>
      <Access owner={{ suite, session, refresh, back: '?view=review&focus=' + encodeURIComponent(route), withdrawOnly: true, info: { route, kind } }} initial={item}/>
    </section>)}
  </>;
}
