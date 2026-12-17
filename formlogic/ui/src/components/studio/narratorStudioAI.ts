import { EDITOR_AI_LIMITS, type EditorAiReply, type EditorAiToolRequest } from '../../client-runtime/flows/aiToolCalls';

export type AppChatMessage = { role: string; content: string };

/** FormLogic App AI carries chat text. Studio is responsible for executing the declared editor operations. */
export function studioChatMessages({ messages, tools }: EditorAiToolRequest): AppChatMessage[] {
  const guide = [
    'Communicate with the editor using one JSON object per reply. Start with { and end with }. Always use this format, including your final reply.',
    'The format is {"actions":[{"name":"read_file","arguments":{"path":"index.html"}}],"text":""}. Use the names and arguments of the available actions listed below. Write JSON only. Use no XML tags, Markdown fences or native function-call syntax.',
    'After requesting actions, wait for the editor to return their results. When the task is complete request the finish action with its required arguments.',
    'Available editor actions: ' + JSON.stringify(tools),
  ].join('\n');
  const system = messages.filter(m => m.role === 'system').map(m => m.content);
  const chat: AppChatMessage[] = [{ role: 'system', content: [...system, guide].join('\n\n') }];
  for (const m of messages) {
    if (m.role === 'user') chat.push({ role: 'user', content: m.content });
    if (m.role === 'assistant') chat.push({ role: 'assistant', content: JSON.stringify({
      actions: (m.toolCalls ?? []).map(({ name, arguments: args }) => ({ name, arguments: args })), text: m.content,
    }) });
    if (m.role === 'tool') chat.push({ role: 'user', content: JSON.stringify({ result: { name: m.name, success: !m.isError, content: m.content } }) });
  }
  return chat;
}

function isObject(value: unknown): value is Record<string, unknown> {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

export type StudioPartial = (text: string) => void;
type AskChat = (messages: AppChatMessage[], signal: AbortSignal, partial?: StudioPartial) => Promise<string>;

// Close just the open containers and the current string for display. This projection is
// never executed; the completed reply still passes the strict parser and action validation.
function partialEnvelope(source: string): unknown {
  let json = source.trimStart().replace(/^```(?:json)?\s*/i, '');
  if (!json.startsWith('{')) return;
  const closers: string[] = [];
  let quoted = false;
  for (let i = 0; i < json.length; i++) {
    const ch = json[i];
    if (quoted && ch === '\\') {
      const size = json[i + 1] === 'u' ? 6 : 2;
      if (i + size > json.length) { json = json.slice(0, i); break; }
      i += size - 1;
    } else if (ch === '"') quoted = !quoted;
    else if (!quoted) {
      if (ch === '{' || ch === '[') closers.push(ch === '{' ? '}' : ']');
      if (ch === '}' || ch === ']') {
        if (closers.pop() !== ch) return;
        if (!closers.length) { json = json.slice(0, i + 1); break; }
      }
    }
  }
  if (quoted) json += '"';
  else json = json.trimEnd().replace(/,$/, '').replace(/:$/, ':null');
  try { return JSON.parse(json + closers.reverse().join('')); } catch { return; }
}

// The provider sends public chat content. Only display the user-facing fields of Studio's
// envelope; protocol syntax, unrelated model metadata and hidden reasoning stay offscreen.
export function studioVisibleText(value: string) {
  return value.replace(/<(think|reasoning)\b[^>]*>[\s\S]*?(?:<\/\1\s*>|$)/gi, '')
    .replace(/<[a-z]*$/i, tail => ['<think', '<reasoning'].some(tag => tag.startsWith(tail.toLowerCase())) ? '' : tail);
}

export function studioPartialText(source: string): string {
  const value = partialEnvelope(source);
  if (!isObject(value)) return '';
  const pieces: string[] = [];
  if (typeof value.text === 'string' && value.text.trim()) pieces.push(studioVisibleText(value.text).trim());
  if (Array.isArray(value.actions)) for (const action of value.actions) {
    if (!isObject(action) || !isObject(action.arguments)) continue;
    const args = action.arguments;
    if (action.name === 'update_plan' && Array.isArray(args.items)) {
      const items = args.items.filter(isObject).map(item => typeof item.text === 'string' ? studioVisibleText(item.text) : '').filter(Boolean);
      if (items.length) pieces.push(items.map(item => '• ' + item).join('\n'));
    }
    if (action.name === 'finish' && typeof args.summary === 'string') pieces.push(studioVisibleText(args.summary));
    if (action.name === 'ask_user' && typeof args.question === 'string') pieces.push(studioVisibleText(args.question));
    if (action.name === 'write_file' || action.name === 'edit_file') {
      const content = action.name === 'write_file' ? args.content : args.new_string;
      if (typeof args.path === 'string' && args.path && typeof content === 'string' && content) {
        const excerpt = content.length > 5000 ? '…\n' + content.slice(-5000) : content;
        pieces.push(args.path.slice(0, 240) + '\n' + excerpt);
      }
    }
  }
  return pieces.filter(Boolean).join('\n\n').slice(-8000);
}

export function studioChatReply(response: string, request: EditorAiToolRequest): EditorAiReply {
  const json = response.trim().replace(/^```(?:json)?\s*\n([\s\S]*?)\n```$/i, '$1');
  let value: unknown;
  try { value = JSON.parse(json); } catch { throw new Error('The AI returned an incomplete or unreadable Studio action. Resume to retry.'); }
  if (!isObject(value) || !Array.isArray(value.actions) || value.actions.length > EDITOR_AI_LIMITS.maxToolCallsPerMessage ||
      (value.text !== undefined && typeof value.text !== 'string')) throw new Error('The AI returned an invalid Studio action list. Resume to retry.');
  const names = new Set(request.tools.map(t => t.name));
  const toolCalls = value.actions.map(action => {
    if (!isObject(action) || typeof action.name !== 'string' || !names.has(action.name) || !isObject(action.arguments) ||
        JSON.stringify(action.arguments).length > EDITOR_AI_LIMITS.maxArgumentsChars) throw new Error('The AI requested an unknown or invalid Studio action. Resume to retry.');
    return { id: crypto.randomUUID(), name: action.name, arguments: action.arguments };
  });
  return { text: typeof value.text === 'string' ? value.text : '', toolCalls, stopReason: toolCalls.length ? 'tool_calls' : 'stop' };
}

export async function askStudioActions(request: EditorAiToolRequest, signal: AbortSignal, ask: AskChat, partial?: StudioPartial) {
  const messages = studioChatMessages(request);
  const show = partial && ((source: string) => {
    const display = studioPartialText(source);
    if (display) partial(display);
  });
  const first = await ask(messages, signal, show);
  try { return studioChatReply(first, request); } catch {
    signal.throwIfAborted();
    // No operation has been sent to Studio. Give the model one chance to correct its envelope.
    const correction = 'The editor could not read your last response and ran no actions. Return a single valid JSON object with an actions array and a text string. Use only the listed action names, with a JSON object for arguments. Include no commentary outside the object.';
    const retry = [...messages, { role: 'assistant', content: first.slice(0, 2000) || '(empty response)' }, { role: 'user', content: correction }];
    return studioChatReply(await ask(retry, signal, show), request);
  }
}
