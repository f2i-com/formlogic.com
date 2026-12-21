import { useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { productScreenshot } from '../../lib/productScreenshots';
import { ArrowRight, ArrowUpRight, BarChart3, Bot, ClipboardList, Database, FileText, Maximize2, Server, Table2, Workflow, X, ZoomIn, ZoomOut } from 'lucide-react';

const steps = [
  {
    id: 'builder', name: 'Form builder', icon: ClipboardList, file: 'builder.png',
    detail: 'Choose questions, set validation rules and move fields into place.',
    guide: 'Build your first form', alt: 'Form editor with a field palette, an ordered list of questions and settings for the selected field.',
  },
  {
    id: 'responses', name: 'Responses', icon: Table2, file: 'responses.jpg',
    detail: 'Find a submission, choose the fields you see and track its review status.',
    guide: 'Work with responses', alt: 'Submitted answers in a table with search and date and status filters.',
  },
  {
    id: 'analytics', name: 'Analytics', icon: BarChart3, file: 'analytics.jpg',
    detail: 'Spot a busy day on the chart and open the records behind it.',
    guide: 'Explore analytics', alt: 'Response counts over time and a breakdown of answers.',
  },
  {
    id: 'flows', name: 'Automations', icon: Workflow, file: 'flows.jpg',
    detail: 'Start a workflow when a form arrives and check the result of each run.',
    guide: 'Create an automation', alt: 'Flow editor routing new enquiries to one of two replies based on the requested date.',
  },
];

const guides = [
  { icon: FileText, title: 'Publish and share a form', to: '/docs#publishing' },
  { icon: Workflow, title: 'Connect apps with flows', to: '/docs#flows' },
  { icon: Database, title: 'Manage app records', to: '/docs#native-records' },
  { icon: BarChart3, title: 'Share a database', to: '/docs#shared-sqlite' },
  { icon: Bot, title: 'Connect an AI assistant', to: '/docs#mcp' },
  { icon: Server, title: 'Host FormLogic yourself', to: '/docs#self-hosting' },
];

export function ProductTour() {
  const [active, setActive] = useState(0);
  const [zoomed, setZoomed] = useState(false);
  const dialog = useRef<HTMLDialogElement>(null);
  const tabs = useRef<HTMLDivElement>(null);
  const item = steps[active];
  const src = productScreenshot(`/images/docs/${item.file}`);
  return (
    <section id="product" className="lv2-guides" aria-labelledby="lv2-platform-title">
      <div className="lv2-container">
        <div className="fl-tour">
          <div>
            <h2 id="lv2-platform-title" className="lv2-guide-title">Inside FormLogic.</h2>
            <div data-bot-showcase="platform" className="fl-tour-tabs" ref={tabs} role="tablist" aria-label="Product tour">
              {steps.map(({ name, id, icon: Icon, detail }, index) => (
                <button type="button" role="tab" id={`tour-${id}`} key={id} aria-selected={index === active}
                  aria-controls="tour-preview" tabIndex={index === active ? 0 : -1}
                  onClick={() => setActive(index)}
                  onKeyDown={event => {
                    let next: number;
                    if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') next = (index + steps.length - 1) % steps.length;
                    else if (event.key === 'ArrowRight' || event.key === 'ArrowDown') next = (index + 1) % steps.length;
                    else if (event.key === 'Home') next = 0;
                    else if (event.key === 'End') next = steps.length - 1;
                    else return;
                    event.preventDefault();
                    setActive(next);
                    tabs.current?.querySelectorAll('button')[next]?.focus({ preventScroll: true });
                  }}>
                  <Icon size={20} aria-hidden="true" />
                  <span>{name}<small>{detail}</small></span>
                </button>
              ))}
            </div>
          </div>
          <div id="tour-preview" className="fl-tour-preview" role="tabpanel" aria-labelledby={`tour-${item.id}`}>
            <button type="button" className="fl-tour-image" aria-label={`Enlarge ${item.name} screenshot`}
              onClick={() => { setZoomed(false); dialog.current?.showModal(); }}>
              <img key={src} src={src} width="1440" height="900" alt={item.alt} loading="lazy" />
              <span><Maximize2 size={16} aria-hidden="true" /></span>
            </button>
            <div className="fl-tour-caption">
              <span>{item.detail}</span>
              <Link className="lv2-guide-link" to={`/docs#${item.id}`}>{item.guide} <ArrowRight size={16} aria-hidden="true" /></Link>
            </div>
          </div>
        </div>
        <dialog className="fl-tour-dialog" ref={dialog} aria-label={item.name + ' screenshot'}
          onClick={event => { if (event.target === event.currentTarget) dialog.current?.close(); }}>
          <div className="fl-tour-dialog__header">
            <strong>{item.name}</strong>
            <button type="button" aria-label={zoomed ? 'Fit screenshot' : 'Zoom in'} onClick={() => setZoomed(!zoomed)}>
              {zoomed ? <ZoomOut size={20} /> : <ZoomIn size={20} />}
            </button>
            <button type="button" aria-label="Close screenshot" onClick={() => dialog.current?.close()}><X size={22} /></button>
          </div>
          <div className="fl-tour-dialog__image" data-zoomed={zoomed} role="region" aria-label="Screenshot" tabIndex={0}>
            <img src={src} alt={item.alt} loading="lazy" width="1440" height="900" />
          </div>
        </dialog>
        <div className="lv2-guides__strip">
          <div className="lv2-guides__layout">
            <div>
              <h3 className="lv2-guides__subhead">Quick-start guides</h3>
              <Link className="lv2-guide-link" to="/docs">Browse all docs <ArrowRight size={15} aria-hidden="true" /></Link>
            </div>
            <div className="lv2-guides__links">
              {guides.map(({ icon: Icon, title, to }) => (
                <Link to={to} key={to}>
                  <Icon size={17} aria-hidden="true" />
                  <span>{title}</span>
                  <ArrowUpRight size={15} aria-hidden="true" />
                </Link>
              ))}
            </div>
          </div>
        </div>
      </div>
    </section>
  );
}
