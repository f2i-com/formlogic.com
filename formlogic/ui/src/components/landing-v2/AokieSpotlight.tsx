import { Link } from 'react-router-dom';
import {
  ArrowRight,
  CalendarCheck,
  CheckCircle2,
  Headphones,
  MessageSquareText,
  PhoneCall,
  Puzzle,
  Radio,
  ShieldCheck,
  Smartphone,
  Sparkles,
} from 'lucide-react';
import { SectionLabel } from './shared';

const CHECKS = [
  ['Bookings.', 'Aokie checks the schedule and waits for the caller to agree before saving the booking.'],
  ['Rooms and equipment.', 'On supported apps, choose a room, a piece of equipment or both for the receptionist to reserve.'],
  ['Food orders.', 'Staff review the requested items and quantities against the menu before sending a ticket to the kitchen.'],
  ['Call history.', 'Review the transcript, summary and follow-up tasks in FormLogic.'],
] as const;

const READINESS = [
  [Puzzle, 'Plugin', 'Running'],
  [Radio, 'Dongle', 'Ready'],
  [Smartphone, 'Phone', 'Connected'],
  [Headphones, 'Voice', 'Ready'],
] as const;

/** The Aokie AI Receptionist spotlight: claims copy + the console mockup. */
export function AokieSpotlight() {
  return (
    <section id="aokie" className="lv2-section lv2-aokie">
      <div className="lv2-container lv2-split">
        <div className="lv2-split__copy" data-reveal="">
          <SectionLabel>Meet Aokie</SectionLabel>
          <span className="lv2-new-badge">Hardware beta · Desktop-powered</span>
          <h2 className="lv2-h2">Take bookings and orders by phone.</h2>
          <p className="lv2-lead">
            Connect your phone to OAIY Desktop and choose how Aokie greets callers.
            Keep the paired front desk open to check availability during calls.
          </p>
          <ul className="lv2-checks">
            {CHECKS.map(([lead, rest]) => (
              <li key={lead}>
                <CheckCircle2 size={18} />
                <span>
                  <strong>{lead}</strong> {rest}
                </span>
              </li>
            ))}
          </ul>
          <div className="lv2-inline-actions">
            <Link to="/aokie" className="lv2-btn lv2-btn--primary">
              Explore Aokie <ArrowRight size={17} />
            </Link>
            <span>Requires OAIY Desktop on Windows and compatible Bluetooth hardware.</span>
          </div>
        </div>

        <div className="lv2-console" data-reveal="">
          <div className="lv2-console__accent" aria-hidden="true" />
          <div className="lv2-console__header">
            <span className="lv2-console__orb">
              <PhoneCall size={21} />
            </span>
            <div>
              <strong>Aokie Receptionist</strong>
              <small>Harbour Hire</small>
            </div>
            <span className="lv2-ready-badge">
              <i /> Ready
            </span>
          </div>
          <div className="lv2-console__readiness">
            {READINESS.map(([Icon, label, state]) => (
              <span key={label}>
                <Icon size={17} />
                <small>{label}</small>
                <strong>{state}</strong>
              </span>
            ))}
          </div>
          <div className="lv2-console__call">
            <div className="lv2-console__caller">
              <span>JW</span>
              <div>
                <small>Example call</small>
                <strong>Jordan Wells</strong>
                <p>Equipment hire confirmed</p>
              </div>
              <span className="lv2-console__duration">02:18</span>
            </div>
            <div className="lv2-console__summary">
              <Sparkles size={16} />
              <p>
                The drill was booked on Monday. Jordan chose Tuesday instead and confirmed a 2&nbsp;pm pickup for a one-day hire.
              </p>
            </div>
            <div className="lv2-console__results">
              <span>
                <CalendarCheck size={16} /> Pickup booked
              </span>
              <span>
                <MessageSquareText size={16} /> Transcript
              </span>
              <span>
                <CheckCircle2 size={16} /> Call record
              </span>
            </div>
          </div>
          <div className="lv2-console__footer">
            <span>
              <ShieldCheck size={15} /> Auto-answer is always opt-in
            </span>
            <Link to="/packs/aokie-receptionist">View receptionist starter</Link>
          </div>
        </div>
      </div>
    </section>
  );
}
