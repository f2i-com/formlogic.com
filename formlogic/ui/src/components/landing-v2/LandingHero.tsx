import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowRight, Check, ChevronRight, Layers, Play } from 'lucide-react';
import { api } from '../../lib/api';
import { coerceHeroContent, DEFAULT_HERO } from './heroSlides';
import { useAuthStore } from '../../stores/authStore';
import '../../styles/landing-hero.css';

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
            Collect requests, give your team a live dashboard and automate follow-ups. Start with a template or bring your own code.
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
    </section>
  );
}
