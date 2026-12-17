// The standalone Narrator server serves this entry alongside its own visitor-scoped API.
import './index.css';
import { createNarratorStudio, type StudioRequest } from './components/studio/narratorStudio';

const request: StudioRequest = async (path, body, signal) => {
  const response = await fetch(path, {
    method: body ? 'POST' : 'GET', credentials: 'same-origin', signal,
    ...(body ? {headers: {'Content-Type': 'application/json'}, body: JSON.stringify(body)} : {}),
  });
  const result = await response.json();
  if (!response.ok || !result?.ok || !result.data) throw new Error(result?.error?.message || 'FormLogic could not complete the Studio request.');
  return result.data;
};
if (parent !== window) {
  function connect(event: MessageEvent) {
    if (event.origin !== location.origin || event.source !== parent || event.data?.type !== 'narrator:open-studio' || !event.ports[0]) return;
    window.removeEventListener('message', connect);
    const port = event.ports[0];
    const editor = createNarratorStudio(request, document.getElementById('designer')!, status => port.postMessage(status));
    port.onmessage = ({ data, ports }: MessageEvent) => {
      if (!ports[0]) return;
      const reply = ports[0];
      async function perform() {
        switch (data?.kind) {
          case 'studio-message': return editor.message(data.projectId, data.runId, data.messageId, data.text);
          case 'studio-control': return editor.control(data.projectId, data.runId, data.command, data.questionId);
          case 'studio-prompt': return editor.prompt(data.projectId, data.messageId, data.text);
          case 'studio-save': return editor.save(data.projectId);
          case 'studio-close': return editor.dismiss(data.projectId);
          case 'studio-download': return editor.download(data.projectId);
          default: throw new Error('Unknown designer action.');
        }
      }
      void perform()
        .then(result => reply.postMessage({ result }), error => reply.postMessage({ error: error instanceof Error ? error.message : 'The designer could not complete the request.' }))
        .finally(() => reply.close());
    };
    addEventListener('pagehide', () => { editor.close(); port.close(); }, { once: true });
    editor.open(event.data.projectId, event.data.brief, event.data.kind)
      .catch(error => port.postMessage({ open: false, error: error instanceof Error ? error.message : 'AI Studio could not open.' }));
  }
  window.addEventListener('message', connect);
  parent.postMessage({ type: 'narrator:studio-ready' }, location.origin);
} else {
  document.getElementById('loading')!.textContent = 'Open a project in Narrator to use AI Studio.';
}
