import { Link } from 'react-router-dom';
import { History as Clock } from 'lucide-react';
import { api } from '../../lib/api';
import { human, type SuiteHome } from '../../lib/suites';
import { restorable } from './installation';
import { Load, Note, Tag, Title } from './Shared';
import { ReviewPlan } from './ReviewPlan';

export function History({ home, restore }: { home: SuiteHome; restore?: string }) {
  const back = '/suite-installations/' + encodeURIComponent(home.installationId);
  return <>
    <Title eyebrow={home.businessName + ' · ' + home.siteId} text={home.name}>
      {restore ? 'Restore an earlier selection' : 'Installation history'}
    </Title>
    <Link className="su-link" to={back}>Back to suite home</Link>
    <Load label="installation history" fetch={() => api.suiteContext()}>
      {context => {
        const jobs = context.jobs.filter(job => job.installationId === home.installationId);
        const canRestore = home.installEnabled && home.state === 'active' && home.rolloutAllowed !== false && context.installEnabled;
        if (restore) {
          const previous = jobs.find(job => job.jobId === restore);
          if (!canRestore || !previous || !restorable(previous, home.revision))
            return <Note>This selection is unavailable. Return to the suite to check recent activity.</Note>;
          return <div className="su-columns">
            <div className="su-stack">
              <section className="su-panel su-stack">
                <h2><Clock size={18}/>Selection from revision {previous.revision}</h2>
                <p>This restores the previous choice of apps and connections using compatible versions. It leaves your business records as they are today.</p>
                <Link className="su-link" to="?history=1">Choose another revision</Link>
              </section>
            </div>
            <aside className="su-stack"><ReviewPlan key={restore} home={home} action="rollback"
              input={{ action: 'rollback', revision: home.revision, restoreJobId: restore }}/>
            </aside>
          </div>;
        }
        if (!jobs.length) return <Note>No recent jobs for this suite. The workspace shows the latest 25 installations and changes.</Note>;
        return <section className="su-panel su-stack">
          <h2>Recent changes</h2>
          <p className="su-sub">From the latest 25 jobs in your workspace. Preview any available selection before restoring it.</p>
          <div className="su-list">{jobs.map(job => <div key={job.jobId} className="su-item">
            <div>
              <Link className="su-link" to={'/suite-jobs/' + encodeURIComponent(job.jobId) + '?history=1'}>
                {human(job.action ?? 'install')}{job.revision ? ' · Revision ' + job.revision : ''}
              </Link>
              {job.updatedAt && <span className="su-sub">{new Date(job.updatedAt * 1000).toLocaleString()}</span>}
            </div>
            <Tag value={job.state}/>
            {canRestore && restorable(job, home.revision) && <Link className="su-btn"
              to={'?restore=' + encodeURIComponent(job.jobId)}>Preview restore</Link>}
          </div>)}</div>
        </section>;
      }}
    </Load>
  </>;
}
