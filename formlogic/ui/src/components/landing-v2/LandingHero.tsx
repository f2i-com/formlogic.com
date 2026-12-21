import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowRight, Check, ChevronRight, Layers, LayoutGrid, Play, SlidersHorizontal, CalendarCheck } from 'lucide-react';
import { api } from '../../lib/api';
import { coerceHeroContent, DEFAULT_HERO } from './heroSlides';
import { useAuthStore } from '../../stores/authStore';
import '../../styles/landing-hero.css';
import { AokieDemo } from './AokieDemo';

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
            Manage bookings, orders and daily tasks in one place.
            Choose an app, make it yours and let Aokie answer the phone when you’re busy.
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

        <AokieDemo />
      </div>
      <nav className="fl-path" aria-label="How FormLogic works">
        <ol className="lv2-container">
          <li><Link to="/industries">
            <span><LayoutGrid aria-hidden="true" /></span>
            <div><strong>Choose your app</strong><small>Browse by industry</small></div>
          </Link></li>
          <li><a href="#platform">
            <span><SlidersHorizontal aria-hidden="true" /></span>
            <div><strong>Make it yours</strong><small>Tailor forms, colours and workflows</small></div>
          </a></li>
          <li><a href="#aokie">
            <span><CalendarCheck aria-hidden="true" /></span>
            <div><strong>Handle new requests</strong><small>Try a phone booking with Aokie</small></div>
          </a></li>
        </ol>
      </nav>
    </section>
  );
}
