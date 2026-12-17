// @vitest-environment jsdom
/**
 * The bridge's `agentRuns` capability on FormLogic's side: a Studio that announced it is sent
 * the person's request with the app and connected with agentRuns; its status reports drive the
 * dialog (what the AI is doing, "review" held while it builds, what it did). A Studio from before
 * agentRuns is never sent a brief: the request is shown for the owner to paste instead.
 */
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('../../client-runtime/flows/aiDefault', () => ({ resolveDefaultLlm: vi.fn(), resolveDefaultLlmTools: vi.fn(), editorAiLabel: vi.fn(async () => null), TOOLS_UNSUPPORTED: 'tools-unsupported' }));
vi.mock('fflate', () => ({
  unzipSync: () => ({ 'manifest.json': new TextEncoder().encode('{"name":"App","files":{}}') }),
  zipSync: () => new Uint8Array([1, 2, 3]),
  strFromU8: (bytes: Uint8Array) => new TextDecoder().decode(bytes),
  strToU8: (text: string) => new TextEncoder().encode(text),
}));
import { AppEditorDialog, type InlineEditorControls } from './AppEditorDialog';
import { readAgentStatus, type EditorBrief, type EditorRunnerBridge } from './editorAgent';

(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;
let root: Root | undefined;
let container: HTMLDivElement;
const channels: Array<{ port1: { postMessage: ReturnType<typeof vi.fn>; close: () => void; start: () => void; onmessage: ((e: { data: unknown }) => void) | null } }> = [];

beforeEach(() => {
  channels.length = 0;
  vi.stubGlobal('MessageChannel', class {
    port1 = { postMessage: vi.fn(), close: vi.fn(), start: vi.fn(), onmessage: null as ((e: { data: unknown }) => void) | null };
    port2 = { postMessage: vi.fn(), close: vi.fn(), start: vi.fn(), onmessage: null };
    constructor() { channels.push(this); }
  });
  container = document.createElement('div');
  document.body.append(container);
});
afterEach(async () => {
  await act(async () => root?.unmount());
  root = undefined;
  container.remove();
  vi.unstubAllGlobals();
});

async function mount({ brief, agentRuns, runner, projectAI, inline, onApply = async () => {}, onClose = () => {} }: {
  brief?: EditorBrief; agentRuns?: number; runner?: EditorRunnerBridge; projectAI?: Parameters<typeof AppEditorDialog>[0]['projectAI'];
  inline?: (controls: InlineEditorControls | null) => void; onApply?: (bytes: Uint8Array) => Promise<void>; onClose?: () => void;
}) {
  root = createRoot(container);
  await act(async () => root!.render(<AppEditorDialog kind="studio" name="Recipes" bundle={new Uint8Array([9])} brief={brief} runner={runner} projectAI={projectAI} inline={inline} applyLabel="Save changes" onApply={onApply} onClose={onClose} />));
  const iframe = document.body.querySelector('iframe')!;
  const toFrame = vi.spyOn(iframe.contentWindow!, 'postMessage').mockImplementation(() => undefined);
  const ready = { kind: 'formlogic-editor-ready', protocol: 1, aiTools: 1, ...(agentRuns !== undefined ? { agentRuns } : {}) };
  await act(async () => { window.dispatchEvent(new MessageEvent('message', { data: ready, origin: location.origin, source: iframe.contentWindow })); });
  const port = channels[0].port1;
  const sent = () => port.postMessage.mock.calls.map(call => call[0] as Record<string, unknown>);
  const editorSays = async (data: unknown) => { await act(async () => { port.onmessage?.({ data }); }); };
  const open = async () => { const request = sent().find(m => m.method === 'open')!; await editorSays({ id: request.id, ok: true, value: { opened: true } }); return request; };
  const connect = () => toFrame.mock.calls.map(call => call[0] as Record<string, unknown>).find(m => m.kind === 'formlogic-editor-connect');
  const apply = () => [...document.body.querySelectorAll('button')].find(b => b.textContent?.includes('Save changes')) as HTMLButtonElement;
  const status = () => document.body.querySelector('[role="status"][aria-live="polite"]')?.textContent ?? '';
  return { sent, editorSays, open, connect, apply, status };
}

const BRIEF: EditorBrief = { prompt: 'Build a recipe box with favourites.', kind: 'build' };

it('keeps the inline frame and its run mounted across a save and accepts the next prompt in the same frame', async () => {
  const onApply = vi.fn(async () => {}), onClose = vi.fn();
  let controls: InlineEditorControls | null = null;
  const before = document.body.style.overflow;
  const { open, sent, editorSays, connect } = await mount({ agentRuns: 3, inline: value => { controls = value; }, onApply, onClose });
  expect(connect()).toMatchObject({ agentRuns: 3 });
  const iframe = container.querySelector('iframe')!;
  expect(new URL(iframe.src).searchParams.get('narratorInline')).toBe('1');
  expect(container.querySelector('[aria-label="Narrator project designer"]')).toBeTruthy();
  expect(document.querySelector('[role=dialog]')).toBeNull();
  expect(document.body.style.overflow).toBe(before);
  expect((await open()).theme).toBe('light');
  expect(controls!.canSave).toBe(true);
  let pending!: Promise<void>;
  await act(async () => { pending = controls!.save(); });
  const exported = sent().find(m => m.method === 'export')!;
  expect(exported.saveHandDraft).toBe(true);
  const bytes = new Uint8Array([1, 2, 3]);
  await editorSays({ id: exported.id, ok: true, value: bytes });
  await pending;
  expect(onApply).toHaveBeenCalledWith(bytes);
  expect(onClose).not.toHaveBeenCalled();
  expect(container.querySelector('iframe')).toBe(iframe);
  const draft = controls!.draft();
  const inspected = sent().at(-1)!;
  expect(inspected.method).toBe('export');
  expect(inspected).not.toHaveProperty('saveHandDraft');
  await editorSays({ id: inspected.id, ok: true, value: bytes });
  await expect(draft).resolves.toEqual(bytes);
  const next = controls!.prompt('next', 'Add a second page', 'edit');
  const command = sent().at(-1)!;
  expect(command).toMatchObject({ method: 'agent-prompt', messageId: 'next', text: 'Add a second page', kind: 'edit' });
  await editorSays({ id: command.id, ok: true, value: { accepted: true, runId: 'second' } });
  await expect(next).resolves.toEqual({ accepted: true, runId: 'second' });
  const decision = controls!.control('second', 'decline', 'shown-question');
  const controlRequest = sent().at(-1)!;
  expect(controlRequest).toMatchObject({ method: 'agent-control', runId: 'second', command: 'decline', questionId: 'shown-question' });
  await editorSays({ id: controlRequest.id, ok: true, value: { accepted: true } });
  await expect(decision).resolves.toEqual({ accepted: true });
});

describe('a Studio that announced agentRuns', () => {
  it('keeps the standard dialog on status reports when it has no runner chat', async () => {
    const { connect } = await mount({ agentRuns: 3 });
    expect(connect()).toMatchObject({ agentRuns: 1 });
  });

  it('is connected with agentRuns and sent the request with the app', async () => {
    const { connect, open } = await mount({ brief: BRIEF, agentRuns: 1 });
    expect(connect()).toMatchObject({ kind: 'formlogic-editor-connect', protocol: 1, aiTools: 1, agentRuns: 1 });
    const opened = await open();
    expect(opened.brief).toEqual(BRIEF);
    // The editor's own save button takes this dialog's name for it.
    expect(opened.saveLabel).toBe('Save changes');
    expect(document.body.textContent).not.toContain('paste yours');
  });

  it('shows what the AI is doing, holds the save while it builds, and says what it did', async () => {
    const { editorSays, open, apply, status } = await mount({ brief: BRIEF, agentRuns: 1 });
    await open();
    expect(apply().disabled).toBe(false);
    await editorSays({ kind: 'agent-status', state: 'running', step: 'Checking the app…' });
    expect(status()).toContain('AI Studio is building your app: Checking the app…');
    expect(apply().disabled).toBe(true);
    await editorSays({ kind: 'agent-status', state: 'finished', summary: 'Built a recipe box with favourites.' });
    expect(status()).toContain('Done: Built a recipe box with favourites.');
    expect(status()).toContain('Save changes');
    expect(apply().disabled).toBe(false);
  });

  it('ignores a status that is not one', async () => {
    const { editorSays, open, status } = await mount({ agentRuns: 1 });
    await open();
    await editorSays({ kind: 'agent-status', state: 'celebrating' });
    expect(status()).toBe('');
  });
  it('streams one live reply, reports the running plan, and delivers a message to the same run while AI is busy', async () => {
    let stream: ((text: string) => void) | undefined;
    let finish!: (text: string) => void;
    const progress = vi.fn();
    const connected = vi.fn<EditorRunnerBridge['connected']>();
    const { connect, editorSays, open, sent } = await mount({ brief: BRIEF, agentRuns: 99,
      runner: { connected, progress }, projectAI: { label:'Project AI', ask: (_, __, partial) => {
        stream = partial;
        return new Promise<string>(resolve => { finish = resolve; });
      } },
    });
    expect(connect()).toMatchObject({agentRuns: 2});
    await open();
    await editorSays({kind:'agent-progress', runId:'first', state:'running', role:'planner', plan:[{text:'Layout',status:'active'}]});
    expect(progress).toHaveBeenCalledWith(expect.objectContaining({runId:'first', role:'planner', plan:[{text:'Layout',status:'active'}]}));
    await editorSays({kind:'ai-request',id:'round',messages:[{role:'user',content:'Build the app'}]});
    stream!('Building the form');
    stream!('Building the form');
    expect(sent().filter(m => m.kind === 'ai-delta')).toEqual([{kind:'ai-delta',id:'round',text:'Building the form'}]);
    const ack = connected.mock.calls[0][0]('first', 'followup', 'Use amber');
    const req = sent().find(m => m.method === 'agent-message')!;
    expect(req).toMatchObject({runId:'first',messageId:'followup',text:'Use amber'});
    await editorSays({id:req.id,ok:true,value:{status:'queued'}});
    await expect(ack).resolves.toEqual({status:'queued'});
    await act(async () => finish('Done'));
    expect(sent()).toContainEqual({kind:'ai-response',id:'round',ok:true,value:'Done'});
  });
});

describe('a Studio from before agentRuns', () => {
  it('is never sent the request, nor connected with agentRuns, and the owner is shown it to paste', async () => {
    const { connect, open } = await mount({ brief: BRIEF });
    expect(connect()).not.toHaveProperty('agentRuns');
    expect((await open()).brief).toBeUndefined();
    expect(document.body.textContent).toContain('paste yours into its AI chat');
    expect(document.body.textContent).toContain(BRIEF.prompt);
  });

  it('has its status messages ignored', async () => {
    const { editorSays, open, apply } = await mount({});
    await open();
    await editorSays({ kind: 'agent-status', state: 'running' });
    expect(apply().disabled).toBe(false);
  });
});

describe('readAgentStatus', () => {
  it('reads a status, trimming and capping its text, and refuses anything else', () => {
    expect(readAgentStatus({ kind: 'agent-status', state: 'failed', reason: '  The model declined.  ', summary: 7 })).toEqual({ state: 'failed', step: undefined, summary: undefined, reason: 'The model declined.' });
    expect(readAgentStatus({ kind: 'agent-status', state: 'running', step: 's'.repeat(500) })!.step).toHaveLength(200);
    expect(readAgentStatus({ kind: 'ai-response', state: 'running' })).toBeNull();
    expect(readAgentStatus(null)).toBeNull();
    expect(readAgentStatus('agent-status')).toBeNull();
  });
});
