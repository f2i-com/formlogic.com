import { useEffect, useState } from 'react';
import { api, type PackCatalogBrowseResult } from '../lib/api';
import '../styles/landing-v2.css';
import '../styles/landing-refresh.css';
import '../styles/landing-guides.css';
import { AokieSpotlight } from '../components/landing-v2/AokieSpotlight';
import { ProductTour } from '../components/landing-v2/ProductTour';
import { DesktopSpotlight } from '../components/landing-v2/DesktopSpotlight';
import { LandingFooter } from '../components/landing-v2/LandingFooter';
import { LandingHero } from '../components/landing-v2/LandingHero';
import { SampleWorkspace } from '../components/landing-v2/WorkspacePreview';
import { LandingNav } from '../components/landing-v2/LandingNav';
import { PortableAppsSpotlight } from '../components/landing-v2/PortableAppsSpotlight';
import { PricingSection } from '../components/landing-v2/PricingSection';
import { useLandingFonts, useLandingFragment, useReveal } from '../components/landing-v2/hooks';
import { usePublicConfig } from '../hooks/usePublicConfig';
import { loadChunk } from '../lib/lazyWithRetry';

export function Landing() {
  useLandingFonts();
  useLandingFragment();
  useReveal();
  const { betaMode: beta, demoEnabled } = usePublicConfig();
  const [catalogue, setCatalogue] = useState<PackCatalogBrowseResult | null>();
  const [sections, setSections] = useState<typeof import('../components/landing/catalogueSections') | null>(null);

  // One small request supplies both the live count and genuine, public app links.
  // Self-hosted catalogues may have different apps or no demo workspace at all.
  // The sections it fills are far below the first screen and bring the icons every pack may name,
  // so they are loaded beside it, once the page's own first words are up.
  useEffect(() => {
    let active = true;
    const browse = api.browsePacks({ itemType: 'softn_app', sort: 'popular', limit: 3 }).then(({ data }) => data ?? null, () => null);
    void Promise.all([browse, loadChunk(() => import('../components/landing/catalogueSections'))]).then(([found, loaded]) => {
      if (!active) return;
      setCatalogue(found);
      setSections(loaded);
    }).catch(() => { if (active) setCatalogue(null); });
    return () => { active = false; };
  }, []);

  return (
    <div className="lv2 fl-home">
      <a href="#main-content" className="fl-skip">Skip to content</a>
      <LandingNav />
      <main id="main-content">
        <LandingHero beta={beta} appCount={catalogue?.total} demoEnabled={demoEnabled} />
        <div id="platform"><ProductTour /></div>
        <AokieSpotlight />
        <SampleWorkspace />
        <div id="live-demo" data-bot-showcase="live-demo" className="lv2-band--alt lv2-demo-band">
          {sections && (catalogue?.softnOnly ? <sections.StarterExamples examples={catalogue.packs} /> :
            <sections.LiveDemoSection examples={catalogue?.packs} />)}
        </div>
        {sections && !catalogue?.softnOnly && (
          <div data-bot-showcase="form-examples" className="lv2-band lv2-demo-band"><sections.FormExamplesSection /></div>
        )}
        <div data-bot-showcase="portable-apps"><PortableAppsSpotlight /></div>
        <div data-bot-showcase="desktop"><DesktopSpotlight /></div>
        <div data-bot-showcase="pricing"><PricingSection beta={beta} /></div>
      </main>
      <LandingFooter />
    </div>
  );
}
