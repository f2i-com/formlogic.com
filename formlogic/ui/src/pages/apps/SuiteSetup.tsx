import { useEffect, useState, useSyncExternalStore } from 'react';
import { ChevronLeft } from 'lucide-react';
import { Link } from 'react-router-dom';
import { Note } from '../../components/suites/Shared';
import { setup, type Description } from '../../components/suites/setup/client';
import { guideFor } from '../../components/suites/setup/guidance';
import { validDescription } from '../../components/suites/setup/model';
import { Withdraw } from '../../components/suites/setup/Withdraw';
import { Wizard } from '../../components/suites/setup/Wizard';
import { currentSessionGeneration, subscribeSessionGeneration } from '../../lib/sessionGeneration';
import { useAuthStore } from '../../stores/authStore';
import { useFormStore } from '../../stores/formStore';
import '../../components/suites/setup/setup.css';

interface Props { suite: string; route: string; back: string; withdrawOnly?: boolean; historyOnly?: boolean; memberships?: string[] }

function Setup({ suite, route, back, withdrawOnly, memberships, session, refresh }: Props & { session: number; refresh: () => void }) {
  const [info, setInfo] = useState<Description>();
  const [error, setError] = useState('');
  useEffect(() => {
    let active = true;
    void setup(suite, { operation: 'describe', route }).then(response => {
      if (!active || session !== currentSessionGeneration()) return;
      if (response.data && validDescription(response.data, route)) setInfo(response.data);
      else setError(response.error ?? 'This setup is unavailable. Check that this connection is ready.');
    });
    return () => { active = false; };
  }, [suite, route, session]);

  if (error) return <section className="su-panel su-stack">
    <p role="alert">{error}</p>
    <button className="su-link" type="button" onClick={refresh}>Check again</button>
  </section>;
  if (!info) return <p className="su-note" role="status">Checking setup and permissions…</p>;
  return <Wizard owner={{ suite, info, session, back, refresh, withdrawOnly, memberships }}/>;
}

export default function SuiteSetup(props: Props) {
  const user = useAuthStore(state => state.user);
  const storage = useFormStore(state => state.storageMode);
  const session = useSyncExternalStore(subscribeSessionGeneration, currentSessionGeneration, currentSessionGeneration);
  const [attempt, setAttempt] = useState(0);

  return <div className="su-stack su-setup">
    <Link className="su-link" to={props.back}><ChevronLeft size={16} aria-hidden="true"/>Back to connection review</Link>
    {!user || user.isDemo || storage !== 'api' || !props.suite || !guideFor(props.route)
      ? <Note>Open a ready connection with the suite owner account and server storage.</Note>
      : props.historyOnly ? <Withdraw key={JSON.stringify([props.suite, props.route, user.id, session, attempt])}
          suite={props.suite} route={props.route} session={session} refresh={() => setAttempt(current => current + 1)}/>
      : <Setup key={JSON.stringify([props.suite, props.route, props.withdrawOnly, user.id, session, attempt])} {...props}
          session={session} refresh={() => setAttempt(current => current + 1)}/>}
  </div>;
}
