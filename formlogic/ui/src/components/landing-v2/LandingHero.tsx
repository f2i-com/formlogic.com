import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowRight, Check, ChevronRight, Layers, Play } from 'lucide-react';
import { api } from '../../lib/api';
import { coerceHeroContent, DEFAULT_HERO } from './heroSlides';
import { useAuthStore } from '../../stores/authStore';
import { BookingPreview } from './BookingPreview';
import '../../styles/landing-hero.css';

/**
 * Headlines are editable server-side without a build
 * (backend/resources/landing-hero.json → GET /api/landing/hero); the baked
 * defaults render instantly and remain if the fetch fails.
 */
export function LandingHero({ beta, appCount = 0, demoEnabled }: { beta: boolean; appCount?: number; demoEnabled: boolean }) {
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
            Book rooms, hire out equipment and manage food orders. Tailor forms and dashboards to your team, and add Aokie for optional phone reception.{' '}
            <Link to="/industries" className="font-medium underline decoration-1 underline-offset-4">Browse by industry</Link>
          </p>
          <div className="fl-intro__actions">
            <Link to={appCount > 0 ? '/packs?type=softn_app' : '/packs'} className="fl-intro__start">
              {appCount > 0 ? `Browse ${appCount} ${appCount === 1 ? 'app' : 'apps'}` : 'Browse apps'} <ArrowRight size={17} aria-hidden="true" />
            </Link>
            {signedIn || !demoEnabled ? (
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

        <BookingPreview />
      </div>
    </section>
  );
}
