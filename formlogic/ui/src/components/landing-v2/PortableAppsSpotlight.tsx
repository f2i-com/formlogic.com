import { Link } from 'react-router-dom';
import { AppWindow, ArrowRight, BarChart3, Braces, KeyRound, Link2 } from 'lucide-react';
import { HostedAppPreview } from './HostedAppPreview';
import { useAuthStore } from '../../stores/authStore';

export function PortableAppsSpotlight() {
  const signedIn = useAuthStore((s) => !!s.user && !s.user.isDemo);
  const paths = [
    {
      icon: BarChart3,
      title: 'Forms and dashboards',
      text: 'Generate editable forms and live charts from your SQLite tables.',
      to: signedIn ? '/apps/new?type=forms' : '/signup',
    },
    {
      icon: Braces,
      title: 'Host a SoftN app',
      text: 'Upload a .softn or .zip project with a PHP, Rust, JavaScript or Python backend.',
      to: signedIn ? '/apps/new?type=upload' : '/signup',
    },
    {
      icon: Link2,
      title: 'Connect external services',
      text: 'Give each service access to specific actions with scoped API keys.',
      to: signedIn ? '/apps' : '/signup',
    },
    {
      icon: AppWindow,
      title: 'Visual Builder & AI Studio',
      text: 'Edit a working template visually or with your preferred AI model.',
      to: signedIn ? '/apps/new?type=web' : '/signup',
    },
  ];

  return (
    <section className="lv2-hosting" id="portable-apps" aria-labelledby="portable-title">
      <div className="lv2-container lv2-hosting__layout">
        <div>
          <span className="lv2-pill-eyebrow"><KeyRound size={13} aria-hidden="true" />SoftN apps</span>
          <h2 id="portable-title" className="lv2-guide-title">Separate apps, shared data.</h2>
          <p className="lv2-guide-intro">
            Let customers book a class online and give staff a private dashboard to manage the same bookings.
          </p>
          <div className="lv2-hosting__paths">
            {paths.map(({ icon: Icon, title, text, to }) => (
              <Link key={title} to={to}>
                <Icon size={20} aria-hidden="true" />
                <div><h3>{title}</h3><p>{text}</p></div>
                <ArrowRight size={16} aria-hidden="true" />
              </Link>
            ))}
          </div>
        </div>
        <HostedAppPreview />
      </div>
    </section>
  );
}
