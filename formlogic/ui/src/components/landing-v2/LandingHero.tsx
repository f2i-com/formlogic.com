import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowRight, Check, ChevronRight, ClipboardList, Database, LayoutGrid, Layers, Play, Workflow } from 'lucide-react';
import { api } from '../../lib/api';
import { coerceHeroContent, DEFAULT_HERO } from './heroSlides';
import { useAuthStore } from '../../stores/authStore';
import '../../styles/landing-hero.css';

const features = [
  { title: 'Smart forms', detail: 'Capture and validate data', icon: ClipboardList, to: '/docs#builder' },
  { title: 'Hosted apps', detail: 'Build or import your app', icon: LayoutGrid, to: '/docs#hosted-apps' },
  { title: 'Shared database', detail: 'Connect apps with SQLite', icon: Database, to: '/docs#shared-sqlite' },
  { title: 'Automations', detail: 'Design visual workflows', icon: Workflow, to: '/docs#flows' },
];

/**
 * Headlines are editable server-side without a build
 * (backend/resources/landing-hero.json → GET /api/landing/hero); the baked
 * defaults render instantly and remain if the fetch fails.
 */
export function LandingHero({ beta }: { beta: boolean }) {
  const [hero, setHero] = useState(DEFAULT_HERO);
  const signedIn = useAuthStore((s) => !!s.user && !s.user.isDemo);
  const headline = hero.slides[0];

  useEffect(() => {
    let cancelled = false;
    api.getLandingHero().then((res) => {
      if (!cancelled && res.data) setHero(coerceHeroContent(res.data));
    }).catch(() => { /* keep the baked defaults */ });
    return () => { cancelled = true; };
  }, []);

  return (
    <section className="fl-intro" id="top" aria-labelledby="fl-intro-title">
      <div className="lv2-container fl-intro__layout">
        <div className="fl-intro__copy" role="group" aria-label="FormLogic overview" data-bot-showcase="hero">
          <a className="fl-intro__eyebrow" href="#portable-apps">
            <Layers size={15} aria-hidden="true" />
            Explore SoftN apps
            <ChevronRight size={14} aria-hidden="true" />
          </a>
          {/* Keep the first configured headline readable without automatic rotation. */}
          <h1 id="fl-intro-title">
            {headline.pre}<em>{headline.em}</em>{headline.post}
          </h1>
          <p>
            Turn forms into connected apps, dashboards and automations.
            Build visually or bring your own code, all on one shared database.
          </p>
          <div className="fl-intro__actions">
            <Link to={signedIn ? '/' : '/signup'} className="fl-intro__start">
              {signedIn ? 'Open your workspace' : 'Start building free'} <ArrowRight size={17} aria-hidden="true" />
            </Link>
            {signedIn ? (
              <a href="#live-demo" className="fl-intro__demo">
                <Play size={16} aria-hidden="true" /> Explore examples
              </a>
            ) : (
              <Link to="/demo" className="fl-intro__demo">
                <Play size={16} aria-hidden="true" /> Try live demo
              </Link>
            )}
          </div>
          {!signedIn && (
            <p className="fl-intro__terms">
              <Check size={15} aria-hidden="true" /> No credit card required
              <span aria-hidden="true">·</span>
              {beta ? 'Free during public beta' : 'Cloud or self-hosted'}
            </p>
          )}
        </div>

        <div className="fl-intro__art" aria-hidden="true">
          <img src="/images/formlogic-stack.svg" width="680" height="560" alt="" fetchPriority="high" />
        </div>
      </div>
      <ul className="lv2-container fl-features" aria-label="Key capabilities">
        {features.map(({ title, detail, icon: Icon, to }) => (
          <li key={to}>
            <Link to={to}>
              <span className="fl-features__icon"><Icon size={23} strokeWidth={1.75} aria-hidden="true" /></span>
              <span><strong>{title}</strong><small>{detail}</small></span>
            </Link>
          </li>
        ))}
      </ul>
    </section>
  );
}
