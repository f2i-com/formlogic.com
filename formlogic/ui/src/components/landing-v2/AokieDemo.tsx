import { useEffect, useRef, useState } from 'react';
import {
  ArrowDown, Bluetooth, CalendarDays, FileText, Pause, PhoneIncoming, Play, RotateCcw,
  Scissors, Send, UserRound, Volume2, VolumeX, X,
} from 'lucide-react';
import phone from './aokie-phone.webp';
import narration from './aokie-demo.mp3';
import '../../styles/aokie-demo.css';

// The recording and its script come from the Aokie website. Use the media
// clock so dragging, pausing and buffering keep the illustration in sync.
const duration = 26.164;
const cues = [
  { at: 0, speaker: 'Narrator', text: 'Keep your phone and your number. Pair your phone with Aokie over Bluetooth.',
    icon: Bluetooth, title: 'Phone paired', detail: 'Bluetooth · Aokie' },
  { at: 4.359, speaker: 'Narrator', text: 'When a customer calls, the receptionist in OAIY can pick up for you.',
    icon: PhoneIncoming, title: 'Incoming call', detail: 'Salon Studio' },
  { at: 9.253, speaker: 'Caller', text: 'Hi, could I book a haircut for Friday morning?',
    icon: UserRound, title: 'Caller', detail: 'Friday morning' },
  { at: 12.242, speaker: 'Receptionist', text: 'I can send a request for Friday at ten. Does that work for you?',
    icon: CalendarDays, title: 'Proposed time', detail: 'Friday · 10:00 am' },
  { at: 16.296, speaker: 'Narrator', text: 'The caller says yes. Aokie sends the call details to FormLogic.',
    icon: Send, title: 'Request sent', detail: 'To Salon Studio' },
  { at: 20.97, speaker: 'Narrator', text: 'Open your SoftN app to review the request, check the transcript, and follow up.',
    icon: Scissors, title: 'Haircut request', detail: 'Ready for review' },
];
// RMS levels from the bundled MP3. Drawing the seek track needs no network or audio context.
const levels = [15, 21, 20, 12, 10, 22, 26, 24, 17, 11, 7, 17, 19, 18, 11, 22, 18, 31, 25, 16, 15, 12, 3, 21,
  17, 22, 13, 21, 19, 4, 22, 29, 13, 23, 11, 12, 14, 26, 15, 10, 25, 15, 15, 3, 24, 22, 24, 15, 12, 27, 6, 16,
  22, 27, 24, 24, 15, 13, 12, 21, 7, 16, 29, 3];
const wave = levels.map((h, i) => `M${2 + i * 4} ${16 - h / 2}v${h}`).join(' ');
const timestamp = (s: number) => '0:' + String(Math.floor(s)).padStart(2, '0');

function useDemoPlayer() {
  const media = useRef<HTMLAudioElement>(null);
  const offset = useRef(0);
  const pending = useRef(0);
  const [time, setTime] = useState(0);
  const [playing, setPlaying] = useState(false);
  const [muted, setMuted] = useState(false);
  const [silent, setSilent] = useState(false);
  const ended = time >= duration;

  function pause() {
    pending.current++;
    media.current?.pause();
    setPlaying(false);
  }

  function seek(next: number) {
    offset.current = next;
    setTime(next);
    if (next >= duration) pause();
    const audio = media.current;
    if (audio && !silent && audio.readyState >= 1) audio.currentTime = next;
  }

  function play() {
    const audio = media.current;
    if (!audio) return;
    if (ended) seek(0);
    setPlaying(true);
    if (silent) return;
    const request = ++pending.current;
    if (!audio.src) audio.src = narration;
    audio.muted = muted;
    void audio.play().catch(() => {
      if (pending.current === request) setSilent(true);
    });
  }

  useEffect(() => {
    const audio = media.current!;
    const hide = () => { if (document.hidden) pause(); };
    document.addEventListener('visibilitychange', hide);
    return () => {
      document.removeEventListener('visibilitychange', hide);
      audio.pause();
    };
  }, []);

  useEffect(() => {
    if (!playing) return;
    const audio = media.current!;
    if (silent) audio.pause();
    // The silent clock also keeps the story usable on a failed or stalled download.
    let last = performance.now();
    let advanced = last;
    const interval = window.setInterval(() => {
      const now = performance.now();
      if (silent) offset.current += (now - last) / 1000;
      else if (audio.readyState >= 2 && audio.currentTime !== offset.current) {
        offset.current = audio.currentTime;
        advanced = now;
      } else if (now - advanced > 7000) setSilent(true);
      last = now;
      if (offset.current >= duration) {
        setTime(duration);
        setPlaying(false);
      } else setTime(offset.current);
    }, 80);
    return () => window.clearInterval(interval);
  }, [playing, silent]);

  return {
    media, time, playing, muted, silent, ended, pause, play, seek,
    onLoadedMetadata() {
      if (media.current && offset.current) media.current.currentTime = offset.current;
    },
    onPause() {
      if (!silent && media.current?.paused && !media.current.ended) setPlaying(false);
    },
    onEnded() { setPlaying(false); setTime(duration); },
    onError() { setSilent(true); },
    toggleMute() {
      if (media.current) media.current.muted = !muted;
      setMuted(!muted);
    },
  };
}

export function AokieDemo() {
  const { media, playing, time, muted, silent, ended, pause, play, seek,
    onLoadedMetadata, onEnded, onError, onPause, toggleMute } = useDemoPlayer();
  const started = playing || time > 0;
  const transcript = useRef<HTMLDialogElement>(null);
  const cue = cues.reduce((current, item) => time >= item.at ? item : current);
  const received = time >= cues[4].at;
  const Icon = started ? cue.icon : PhoneIncoming;
  const Control = playing ? Pause : ended ? RotateCcw : Play;
  const action = playing ? 'Pause' : ended ? 'Replay' : started ? 'Resume' : 'Play';

  return (
    <section id="aokie-demo" className="fl-voice" aria-label="Aokie audio demo">
      <audio ref={media} preload="none" onLoadedMetadata={onLoadedMetadata}
        onPause={onPause} onEnded={onEnded} onError={onError} />
      <div className="fl-voice__illustration" data-started={started} data-playing={playing} data-received={received}>
        <div className="fl-voice__orbit" aria-hidden="true" />
        <img src={phone} width="1260" height="1260" alt="" fetchPriority="high" />
        <svg className="fl-voice__rays" viewBox="0 0 58 54" aria-hidden="true">
          <path d="M5 26 10 5M21 33 40 14M31 49 53 44" fill="none" stroke="currentColor" strokeWidth="5" strokeLinecap="round" />
        </svg>
        <span className="fl-voice__spark" aria-hidden="true" />
        {received ? (
          <div className="fl-voice__request">
            <div><Scissors size={16} aria-hidden="true" /> Salon Studio <span>For review</span></div>
            <strong>Haircut request</strong>
            <p><CalendarDays size={15} aria-hidden="true" /> Friday at 10:00 am</p>
          </div>
        ) : (
          <div className="fl-voice__chip fl-voice__incoming" aria-hidden="true">
            <span><Icon size={20} /></span>
            <div><small>{started ? cue.detail : 'Salon Studio'}</small><strong>{started ? cue.title : 'Incoming call'}</strong></div>
          </div>
        )}
        {!started && (
          <div className="fl-voice__chip fl-voice__ticket">
            <span><CalendarDays size={21} aria-hidden="true" /></span>
            <div><small>Friday · 10:00 am</small><strong>Haircut request</strong></div>
          </div>
        )}
        {started && (
          <div className="fl-voice__caption" aria-live="off">
            <strong>{cue.speaker}</strong>
            <p>{cue.text}</p>
          </div>
        )}
      </div>
      <div className="fl-voice__player">
        <button type="button" className="fl-voice__play" onClick={playing ? pause : play}
          aria-label={action + ' Aokie demo'}>
          <span><Control size={18} fill={ended ? 'none' : 'currentColor'} aria-hidden="true" /></span>
          <span className="fl-voice__label"><span>{action} </span>Aokie demo</span>
        </button>
        <div className="fl-voice__track">
          <svg aria-hidden="true" viewBox="0 0 256 32" preserveAspectRatio="none" strokeWidth="2.4" strokeLinecap="round">
            <path d={wave} stroke="currentColor"/>
            <path d={wave} stroke="var(--fl-intro-accent)" style={{ clipPath: `inset(0 ${100 - time / duration * 100}% 0 0)` }} />
          </svg>
          {started && <i aria-hidden="true" style={{ left: `${time / duration * 100}%` }} />}
          <input type="range" min="0" max={duration} step="0.01" aria-label="Demo position"
            aria-valuetext={timestamp(time) + ' of 0:26'} value={time} onChange={e => seek(e.target.valueAsNumber)} />
        </div>
        <time>{timestamp(started ? time : duration)}</time>
        <button type="button" className="fl-voice__sound" disabled={silent} aria-label={muted ? 'Unmute audio' : 'Mute audio'}
          onClick={toggleMute}>
          {muted || silent ? <VolumeX size={19} aria-hidden="true" /> : <Volume2 size={19} aria-hidden="true" />}
        </button>
      </div>
      {silent && <p className="fl-voice__notice" role="status">Audio unavailable. You can still follow the captions.</p>}
      <div className="fl-voice__links">
        <button type="button" aria-haspopup="dialog" onClick={() => { pause(); transcript.current?.showModal(); }}>
          <FileText size={14} aria-hidden="true" /> Read transcript
        </button>
        <a href="#aokie" onClick={pause}>Try more calls <ArrowDown size={14} aria-hidden="true" /></a>
      </div>
      <dialog ref={transcript} className="fl-voice__transcript" aria-labelledby="aokie-transcript-heading">
        <header><h2 id="aokie-transcript-heading">Aokie demo transcript</h2>
          <button type="button" aria-label="Close transcript" onClick={() => transcript.current?.close()}>
            <X aria-hidden="true" size={20} />
          </button>
        </header>
        <ol>{cues.map(line => (
          <li key={line.at}><time>{timestamp(line.at)}</time>
            <div><strong>{line.speaker}</strong><p>{line.text}</p></div>
          </li>
        ))}</ol>
      </dialog>
    </section>
  );
}
