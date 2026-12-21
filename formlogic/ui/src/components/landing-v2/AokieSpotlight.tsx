import { Link } from 'react-router-dom';
import { ArrowRight, Headphones, PhoneIncoming } from 'lucide-react';
import { BookingPreview } from './BookingPreview';

export function AokieSpotlight() {
  return (
    <section id="aokie" className="fl-reception" aria-labelledby="fl-reception-title">
      <div className="lv2-container fl-intro__layout">
        <div className="fl-reception__copy" data-reveal="">
          <span className="lv2-pill-eyebrow"><PhoneIncoming size={15} aria-hidden="true" />Optional phone reception</span>
          <h2 id="fl-reception-title" className="lv2-guide-title">Let Aokie take the call.</h2>
          <p>Keep your number. Pair your mobile with OAIY Desktop, choose a greeting and decide when Aokie answers.</p>
          <p>For bookings, Aokie checks availability in a supported app and waits for the caller to confirm.
            Food orders go to your team for review before they reach the kitchen.</p>
          <div>
            <Link to="/aokie" className="lv2-btn lv2-btn--primary">
              Explore Aokie <ArrowRight size={17} aria-hidden="true" />
            </Link>
            <a href="#aokie-demo"><Headphones size={17} aria-hidden="true" /> Hear the demo</a>
          </div>
          <small>Hardware beta · Requires OAIY Desktop on Windows and a compatible USB Bluetooth adapter.</small>
        </div>
        <BookingPreview />
      </div>
    </section>
  );
}
