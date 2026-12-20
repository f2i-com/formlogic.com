import { useState } from 'react';
import { ArrowRight, CalendarDays, Check, CircleCheck, DoorOpen, Drill, PhoneIncoming, Pizza, RotateCcw, Store } from 'lucide-react';

const examples = [
  {
    name: 'Rooms', icon: DoorOpen,
    caller: '“Could I book the Blue Room with a projector on Monday?”',
    title: 'Blue Room + projector',
    detail: 'Monday · 1 hour',
    choices: ['11 am', '1 pm', '2 pm'],
    busy: 'Projector in use',
    action: 'Confirm booking',
    result: 'Room and projector booked',
    destination: 'Practice Room',
  },
  {
    name: 'Equipment', icon: Drill,
    caller: '“I need a hammer drill for one day. When can I pick it up?”',
    title: 'Hammer drill',
    detail: 'One day · 2 pm pickup',
    choices: ['Monday', 'Tuesday', 'Wednesday'],
    busy: 'On hire',
    action: 'Reserve drill',
    result: 'Drill reserved for pickup',
    destination: 'Equipment Hire',
  },
  {
    name: 'Food', icon: Pizza,
    caller: '“Can I get two margheritas and a garlic pizza for pickup?”',
    title: 'Pickup order',
    detail: '3 pizzas',
    items: ['2 × Margherita', '1 × Garlic pizza'],
    action: 'Send for staff review',
    result: 'Order ready for staff review',
    destination: 'Food Orders',
  },
] as const;

// A local illustration. No caller data, microphone, or write access.
export function BookingPreview() {
  const [active, setActive] = useState(0);
  const [choice, setChoice] = useState(1);
  const [done, setDone] = useState(false);
  const app = examples[active];
  const isBooking = 'choices' in app;
  const reset = (index: number) => {
    setActive(index);
    setChoice(1);
    setDone(false);
  };

  return (
    <section className="fl-intro__art" aria-label="Interactive Aokie call examples">
      <div className="fl-call">
        <header>
          <div className="fl-call__topline">
            <PhoneIncoming size={17} aria-hidden="true" /> Aokie Receptionist
            <span>Sample call</span>
          </div>
          <p>{app.caller}</p>
          <svg className="fl-call__audio" viewBox="0 0 444 34" preserveAspectRatio="none" aria-hidden="true">
            <path stroke="currentColor" strokeWidth="3" strokeLinecap="round" d={
              [3, 9, 5, 12, 22, 16, 6, 4, 13, 26, 30, 16, 8, 17, 9, 5, 11, 4, 8, 12, 20, 11, 4, 3, 4,
                10, 12, 7, 18, 24, 14, 7, 11, 14, 7, 4, 3, 4, 6, 5, 11, 8, 19, 22, 9, 12, 8, 3, 7, 20,
                14, 29, 16, 7, 19, 17, 12, 6, 7, 3, 5, 9, 8, 14, 9, 4, 8, 13, 21, 15, 18, 8, 3, 5]
                .map((height, i) => `M${3 + i * 6} ${17 - height / 2}v${height}`).join('')
            } />
          </svg>
        </header>
        <div className="fl-call__body">
          <div className="fl-call__tabs" role="group" aria-label="Choose a sample call">
            {examples.map(({ name, icon: Icon }, index) => (
              <button key={name} type="button" aria-pressed={index === active} onClick={() => reset(index)}>
                <Icon size={16} aria-hidden="true" />{name}
              </button>
            ))}
          </div>
          <div className="fl-call__request">
            <strong>{app.title}</strong>
            <span>{app.detail}</span>
          </div>
          <div className="fl-call__selection">
            {isBooking ? (
              <div className="fl-call__slots" role="group" aria-label="Check availability">
                {app.choices.map((label, i) => (
                  <button key={label} type="button" disabled={i === 0 || done} aria-pressed={choice === i}
                    onClick={() => setChoice(i)}>
                    <strong>{label}</strong>
                    {i === 0 ? app.busy : i === choice && done ? 'Reserved' : 'Available'}
                  </button>
                ))}
              </div>
            ) : (
              <ul>{app.items.map(item => <li key={item}><Check size={16} aria-hidden="true" />{item}</li>)}</ul>
            )}
          </div>
          <div className="fl-call__result">
            <div role="status">
              {done ? <><CircleCheck size={17} aria-hidden="true" />{app.result}</> :
                <>{isBooking ? <CalendarDays size={16} aria-hidden="true" /> : <Store size={16} aria-hidden="true" />}{app.destination}</>}
            </div>
            <button type="button" onClick={() => done ? reset(active) : setDone(true)}>
              {done ? <>Reset <RotateCcw size={14} aria-hidden="true" /></> :
                <>{app.action} <ArrowRight size={15} aria-hidden="true" /></>}
            </button>
          </div>
        </div>
      </div>
      <a className="fl-call__guide" href="#aokie">How phone reception works <ArrowRight size={15} aria-hidden="true" /></a>
    </section>
  );
}
