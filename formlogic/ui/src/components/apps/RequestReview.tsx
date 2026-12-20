import { useState, type ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { AlertCircle, ArrowUpRight, CheckCircle2, ChevronUp, Clock3, MessagesSquare, PhoneIncoming, RefreshCw } from 'lucide-react';
import { api } from '../../lib/api';
import { Button } from '../ui/Button';

type Turn = { number: number; speaker: string; text: string; corrected: boolean };

async function readTranscript(form: string, callId: string) {
  // Look up the source on demand. The receiving app never gains transcript permissions.
  const [usage, apps] = await Promise.all([api.getAppsFormUsage(), api.getApps()]);
  const sources = apps.data?.apps.filter(app => app.canManage && app.settings?.aokieWorkspace === true &&
    app.status !== 'archived' && usage.data?.apps.some(a => a.appId === app.id && a.canManage && a.forms.some(f => f.formId === form)));
  if (usage.error || apps.error || sources?.length !== 1) throw new Error('Check which receptionist owns this request.');
  const source = sources[0];
  const { data } = await api.getAppForms(source.id);
  const transcripts = data?.forms.filter(f => f.settings?.packFormId === 'transcript-turns');
  if (!data?.forms.some(f => f.formId === form) || transcripts?.length !== 1) throw new Error('Transcript access is unavailable.');
  const reply = await api.getAppResponses(source.slug, transcripts[0].formId, { answersEq: { call_id: callId }, limit: 200 });
  if (reply.error || !reply.data) throw new Error('Could not read this transcript.');
  const turns: Turn[] = [];
  for (const row of reply.data.responses) {
    const a = (row as { answers?: Record<string, unknown> })?.answers;
    if (a?.call_id !== callId || typeof a.text !== 'string' || !a.text.trim()) continue;
    const speaker = a.speaker === 'caller' ? 'Caller' : a.speaker === 'operator' ? 'Operator' :
      a.speaker === 'aokie' || a.speaker === 'bot' ? 'Aokie' : 'System';
    turns.push({ number: Number(a.turn_index) || 0, speaker, text: a.text, corrected: a.source === 'audio_model' });
  }
  if (!turns.length) throw new Error('There are no visible turns for this call.');
  turns.sort((a, b) => a.number - b.number);
  return { turns, partial: reply.data.scope !== 'all' || turns.length < reply.data.count || turns.length >= 200 };
}

export function CallNotes({ form, base, callId, notes, reviewDetails }: {
  form: string; base: string; callId?: string; notes: string;
  reviewDetails?: (turns: Turn[]) => ReactNode;
}) {
  const [transcript, setTranscript] = useState<Awaited<ReturnType<typeof readTranscript>>>();
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  async function toggle() {
    if (busy || !callId) return;
    if (transcript) { setTranscript(undefined); return; }
    setBusy(true);
    setError('');
    try { setTranscript(await readTranscript(form, callId)); }
    catch (err) { setError(err instanceof Error ? err.message : 'Transcript unavailable.'); }
    finally { setBusy(false); }
  }

  // Older Aokie records say "Booked automatically" even when only requested.
  // Keep the actual caller and summary, without implying that staff have approved it.
  const prefix = 'Booked automatically from call ' + callId + '\n';
  const displayNotes = callId && notes.startsWith(prefix) ? notes.slice(prefix.length) : notes;
  return <section className="space-y-2 rounded-xl bg-slate-100/80 px-4 py-3 dark:bg-slate-800/80">
    <h3 className="flex items-center gap-2 font-semibold text-slate-900 dark:text-slate-100">
      <PhoneIncoming className="size-4 text-primary-600 dark:text-primary-300" aria-hidden /> Aokie call notes
    </h3>
    <p className="whitespace-pre-wrap">{displayNotes || 'No notes recorded. Check the details with the caller.'}</p>
    {transcript && !transcript.partial && reviewDetails?.(transcript.turns)}
    {transcript && <div className="max-h-64 overflow-y-auto overscroll-contain rounded-lg bg-white p-3 dark:bg-slate-900" tabIndex={0} aria-label="Call transcript" role="region">
      {transcript.partial && <p className="mb-2 text-xs font-medium">Only part of this call may be visible.</p>}
      <ol className="space-y-3">{transcript.turns.map((turn, i) => <li key={i}>
        <div className="text-xs font-semibold text-primary-700 dark:text-primary-300">{turn.speaker}{turn.corrected && ' · Corrected'}</div>
        <p className="whitespace-pre-wrap">{turn.text}</p>
      </li>)}</ol>
    </div>}
    {error && <p role="alert">{error} Review the call in Aokie.</p>}
    <div className="flex flex-wrap items-center gap-x-4">
      {callId && <Button size="sm" type="button" variant="secondary" isLoading={busy} aria-expanded={!!transcript}
        leftIcon={transcript ? <ChevronUp className="size-4" /> : <MessagesSquare className="size-4" />} onClick={() => void toggle()}>
        {transcript ? 'Hide transcript' : 'Read transcript'}
      </Button>}
      <Link className="inline-flex min-h-10 items-center gap-1 font-medium text-primary-700 hover:underline dark:text-primary-300"
        target="_blank" rel="noopener noreferrer" to={base + '/aokie'}>Front desk <ArrowUpRight className="size-4" aria-hidden /></Link>
    </div>
  </section>;
}

export function RequestRow({ name, summary, schedule, children }: {
  name: string; summary: string; schedule: string; children: ReactNode;
}) {
  return <li className="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 py-4 last:border-0 dark:border-slate-700">
    <div className="min-w-0 flex-1 basis-48 space-y-1">
      <h3 className="text-base font-semibold text-slate-900 dark:text-white">{name || 'Unknown caller'}</h3>
      <p className="flex items-center gap-2 text-sm font-medium text-primary-700 dark:text-primary-300">
        <Clock3 className="size-4 shrink-0" aria-hidden />{schedule}
      </p>
      <p className="line-clamp-2 text-slate-600 dark:text-slate-400">{summary}</p>
    </div>
    {children}
  </li>;
}

export function ReviewMessage({ children, error = false }: { children: ReactNode; error?: boolean }) {
  return <div role={error ? 'alert' : 'status'} className={'flex gap-2 rounded-xl p-3 text-sm ' + (error
    ? 'bg-red-50 text-red-800 dark:bg-red-950/50 dark:text-red-200'
    : 'bg-emerald-50 text-emerald-900 dark:bg-emerald-950/50 dark:text-emerald-200')}>
    {error ? <AlertCircle className="mt-0.5 size-4 shrink-0" aria-hidden /> : <CheckCircle2 className="mt-0.5 size-4 shrink-0" aria-hidden />}
    <div className="min-w-0">{children}</div>
  </div>;
}

export function RequestList({ children, heading, empty, more, offset, pageSize, refresh }: {
  children: ReactNode; heading: string; empty: string; more: boolean; offset: number; pageSize: number; refresh: (offset: number) => void;
}) {
  return <>
    <div className="flex items-center justify-between gap-2">
      <h3 className="font-semibold text-slate-900 dark:text-slate-100">{heading}</h3>
      <Button type="button" size="sm" variant="ghost" onClick={() => refresh(0)} leftIcon={<RefreshCw className="size-4" aria-hidden />}>Refresh</Button>
    </div>
    {empty ? <p className="rounded-xl border border-dashed border-slate-300 px-3 py-6 text-center dark:border-slate-700">{empty}</p> :
      <ul className="divide-y-0">{children}</ul>}
    {(offset > 0 || more) && <div className="flex items-center justify-between gap-2">
      <Button size="sm" variant="secondary" disabled={!offset} onClick={() => refresh(offset - pageSize)}>Previous</Button>
      <span>Page {1 + offset / pageSize}</span>
      <Button size="sm" variant="secondary" disabled={!more} onClick={() => refresh(offset + pageSize)}>Next</Button>
    </div>}
  </>;
}
