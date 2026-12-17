import { createRoot, type Root } from 'react-dom/client';
import { strToU8, zipSync } from 'fflate';
import { reviewAppArchive } from '../../lib/appImportReview';
import { AppEditorDialog, type InlineEditorControls } from './AppEditorDialog';
import { askStudioActions, studioVisibleText, type AppChatMessage, type StudioPartial } from './narratorStudioAI';
import type { EditorAgentProgress, EditorRunnerBridge } from './editorAgent';

type Json = Record<string, unknown>;
export type StudioRequest = (path: string, body: Json | undefined, signal: AbortSignal) => Promise<Json>;
export type StudioStatus = { open: boolean; projectId?: string; ready: boolean; canSave: boolean; saveCount: number; savedVersion?: number; error?: string; run?: EditorAgentProgress };
const object = (value: unknown): value is Json => value !== null && typeof value === 'object' && !Array.isArray(value);

/** All exports, including UTF-8 source modules and binary assets, travel with the current version. */
function archive(files: Json) {
  const entries: Record<string, Uint8Array> = Object.create(null);
  for (const [path, file] of Object.entries(files)) {
    if (typeof file === 'string') entries[path] = strToU8(file);
    else if (object(file) && typeof file.base64 === 'string') entries[path] = Uint8Array.from(atob(file.base64), c => c.charCodeAt(0));
    else throw new Error('Could not open project file ' + path + '.');
  }
  return zipSync(entries);
}

function unpack(bytes: Uint8Array) {
  const { files } = reviewAppArchive(bytes);
  const output: Record<string, string | {base64: string}> = Object.create(null);
  const decoder = new TextDecoder('utf-8', { fatal: true, ignoreBOM: true });
  for (const [path, data] of Object.entries(files)) {
    if (/\.(?:html?|css|[cm]?[jt]sx?|json|svg|txt|md|xml|webmanifest|map|py|logic|ui|sql|xdb)$/i.test(path) || /^(readme|notice|license)$/i.test(path)) {
      try { output[path] = decoder.decode(data); continue; } catch { /* Preserve non-UTF-8 files byte for byte. */ }
    }
    let binary = '';
    for (let i = 0; i < data.length; i += 8192) binary += String.fromCharCode(...data.subarray(i, i + 8192));
    output[path] = { base64: btoa(binary) };
  }
  return output;
}

function waitForJob(signal: AbortSignal): Promise<void> {
  return new Promise((resolve, reject) => {
    signal.throwIfAborted();
    const timer = window.setTimeout(() => { signal.removeEventListener('abort', cancel); resolve(); }, 450);
    function cancel() { clearTimeout(timer); reject(signal.reason); }
    signal.addEventListener('abort', cancel, { once: true });
  });
}

/** One admitted Narrator mount owns the editor, the visitor's project and the App AI request. */
export function createNarratorStudio(request: StudioRequest, panel: HTMLElement, onChange?: (status: StudioStatus) => void) {
  let status: StudioStatus = { open: false, ready: false, canSave: false, saveCount: 0 };
  let active: AbortController | undefined;
  let react: Root | undefined;
  let controls: InlineEditorControls | null = null;
  let unsaved: (() => Promise<boolean>) | undefined;
  let firstPromptKind: 'build' | 'edit' = 'edit';
  let steer: Parameters<EditorRunnerBridge['connected']>[0] | undefined;
  function close() {
    active?.abort(); active = undefined; steer = undefined;
    react?.unmount(); react = undefined;
    controls = null; unsaved = undefined;
    status = { ...status, open: false, ready: false, canSave: false };
    onChange?.(status);
  }
  function checkProject(id: unknown) {
    if (!active || id !== status.projectId) throw new Error('This designer project has closed.');
  }
  function checkIdle(id: unknown) {
    checkProject(id);
    if (!controls?.canSave) throw new Error('Wait for the designer to finish its current step.');
    return controls;
  }
  function checkMessage(messageId: unknown, text: unknown) {
    if (typeof messageId !== 'string' || !/^[A-Za-z0-9_-]{1,100}$/.test(messageId) || typeof text !== 'string' || !text.trim() || text.length > 8000) throw new Error('Use up to 8,000 characters for a designer message.');
    return { messageId, text: text.trim() };
  }
  return {
    status: () => ({ ...status }),
    close,
    async save(id: unknown) {
      await checkIdle(id).save();
      return { ...status };
    },
    async download(id: unknown) {
      await checkIdle(id).download();
      return { ...status };
    },
    async dismiss(id: unknown) {
      checkProject(id);
      const session = active;
      const dirty = status.ready && (!status.canSave || await unsaved?.().catch(() => true));
      if (session !== active) return { ...status };
      if (dirty && !window.confirm('Close the designer? Any running build will stop and edits since your last save will be discarded.')) return { ...status };
      close();
      return { ...status };
    },
    async prompt(id: unknown, messageId: unknown, text: unknown) {
      checkProject(id);
      const checked = checkMessage(messageId, text);
      if (!controls?.ready) throw new Error('The designer is still opening.');
      return controls.prompt(checked.messageId, checked.text, firstPromptKind);
    },
    async message(id: unknown, runId: unknown, messageId: unknown, text: unknown) {
      if (!active || !steer || id !== status.projectId || runId !== status.run?.runId || typeof runId !== 'string') throw new Error('This Studio run is no longer active.');
      const checked = checkMessage(messageId, text);
      return steer(runId, checked.messageId, checked.text);
    },
    async control(id: unknown, runId: unknown, command: unknown, questionId?: unknown) {
      checkProject(id);
      const run = status.run;
      if (!controls?.ready || !run || run.state === 'idle' || run.runId !== runId) throw new Error('This Studio run is no longer active.');
      if (command === 'stop' && ['running', 'waiting', 'paused'].includes(run.state)) return controls.control(run.runId, command);
      if (command === 'continue' && run.canContinue) return controls.control(run.runId, command);
      if ((command === 'confirm' || command === 'decline') && run.state === 'waiting' && run.confirm &&
          typeof questionId === 'string' && questionId === run.questionId) return controls.control(run.runId, command, questionId);
      throw new Error('This run has changed. Check its current status before trying again.');
    },
    async open(id: unknown, prompt?: unknown, kind?: unknown) {
      if (typeof id !== 'string' || !/^p_[0-9a-f]{20}$/.test(id)) throw new Error('Choose a saved Narrator project.');
      if (prompt !== undefined && (typeof prompt !== 'string' || prompt.length > 2000)) throw new Error('Use up to 2,000 characters for a Studio request.');
      if (kind !== undefined && kind !== 'build' && kind !== 'edit') throw new Error('Unknown Studio request type.');
      if (active) throw new Error('A project is already open in AI Studio.');
      active = new AbortController();
      const { signal } = active;
      status = { open: true, projectId: id, ready: false, canSave: false, saveCount: 0 };
      firstPromptKind = kind === 'build' ? 'build' : 'edit';
      try {
        const project = await request('/api/files?id=' + id, undefined, signal);
        signal.throwIfAborted();
        if (!object(project.files) || !Number.isInteger(project.version)) throw new Error('The project files or current version are missing.');
        const bundle = archive(project.files);
        let expectedVersion = project.version as number;
        let savedFiles: Json = project.files;
        const brief = typeof prompt === 'string' ? prompt.trim() : '';
        const conversationId = crypto.randomUUID();
        // A line keeps its ID through retries and across in-place saves of the same editor.
        type BuildReport = Pick<EditorAgentProgress, 'runId' | 'state' | 'role' | 'steps' | 'plan' | 'entries'>;
        type Line = { id: string; role: 'you' | 'narrator'; text: string; build?: BuildReport };
        const lines = new Map<string, Line>();
        const savedLines = new Set<string>();
        function record(key: string, role: Line['role'], text?: string, build?: BuildReport) {
          if (!text || lines.get(key)?.text === text) return;
          lines.set(key, { id: crypto.randomUUID(), role, text, ...(build ? {build} : {}) });
        }
        if (brief) record('brief', 'you', brief);
        let firstRun: string | undefined;
        const runner: EditorRunnerBridge = {
          connected(send) { if (!signal.aborted) steer = send; },
          progress(run) {
            if (signal.aborted) return;
            firstPromptKind = 'edit';
            firstRun ??= run.runId;
            if (!brief || firstRun !== run.runId) record(run.runId + ':prompt', 'you', run.prompt);
            for (const item of run.messages) record(run.runId + ':' + item.id, 'you', item.text);
            const reply = run.state === 'finished' ? run.summary
              : ['paused', 'failed', 'stopped'].includes(run.state) ? run.reason || 'The build ' + run.state + '.' : undefined;
            const build = run.state === 'finished' ? { runId: run.runId, state: run.state, role: run.role, steps: run.steps, plan: run.plan, entries: run.entries } : undefined;
            record(run.runId + ':reply', 'narrator', reply, build);
            status = { ...status, run };
            onChange?.(status);
          },
        };
        const pendingLines = () => [...lines.values()].filter(line => !savedLines.has(line.id));
        unsaved = async () => {
          if (pendingLines().length || !controls) return true;
          const draft = unpack(await controls.draft());
          return Object.keys(draft).length !== Object.keys(savedFiles).length ||
            Object.keys(draft).some(path => JSON.stringify(draft[path]) !== JSON.stringify(savedFiles[path]));
        };
        async function ask(messages: AppChatMessage[], stop: AbortSignal, partial?: StudioPartial) {
          const live = AbortSignal.any([signal, stop]);
          const job = await request('/api/studio/ai', { projectId: id, messages, requestId: crypto.randomUUID() }, live);
          if (typeof job.id !== 'string' || !job.id) throw new Error('FormLogic did not return an AI request ID.');
          const url = '/api/studio/ai?projectId=' + id + '&id=' + encodeURIComponent(job.id);
          let previous = '';
          try {
            for (;;) {
              await waitForJob(live);
              const result = await request(url, undefined, live);
              if (result.state === 'done' && typeof result.text === 'string') return result.text;
              if (result.state !== 'pending') throw new Error(typeof result.error === 'string' ? result.error : 'FormLogic could not answer the Studio request.');
              if (partial && typeof result.partial === 'string' && result.partial !== previous) {
                previous = result.partial;
                partial(previous);
              }
            }
          } finally {
            if (live.aborted) void request('/api/studio/ai/cancel', { projectId: id, id: job.id }, AbortSignal.timeout(5000)).catch(() => {});
          }
        }
        react = createRoot(panel);
        react.render(<AppEditorDialog kind="studio" name={String(project.name || 'Narrator project')} bundle={bundle}
          inline={value => {
            if (signal.aborted) return;
            controls = value;
            if (status.ready === !!value?.ready && status.canSave === !!value?.canSave) return;
            status = { ...status, ready: !!value?.ready, canSave: !!value?.canSave };
            onChange?.(status);
          }}
          brief={brief ? {prompt: brief, kind: kind === 'build' ? 'build' : 'edit'} : undefined}
          applyLabel="Save to Narrator" onClose={close} runner={runner}
          projectAI={{ label: 'Narrator · FormLogic App AI',
            ask: (messages, stop, partial) => ask(messages, stop, partial && (v => partial(studioVisibleText(v)))),
            askTools: (req, stop, partial) => askStudioActions(req, stop, ask, partial) }}
          onApply={async bytes => {
            signal.throwIfAborted();
            const files = unpack(bytes);
            if (Object.keys(files).length > 512 || new TextEncoder().encode(JSON.stringify(files)).length > 1900000) {
              throw new Error('Narrator can save up to 512 files and 1.9 MB. You can download the full project from Studio.');
            }
            const pending = pendingLines();
            // Each request can carry sixty chat lines. A later batch can be retried with
            // the confirmed file version and the original line IDs if its response was lost.
            for (let start = 0; start < Math.max(1, pending.length); start += 60) {
              const conversation = pending.slice(start, start + 60);
              const result = await request('/api/studio/save', { projectId: id, expectedVersion, files, conversationId, conversation }, signal);
              signal.throwIfAborted();
              if (!object(result.project) || result.project.id !== id || typeof result.project.version !== 'number') throw new Error('FormLogic did not confirm the saved project version.');
              expectedVersion = result.project.version;
              savedFiles = files;
              for (const line of conversation) savedLines.add(line.id);
            }
            status = { ...status, savedVersion: expectedVersion, saveCount: status.saveCount + 1 };
            onChange?.(status);
          }} />);
        return { ...status };
      } catch (error) {
        if (!signal.aborted) { status.error = error instanceof Error ? error.message : 'AI Studio could not open.'; close(); }
        throw error;
      }
    },
  };
}
