import { describe, expect, it, vi } from 'vitest';
import type { EditorAiToolRequest } from '../../client-runtime/flows/aiToolCalls';
import { askStudioActions, studioChatMessages, studioChatReply, studioPartialText, studioVisibleText } from './narratorStudioAI';

describe('Narrator Studio over FormLogic App AI', () => {
  const request: EditorAiToolRequest = {
    tools: [{ name: 'read_file', description: 'Read a file', inputSchema: { type: 'object' } }],
    messages: [
      { role: 'system', content: 'Edit this project' }, { role: 'user', content: 'Update the heading' },
      { role: 'assistant', content: '', toolCalls: [{ id: 'call_1', name: 'read_file', arguments: { path: 'index.html' } }] },
      { role: 'tool', name: 'read_file', toolCallId: 'call_1', content: '<div title="hello">héllo</div>' },
    ],
  };
  it('keeps history and source intact in a text-only chat with no reserved function markers', () => {
    const messages = studioChatMessages(request);
    expect(messages.map(m => m.role)).toEqual(['system', 'user', 'assistant', 'user']);
    expect(messages[0].content).toContain('Edit this project');
    expect(messages[0].content).not.toContain('<tool_call');
    expect(JSON.parse(messages[2].content).actions[0].arguments.path).toBe('index.html');
    expect(JSON.parse(messages[3].content).result.content).toBe('<div title="hello">héllo</div>');
  });
  it('returns only complete, declared actions and preserves embedded HTML in an argument', () => {
    const args = { path: '<html>é</html>' };
    const reply = studioChatReply(JSON.stringify({ actions: [{ name: 'read_file', arguments: args }], text: 'Reading…' }), request);
    expect(reply).toMatchObject({ text: 'Reading…', stopReason: 'tool_calls', toolCalls: [{ name: 'read_file', arguments: args }] });
    expect(reply.toolCalls[0].id).toBeTruthy();
    expect(() => studioChatReply('{"actions":[', request)).toThrow();
    expect(() => studioChatReply('{"actions":[{"name":"other","arguments":{}}]}', request)).toThrow();
  });
  it('asks once for a correction when the model sends an unreadable envelope', async () => {
    const ask = vi.fn().mockResolvedValueOnce('I will read the file.').mockResolvedValueOnce('{"actions":[{"name":"read_file","arguments":{"path":"index.html"}}],"text":""}');
    const reply = await askStudioActions(request, new AbortController().signal, ask);
    expect(ask).toHaveBeenCalledTimes(2);
    expect(ask.mock.calls[1][0].at(-1).content).toContain('ran no actions');
    expect(reply.toolCalls[0].name).toBe('read_file');
  });
  it('streams readable plan items and unfinished code, including split string escapes', () => {
    const plan = JSON.stringify({ actions: [{ name: 'update_plan', arguments: {items: [{text: 'Map the page', status: 'done'}, {text: 'Build the form', status: 'active'}]} }] });
    const half = plan.slice(0, plan.indexOf('form') + 2);
    expect(studioPartialText(half)).toBe('• Map the page\n• Build the fo');
    const code = JSON.stringify({ actions: [{ name: 'edit_file', arguments: {path: 'main.js', old_string: 'previous code', new_string: 'const data = { a: "hello" };\nnext()' } }] });
    expect(studioPartialText(code.slice(0, code.indexOf('hello') + 3))).toBe('main.js\nconst data = { a: "hel');
    expect(studioPartialText(code.slice(0, code.indexOf('\\n') + 1))).toBe('main.js\nconst data = { a: "hello" };');
    expect(studioPartialText(code)).toBe('main.js\nconst data = { a: "hello" };\nnext()');
  });
  it('keeps reasoning, malformed leading text, and unrelated fields out of the visible stream', () => {
    expect(studioPartialText('incomplete preamble')).toBe('');
    expect(studioPartialText('{"reasoning":"private data","actions":[],"text":"<think>private thought')).toBe('');
    expect(studioPartialText('{"actions":[],"text":"<think>private</think>Building')).toBe('Building');
    expect(studioVisibleText('Visible<thi')).toBe('Visible');
  });
});
