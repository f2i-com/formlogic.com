import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { editorBundle } from '../../lib/appEditorArchive';
import { downloadProjectZip } from '../../lib/downloadProjectZip';
import { editorAiLabel, resolveDefaultLlm, resolveDefaultLlmTools, TOOLS_UNSUPPORTED } from '../../client-runtime/flows/aiDefault';
import { EDITOR_AI_LIMITS, EDITOR_AI_TOOLS_VERSION, validateEditorAiToolRequest, type EditorAiReply, type EditorAiToolRequest } from '../../client-runtime/flows/aiToolCalls';
import { EDITOR_BRIDGE_PROTOCOL } from '../../lib/softn/protocol';
import { getZippWasmBytes, hostZippFiles } from '../../lib/formlogic/zipp-bytes';
import { editorTakesEngine, editorTakesSiteZipp } from './editorEngine';
import { ArrowLeft, Check, Copy, Download, Loader2, Sparkles } from 'lucide-react';
import { Button } from '../ui/Button';
import { EDITOR_AGENT_RUNS_VERSION, readAgentProgress, readAgentStatus, type EditorAgentStatus, type EditorBrief, type EditorRunnerBridge, type EditorRunCommand } from './editorAgent';

export type AppEditorKind = 'builder' | 'studio';

export interface InlineEditorControls {
  ready: boolean;
  canSave: boolean;
  save(): Promise<void>;
  download(): Promise<void>;
  draft(): Promise<Uint8Array>;
  prompt(messageId: string, text: string, kind: 'build' | 'edit'): Promise<unknown>;
  control(runId: string, command: EditorRunCommand, questionId?: string): Promise<unknown>;
}

/** Editor changes return to the owner's draft. Publishing still uses version-checked hosting APIs. */
export function AppEditorDialog({ kind, name, bundle, onApply, onClose, brief, preview = false, applyLabel = 'Review changes', projectAI, runner, inline }: {
  kind: AppEditorKind; name: string; bundle: Uint8Array;
  onApply: (bytes: Uint8Array) => Promise<void>; onClose: () => void;
  /** Studio only: what its agent should build or change as soon as the app opens. */
  brief?: EditorBrief;
  /** The label of the action that returns the editor's changes. */
  applyLabel?: string;
  preview?: boolean;
  runner?: EditorRunnerBridge;
  inline?: (controls: InlineEditorControls | null) => void;
  /** Public projects can carry Studio requests through their own admitted FormLogic App AI. */
  projectAI?: {
    label: string;
    ask: (messages: {role: string; content: string}[], signal: AbortSignal, partial?: (text: string) => void) => Promise<string>;
    askTools?: (request: EditorAiToolRequest, signal: AbortSignal, partial?: (text: string) => void) => Promise<EditorAiReply>;
  };
}) {
  const frame = useRef<HTMLIFrameElement>(null);
  const port = useRef<MessagePort | null>(null);
  const pending = useRef(new Map<string, { resolve(value: unknown): void; reject(error: Error): void; timer: ReturnType<typeof setTimeout> }>());
  const lock = useRef(false);
  const [ready, setReady] = useState(false);
  const [busy, setBusy] = useState(false);
  const [canExportZip, setCanExportZip] = useState(false);
  const [downloading, setDownloading] = useState(false);
  const [aiPending, setAiPending] = useState(false);
  const [liveChat, setLiveChat] = useState(false);
  // Where Studio's agent is, from an editor that reports it (agentRuns); null from one that does not.
  const [agent, setAgent] = useState<EditorAgentStatus | null>(null);
  // A brief this editor cannot take (it is older than agentRuns): shown for the owner to paste in.
  const [briefToPaste, setBriefToPaste] = useState<string | null>(null);
  const [showRequest, setShowRequest] = useState(false);
  const [copied, setCopied] = useState(false);
  const agentWorking = agent?.state === 'running';
  const [error, setError] = useState('');
  // Audit SN-04: a save the editor requested is acknowledged back over the
  // port only after the draft was actually taken (or with the failure reason),
  // so the editor never shows "saved" for a request this side dropped.
  const applyRef = useRef<(saveId?: string) => void>(() => {});
  function request(method: string, data: Record<string, unknown> = {}): Promise<unknown> {
    if (!port.current) return Promise.reject(new Error('The editor is not connected.'));
    const id = crypto.randomUUID();
    return new Promise((resolve, reject) => {
      const timer = setTimeout(() => { pending.current.delete(id); reject(new Error('The editor did not respond. Your project remains unchanged.')); }, 45000);
      pending.current.set(id, { resolve, reject, timer });
      port.current!.postMessage({ id, method, ...data });
    });
  }
  function acknowledgeSave(saveId: string | undefined, ok: boolean, error?: string) {
    if (!saveId || !port.current) return;
    try { port.current.postMessage({ kind: 'save-result', id: saveId, ok, ...(ok ? {} : { error }) }); } catch { /* the port is already gone; the editor's own timeout reports it */ }
  }
  async function projectBytes(options: { saveHandDraft?: true } = {}) {
    const bytes = await request('export', options);
    if (!(bytes instanceof Uint8Array) || bytes.byteLength > 80 * 1024 * 1024) throw new Error('The editor returned an invalid project.');
    return bytes;
  }
  async function download() {
    if (lock.current) throw new Error('Another designer action is in progress.');
    lock.current = true;
    setDownloading(true);
    setError('');
    try { downloadProjectZip(await projectBytes(), name); }
    catch (reason) { setError(reason instanceof Error ? reason.message : 'The project ZIP could not be downloaded.'); throw reason; }
    finally { lock.current = false; setDownloading(false); }
  }
  async function apply(saveId?: string) {
    if (!ready || aiPending || agentWorking || lock.current) {
      const message = !ready ? 'The editor is not connected to FormLogic yet.' : lock.current ? 'A previous save is still being applied.' : 'AI is still editing the draft; wait for it to finish.';
      acknowledgeSave(saveId, false, message);
      throw new Error(message);
    }
    lock.current = true; setBusy(true); setError('');
    try {
      await onApply(await projectBytes(inline ? { saveHandDraft: true } : {}));
      acknowledgeSave(saveId, true);
      if (!inline) onClose();
    } catch (reason) {
      const message = reason instanceof Error ? reason.message : 'Could not return your changes.';
      acknowledgeSave(saveId, false, message);
      setError(message);
      throw new Error(message, { cause: reason });
    }
    finally { lock.current = false; setBusy(false); }
  }
  useLayoutEffect(() => {
    applyRef.current = (saveId?: string) => { void apply(saveId).catch(() => {}); };
    inline?.({
      ready, canSave: ready && !busy && !downloading && !aiPending && !agentWorking,
      save: apply, download, draft: projectBytes,
      prompt: (messageId, text, kind) => request('agent-prompt', { messageId, text, kind }),
      control: (runId, command, questionId) => request('agent-control', { runId, command, questionId }),
    });
  });
  useEffect(() => {
    const previous = document.body.style.overflow;
    if (!inline) document.body.style.overflow = 'hidden';
    const queue = pending.current;
    let disposed = false;
    const aiRequests = new Map<string, AbortController>();
    const receive = (event: MessageEvent) => {
      if (event.source !== frame.current?.contentWindow || event.origin !== location.origin || event.data?.kind !== 'formlogic-editor-ready' || event.data?.protocol !== EDITOR_BRIDGE_PROTOCOL || port.current) return;
      setCanExportZip(event.data.projectZip === true);
      // Native tool calls (`aiTools`) are an optional capability on top of the bridge:
      // offered back only to an editor that announced it, so an older editor sees
      // exactly the handshake and the text-only requests it always did.
      const aiTools = (!projectAI || !!projectAI.askTools) && kind === 'studio' && Number.isInteger(event.data.aiTools) && event.data.aiTools >= EDITOR_AI_TOOLS_VERSION;
      // agentRuns, likewise: a brief and status reports only with a Studio that announced them.
      // Only a connected runner consumes streaming progress and in-run messages.
      const supportedRuns = inline ? EDITOR_AGENT_RUNS_VERSION : runner ? 2 : 1;
      const agentRuns = kind === 'studio' && Number.isInteger(event.data.agentRuns) && event.data.agentRuns > 0
        ? Math.min(supportedRuns, event.data.agentRuns) : 0;
      setLiveChat(agentRuns >= 2);
      const channel = new MessageChannel();
      port.current = channel.port1;
      channel.port1.onmessage = ({ data }) => {
        if (data?.kind === 'agent-status') { const status = agentRuns ? readAgentStatus(data) : null; if (status && !disposed) setAgent(status); return; }
        if (data?.kind === 'agent-progress') {
          const progress = agentRuns >= 2 && runner && !disposed ? readAgentProgress(data) : null;
          if (progress) runner?.progress(progress);
          return;
        }
        if (data?.kind === 'ai-cancel' && typeof data.id === 'string') { aiRequests.get(data.id)?.abort(); aiRequests.delete(data.id); setAiPending(false); return; }
        if (data?.kind === 'ai-request' && typeof data.id === 'string') {
          const finishRequest = () => {
            if (aiRequests.delete(data.id) && !disposed) setAiPending(aiRequests.size > 0);
          };
          const reply = (ok: boolean, value: unknown, code?: string) => {
            finishRequest();
            if (!disposed) channel.port1.postMessage({ kind: 'ai-response', id: data.id, ok, ...(ok ? { value } : { error: value, ...(code ? { code } : {}) }) });
          };
          let previous = '';
          const partial = agentRuns >= 2 ? (text: string) => {
            if (disposed || !aiRequests.has(data.id) || text === previous) return;
            previous = text;
            channel.port1.postMessage({ kind: 'ai-delta', id: data.id, text: text.slice(-8000) });
          } : undefined;
          const structured = data.aiTools !== undefined;
          const bridgeErrorCode = (code: string | undefined): string | undefined => {
            switch (code) {
              case TOOLS_UNSUPPORTED:
                return TOOLS_UNSUPPORTED;
              case 'reasoning_only':
                return 'reasoning-only';
              case 'output_limit':
                return 'output-truncated';
              case 'content_refused':
                return 'refused';
              case 'transport':
              case 'desktop_offline':
              case 'connector_unavailable':
              case 'uncertain':
              case 'connector_uncertain':
                return 'network';
              case 'expired':
              case 'timeout':
                return 'timeout';
              case 'rate_limited':
                return 'rate-limited';
              default:
                return undefined;
            }
          };
          let ask: (signal: AbortSignal) => Promise<void>;
          if (!structured) {
            // The text request every editor version sends (with optional maxOutputTokens).
            if (kind !== 'studio' || aiRequests.size || !Array.isArray(data.messages) || data.messages.length > EDITOR_AI_LIMITS.maxMessages || !data.messages.every((m: { role?: unknown; content?: unknown }) => ['system', 'user', 'assistant'].includes(String(m?.role)) && typeof m?.content === 'string') || JSON.stringify(data.messages).length > 1000000) {
              reply(false, 'AI is busy or the request is too large.'); return;
            }
            const maxOutputTokens =
              typeof data.maxOutputTokens === 'number' &&
              Number.isInteger(data.maxOutputTokens) &&
              data.maxOutputTokens >= 1 &&
              data.maxOutputTokens <= EDITOR_AI_LIMITS.maxOutputTokens
                ? data.maxOutputTokens
                : undefined;
            ask = projectAI ? signal => projectAI.ask(data.messages, signal, partial).then(text => {
              if (!signal.aborted) reply(true, text);
            }) : signal => resolveDefaultLlm({ messages: data.messages, signal, editor: true, ...(maxOutputTokens !== undefined ? { maxOutputTokens } : {}) }).then(result => {
              if (signal.aborted) return;
              if (result.ok) reply(true, result.data.content);
              else reply(false, result.error.message, bridgeErrorCode(result.error.code));
            });
          } else {
            if (kind !== 'studio' || aiRequests.size) { reply(false, 'AI is busy or the request is too large.'); return; }
            if (!aiTools) { reply(false, 'FormLogic did not offer AI tool calls to this editor.', TOOLS_UNSUPPORTED); return; }
            const checked = validateEditorAiToolRequest(data);
            if (!checked.ok) { reply(false, checked.error); return; }
            const askProject = projectAI?.askTools;
            ask = askProject ? signal => askProject(checked.request, signal, partial).then(result => {
              if (!signal.aborted) reply(true, result);
            }) : signal => resolveDefaultLlmTools({ ...checked.request, signal }).then(result => {
              if (signal.aborted) return;
              if (result.ok) {
                const { text, toolCalls, stopReason, usage } = result.data;
                reply(true, { text, toolCalls, stopReason, ...(usage ? { usage } : {}) });
              } else reply(false, result.error.message, bridgeErrorCode(result.error.code));
            });
          }
          const controller = new AbortController(); aiRequests.set(data.id, controller); setAiPending(true);
          void ask(controller.signal).catch(error => reply(false, error instanceof Error ? error.message : 'Could not contact your AI provider.')).finally(finishRequest);
          return;
        }
        if (data?.kind === 'save-requested') { applyRef.current(typeof data.id === 'string' ? data.id : undefined); return; }
        const waiting = queue.get(data?.id);
        if (!waiting) return;
        clearTimeout(waiting.timer); queue.delete(data.id);
        if (data.ok) waiting.resolve(data.value);
        else waiting.reject(new Error(typeof data.error === 'string' ? data.error : 'Editor operation failed.'));
      };
      channel.port1.start();
      const target = frame.current!.contentWindow!;
      // An editor that takes this page's engine waits for it, so it is sent with the connection;
      // a download that fails is said here, where the editor could only say it has no engine.
      const takesEngine = editorTakesEngine(event.data);
      const siteZipp = editorTakesSiteZipp(event.data);
      const sendBrief = !!brief && agentRuns;
      if (brief && kind === 'studio' && !agentRuns) setBriefToPaste(brief.prompt);
      void (async () => {
        const zippWasm = takesEngine ? await getZippWasmBytes() : null;
        if (disposed) return;
        // Cloned, never transferred: the page keeps its copy for the app frame and the next editor.
        // With an editor that runs the site's own ZIPP, the glue of the ZIPP those bytes are.
        const site = siteZipp ? hostZippFiles() : null;
        target.postMessage({ kind: 'formlogic-editor-connect', protocol: EDITOR_BRIDGE_PROTOCOL, ...(aiTools ? { aiTools: EDITOR_AI_TOOLS_VERSION } : {}), ...(agentRuns ? { agentRuns } : {}), ...(zippWasm ? { zippWasm, ...(site ? { zippGlue: site.glue, ...(site.torch ? { zippTorch: site.torch } : {}) } : {}) } : {}) }, location.origin, [channel.port2]);
        // Studio is told which AI answers its requests (`aiLabel`, SoftN v0.0.29 on): it showed
        // "FormLogic default" and a local server's address, so the person's AI looked unused. An
        // editor before it ignores the key; the Builder has no AI and is not sent one.
        const aiLabel = kind === 'studio' ? projectAI?.label ?? await editorAiLabel() : null;
        if (disposed) return;
        await request('open', { bytes: editorBundle(bundle), name, theme: !inline && document.documentElement.classList.contains("dark") ? "dark" : "light", saveLabel: applyLabel, ...(preview ? { preview: true } : {}), ...(aiLabel ? { aiLabel } : {}), ...(sendBrief ? { brief } : {}) });
        if (!disposed) {
          if (runner && agentRuns >= 2) runner.connected((runId, messageId, text) => request('agent-message', {runId, messageId, text}));
          setReady(true);
        }
      })().catch(reason => { if (!disposed) setError(reason instanceof Error ? reason.message : 'The editor could not open this app.'); });

    };
    window.addEventListener('message', receive);
    const timer = setTimeout(() => { if (!port.current && !disposed) setError('The editor could not load. Check that the editor assets are installed on this server.'); }, 25000);
    const beforeUnload = (event: BeforeUnloadEvent) => { event.preventDefault(); event.returnValue = ''; };
    window.addEventListener('beforeunload', beforeUnload);
    return () => {
      disposed = true;
      if (inline) inline(null);
      else document.body.style.overflow = previous;
      window.removeEventListener('message', receive); window.removeEventListener('beforeunload', beforeUnload); clearTimeout(timer);
      for (const controller of aiRequests.values()) controller.abort(); aiRequests.clear();
      port.current?.close(); port.current = null;
      for (const waiting of queue.values()) { clearTimeout(waiting.timer); waiting.reject(new Error('Editor closed.')); } queue.clear();
    };
    // This dialog owns one immutable opening snapshot for its entire session.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);
  const content = <div role={inline ? 'region' : 'dialog'} aria-modal={inline ? undefined : true} aria-label={inline ? 'Narrator project designer' : kind === 'builder' ? 'Visual Builder' : 'AI Studio'} className={`${inline ? 'h-full w-full min-h-0 overflow-hidden' : 'fixed inset-0 z-[1000] h-dvh'} flex flex-col bg-white text-slate-900 dark:bg-slate-950 dark:text-white`}>
    {!inline && <header className="grid shrink-0 grid-cols-[auto_minmax(0,1fr)_auto] items-center gap-x-2 gap-y-1 border-b border-slate-200 px-2 py-2 dark:border-slate-700 sm:gap-x-4 sm:px-5">
      <Button variant="ghost" title="Back to app" className="size-11 px-0 sm:w-auto sm:px-3" disabled={busy} onClick={() => {
        if (!ready || window.confirm(agentWorking ? 'The AI is still building your app. Leave now and the work it has done so far is lost.' : `Return without applying editor changes? Use “${applyLabel}” to keep your work.`)) onClose();
      }}>
        <ArrowLeft className="size-4" aria-hidden="true" /><span className="sr-only sm:not-sr-only sm:ml-2">Back</span>
      </Button>
      <h2 className="min-w-0 leading-tight">
        <span className="block truncate text-xs font-medium text-slate-500 dark:text-slate-400">{kind === 'builder' ? 'Visual Builder' : 'AI Studio'}</span>
        <span className="block truncate text-sm font-semibold" title={name}>{name}</span>
      </h2>
      <div className="flex shrink-0 items-center gap-1 sm:gap-2">
        {!canExportZip && <Button variant="ghost" aria-label="Download project ZIP" title="Download this draft as a ZIP"
          disabled={!ready || busy || downloading || aiPending || agentWorking} isLoading={downloading} onClick={() => void download().catch(() => {})}>
          <Download className="size-4" aria-hidden="true" /><span className="ml-2 hidden sm:inline">Download ZIP</span>
        </Button>}
        <Button disabled={!ready || busy || downloading || aiPending || agentWorking} isLoading={busy} onClick={() => void apply().catch(() => {})} leftIcon={<Check className="h-4 w-4" />}>{applyLabel}</Button>
      </div>
      {!projectAI && <p className="col-span-3 px-1 text-xs text-slate-600 dark:text-slate-400 sm:col-span-2 sm:col-start-2 sm:px-0">Preview the frontend here. Test the backend in your hosted app.</p>}
    </header>}
    {!inline && (agent ? <AgentStatusBar status={agent} applyLabel={applyLabel} edit={brief?.kind === 'edit'} liveChat={liveChat} /> : aiPending && <p role="status" className="border-b border-slate-200 px-4 py-2 text-sm dark:border-slate-700">{liveChat ? 'AI is editing your draft. You can message the build in Studio.' : 'AI is editing your draft.'}</p>)}
    {briefToPaste && <div role="note" className="flex flex-wrap items-center gap-3 border-b border-primary-200 bg-primary-50 px-4 py-2 text-sm text-primary-900 dark:border-primary-500/30 dark:bg-primary-950/40 dark:text-primary-100">
      <span className="min-w-0 flex-1">This version of AI Studio does not start from a request yet: paste yours into its AI chat. <span className="text-primary-700 dark:text-primary-300">“{briefToPaste.length > 140 ? `${briefToPaste.slice(0, 140)}…` : briefToPaste}”</span></span>
      <Button size="sm" variant="secondary" leftIcon={<Copy className="h-4 w-4" />} onClick={() => {
        // No clipboard (a plain-http address) or a refusal: the whole request is shown to copy by hand.
        if (!navigator.clipboard) { setCopied(false); setShowRequest(true); return; }
        void navigator.clipboard.writeText(briefToPaste).then(() => setCopied(true), () => { setCopied(false); setShowRequest(true); });
      }}>{copied ? 'Copied' : 'Copy request'}</Button>
      {showRequest && <textarea readOnly aria-label="Your request" value={briefToPaste} rows={3} onFocus={event => event.currentTarget.select()} className="basis-full rounded-lg border border-primary-200 bg-white p-2 text-sm text-slate-800 dark:border-primary-500/30 dark:bg-slate-900 dark:text-slate-100" />}
      <Button size="sm" variant="ghost" onClick={() => setBriefToPaste(null)}>Dismiss</Button>
    </div>}
    {error && <p role="alert" className="border-b border-red-200 bg-red-50 p-3 text-sm text-red-700 dark:border-red-900 dark:bg-red-950 dark:text-red-200">{error}</p>}
    <div className="relative min-h-0 flex-1">{!ready && !error && <p role="status" className="absolute inset-0 z-10 flex items-center justify-center bg-white dark:bg-slate-950">{brief && kind === 'studio' ? 'Opening AI Studio…' : 'Opening your app…'}</p>}{busy && <div className="absolute inset-0 z-10 bg-white/50 dark:bg-slate-950/50" />}
      <iframe ref={frame} title={kind === 'builder' ? 'App visual editor' : 'App AI editor'} src={`/app-editors/${kind}/index.html?formlogicEditor=1&webContainers=1${inline ? '&narratorInline=1' : ''}`} className="h-full w-full border-0" />
    </div>
  </div>;
  return inline ? content : createPortal(content, document.body);
}

/** What Studio's agent is doing, above the editor: working, waiting on the person, or done. */
function AgentStatusBar({ status, applyLabel, edit = false, liveChat }: { status: EditorAgentStatus; applyLabel: string; edit?: boolean; liveChat: boolean }) {
  const tone = status.state === 'failed' || status.state === 'stopped' || status.state === 'paused'
    ? 'border-amber-200 bg-amber-50 text-amber-900 dark:border-amber-500/30 dark:bg-amber-950/40 dark:text-amber-100'
    : status.state === 'finished' ? 'border-emerald-200 bg-emerald-50 text-emerald-900 dark:border-emerald-500/30 dark:bg-emerald-950/40 dark:text-emerald-100'
    : 'border-primary-200 bg-primary-50 text-primary-900 dark:border-primary-500/30 dark:bg-primary-950/40 dark:text-primary-100';
  const message = (() => {
    switch (status.state) {
      case 'running': return <>{edit ? 'AI Studio is making your change' : 'AI Studio is building your app'}{status.step ? <>: <span className="font-medium">{status.step}</span></> : '…'} {liveChat ? 'You can message the build in Studio.' : 'Follow the changes in Preview.'}</>;
      case 'waiting': return <>AI Studio has a question for you in its chat.</>;
      case 'paused': return <>The AI paused{status.reason ? `: ${status.reason}` : '.'} Resume it in Studio&apos;s chat.</>;
      case 'stopped': return <>The AI stopped. What it wrote so far is in the editor; choose “{applyLabel}” to keep it.</>;
      case 'failed': return <>The AI could not finish{status.reason ? `: ${status.reason}` : '.'} What it wrote so far is in the editor.</>;
      case 'finished': return <>Done{status.summary ? `: ${status.summary}` : '.'} Choose “{applyLabel}” to keep it.</>;
      default: return null;
    }
  })();
  if (!message) return null;
  return <p role="status" aria-live="polite" className={`flex items-start gap-2 border-b px-4 py-2 text-sm ${tone}`}>
    {status.state === 'running' ? <Loader2 className="mt-0.5 h-4 w-4 shrink-0 animate-spin" aria-hidden="true" /> : <Sparkles className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />}
    <span className="min-w-0">{message}</span>
  </p>;
}
