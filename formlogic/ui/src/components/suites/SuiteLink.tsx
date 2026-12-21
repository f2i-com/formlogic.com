import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { Layers3 } from 'lucide-react';
import { api } from '../../lib/api';
import type { Suite } from '../../lib/suites';

// Hosts can turn off discovery separately from installation. Existing catalogue
// pages also work against earlier servers that do not expose /suites.
export function SuiteLink({ industry, label, dashboard }: { industry?: string; label?: string; dashboard?: boolean }) {
  const [directory, setDirectory] = useState<Suite[]>([]);
  useEffect(() => {
    let live = true;
    void api.suiteDirectory().then(({ data }) => {
      if (live && Array.isArray(data?.suites)) setDirectory(data.suites);
    });
    return () => { live = false; };
  }, []);
  if (!directory.length) return null;
  const suite = industry && directory.find(item => item.slug === industry);
  if (industry && !suite) return null;
  const link = <Link to={suite ? '/suites/' + suite.slug : '/suites'}
    className="inline-flex min-h-11 items-center gap-2 rounded-lg text-sm font-semibold text-primary-700 hover:underline focus-visible:outline-2 dark:text-primary-300">
    <Layers3 className="size-4 shrink-0" aria-hidden="true" />
    {label ?? (suite ? 'Explore ' + suite.name : 'Suites')}
  </Link>;
  return dashboard ? <nav aria-label="Add apps" className="mb-3 flex flex-wrap items-center gap-x-4">
    <span className="text-sm font-semibold">Add apps</span>
    <Link to="/packs" className="inline-flex min-h-11 items-center text-sm font-medium text-primary-700 hover:underline dark:text-primary-300">Marketplace</Link>
    {link}
  </nav> : link;
}
