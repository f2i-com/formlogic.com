import { useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowRight, ArrowUpRight } from 'lucide-react';
import { resolveFileUrl, type CatalogPack } from '../../lib/api';
import { PackIcon } from '../ui/PackIcon';

export type AppExample = Pick<CatalogPack, 'slug' | 'itemType' | 'name' | 'description' | 'icon' | 'screenshot' | 'screenshots'>;

function title(pack: AppExample) {
  return pack.name.replace(/ — SoftN App & Linked Forms$/, '');
}

function description(pack: AppExample) {
  return pack.description?.split(' Includes the full-stack SoftN')[0];
}

/** Direct links to public app pages work even without a shared Demo account. */
export function StarterExamples({ examples = [] }: { examples?: AppExample[] }) {
  const [failed, setFailed] = useState<string>();
  const [first, ...others] = examples.filter(app => app.itemType === 'softn_app' && /^[a-z0-9-]+$/i.test(app.slug)).slice(0, 3);
  const shot = first?.screenshots?.[0]?.url || first?.screenshot;
  return (
    <section id="demo" className="lv2-examples" aria-labelledby="starter-examples-title">
      <div className="lv2-container">
        <div className="lv2-guide-head">
          <div>
            <h2 id="starter-examples-title" className="lv2-guide-title">Find a starting point.</h2>
            <p>Choose a SoftN app to see how it works, then install it in your own workspace.</p>
          </div>
          <Link className="lv2-guide-link" to="/packs">Browse the marketplace <ArrowRight size={16} aria-hidden="true" /></Link>
        </div>
        {first && <div className="lv2-starters">
          <Link className="lv2-starter-feature" to={'/packs/' + first.slug}>
            <div className="lv2-starter-feature__copy">
              <PackIcon icon={first.icon} className="size-6" />
              <h3>{title(first)}</h3>
              <p>{description(first)}</p>
              <span className="lv2-starter-action">Explore app <ArrowRight size={15} aria-hidden="true" /></span>
            </div>
            {shot && failed !== shot && <div className="lv2-starter-capture" aria-hidden="true"><img
              src={resolveFileUrl(shot)} loading="lazy" decoding="async" alt="" onError={() => setFailed(shot)}
            /></div>}
          </Link>
          {others.length > 0 && <div className="lv2-starter-list">
            {others.map(pack => (
              <Link key={pack.slug} to={'/packs/' + pack.slug}>
                <PackIcon icon={pack.icon} className="size-6" />
                <div><h3>{title(pack)}</h3><p>{description(pack)}</p></div>
                <ArrowUpRight size={17} aria-hidden="true" />
              </Link>
            ))}
          </div>}
        </div>}
      </div>
    </section>
  );
}
