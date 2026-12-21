import { useEffect, useState } from 'react';
import { api, type PackCatalogBrowseResult } from '../lib/api';
import '../styles/landing-v2.css';
import '../styles/landing-refresh.css';
import '../styles/landing-guides.css';
import { StarterExamples } from '../components/landing/StarterExamples';
import { LiveDemoSection } from '../components/landing/LiveDemoSection';
import { FormExamplesSection } from '../components/landing/FormExamplesSection';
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

export function Landing() {
  useLandingFonts();
  useLandingFragment();
  useReveal();
  const { betaMode: beta, demoEnabled } = usePublicConfig();
  const [catalogue, setCatalogue] = useState<PackCatalogBrowseResult | null>();

  // One small request supplies both the live count and genuine, public app links.
  // Self-hosted catalogues may have different apps or no demo workspace at all.
  useEffect(() => {
    let active = true;
    void api.browsePacks({ itemType: 'softn_app', sort: 'popular', limit: 3 }).then(({ data }) => {
      if (active) setCatalogue(data ?? null);
    }).catch(() => { if (active) setCatalogue(null); });
    return () => { active = false; };
  }, []);

  return (
    <div className="lv2">
      <a href="#main-content" className="fl-skip">Skip to content</a>
      <LandingNav />
      <main id="main-content">
        <LandingHero beta={beta} appCount={catalogue?.total} demoEnabled={demoEnabled} />
        <div id="platform" data-bot-showcase="platform"><ProductTour /></div>
        <div data-bot-showcase="aokie"><AokieSpotlight /></div>
        <SampleWorkspace />
        <div id="live-demo" data-bot-showcase="live-demo" className="lv2-band--alt lv2-demo-band">
          {catalogue?.softnOnly ? <StarterExamples examples={catalogue.packs} /> :
            catalogue !== undefined && <LiveDemoSection examples={catalogue?.packs} />}
        </div>
        <div data-bot-showcase="form-examples" className="lv2-band lv2-demo-band">
          {catalogue !== undefined && !catalogue?.softnOnly && <FormExamplesSection />}
        </div>
        <div data-bot-showcase="portable-apps"><PortableAppsSpotlight /></div>
        <div data-bot-showcase="desktop"><DesktopSpotlight /></div>
        <div data-bot-showcase="pricing"><PricingSection beta={beta} /></div>
      </main>
      <LandingFooter />
    </div>
  );
}
