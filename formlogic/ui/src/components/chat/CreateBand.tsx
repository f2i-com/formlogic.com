// §11B O1 — the availability-routed creation band on the Dashboard.
//
// "Start with an idea. Build it by hand, with AI, or together." Routed by AI
// AVAILABILITY, not plan: a resolvable default AI source lands on the creation
// composer; no usable source lands on the "Build your way" links. A quiet dismiss
// persists per browser so confident users keep their compact dashboard.
import { useCallback, useEffect, useRef, useState, type KeyboardEvent } from 'react';
import { useNavigate } from 'react-router-dom';
import { ImagePlus, Loader2, Map as MapIcon, Plug, Send, Sparkles, X } from 'lucide-react';
import { getAiReadiness } from '../../client-runtime/flows/aiDefault';
import { useUIStore } from '../../stores/uiStore';
import { toast } from '../../stores/toastStore';
import { cn } from '../../lib/utils';
import { acceptChatImage, CHAT_IMAGES_PER_MESSAGE, downscaleChatImage } from './chatImages';

const SUGGESTIONS = [
  'Create a customer enquiry form',
  'Build an approval workflow',
  'Turn my idea into an app',
  'Show me what FormLogic can do',
];

const DISMISS_KEY = 'formlogic.createBand.dismissed';

export function CreateBand() {
  const navigate = useNavigate();
  const chatLaunch = useUIStore((s) => s.chatLaunch);
  const setChatLaunch = useUIStore((s) => s.setChatLaunch);
  const setChatOpen = useUIStore((s) => s.setChatOpen);
  const setChatMinimized = useUIStore((s) => s.setChatMinimized);
  const [mode, setMode] = useState<'loading' | 'ai' | 'no-ai'>('loading');
  const [prompt, setPrompt] = useState('');
  const [pendingImages, setPendingImages] = useState<string[]>([]);
  const [attaching, setAttaching] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const attachInputRef = useRef<HTMLInputElement | null>(null);
  const submitLockRef = useRef(false);
  const [dismissed, setDismissed] = useState(() => {
    try {
      return localStorage.getItem(DISMISS_KEY) === '1';
    } catch {
      return false;
    }
  });

  useEffect(() => {
    let cancelled = false;
    // Source-specific readiness (audit FL-23): only offer the composer when the
    // configured default source can actually execute the first request.
    void getAiReadiness().then(
      (res) => {
        if (!cancelled) setMode(res.ready ? 'ai' : 'no-ai');
      },
      () => {
        if (!cancelled) setMode('no-ai');
      },
    );
    return () => {
      cancelled = true;
    };
  }, []);

  useEffect(() => {
    if (chatLaunch !== null) return;
    // The chat has consumed the launch. Return the Dashboard composer to a fresh
    // state so closing the panel never leaves it stuck on "Opening chat…".
    submitLockRef.current = false;
  }, [chatLaunch]);
  if (submitting && chatLaunch === null) setSubmitting(false);

  const dismiss = useCallback(() => {
    setDismissed(true);
    try {
      localStorage.setItem(DISMISS_KEY, '1');
    } catch {
      /* private mode — session-only dismiss */
    }
  }, []);

  const startChat = useCallback(
    (text: string, images = pendingImages) => {
      if (submitLockRef.current) return;
      const trimmed = text.trim();
      if (trimmed === '' && images.length === 0) return;

      // The launch object is consumed exactly once by SiteChatWidget. Locking here
      // prevents a fast second click from queueing the same opening message twice.
      submitLockRef.current = true;
      setSubmitting(true);
      // Clear the controlled composer before the external-store updates below can
      // open the chat and synchronously re-render both surfaces.
      setPrompt('');
      setPendingImages([]);
      setChatLaunch({
        text: trimmed,
        ...(images.length > 0 ? { images } : {}),
      });
      setChatOpen(true);
      setChatMinimized(false);
    },
    [pendingImages, setChatLaunch, setChatMinimized, setChatOpen],
  );

  const onComposerKeyDown = (event: KeyboardEvent<HTMLTextAreaElement>) => {
    if (event.key === 'Enter' && !event.shiftKey) {
      event.preventDefault();
      startChat(prompt);
    }
  };

  const addAttachments = useCallback(async (files: Iterable<File>) => {
    setAttaching(true);
    const prepared: string[] = [];
    try {
      for (const file of files) {
        if (!file.type.startsWith('image/')) continue;
        const url = await downscaleChatImage(file);
        if (!url) {
          toast.error('Could not attach that image', 'It is unreadable or too large even after downscaling.');
          continue;
        }
        if (await acceptChatImage(url, [...pendingImages, ...prepared])) prepared.push(url);
      }
      setPendingImages((current) => [...current, ...prepared].slice(0, CHAT_IMAGES_PER_MESSAGE));
    } finally {
      setAttaching(false);
    }
  }, [pendingImages]);

  if (dismissed || mode === 'loading') return null;

  if (mode === 'ai') {
    const canSubmit = prompt.trim() !== '' || pendingImages.length > 0;
    return (
      <section className="@container/band relative mt-6 overflow-hidden rounded-xl border border-slate-200 bg-white p-4 sm:p-5 dark:border-slate-700 dark:bg-slate-900/60">
        <div
          className="pointer-events-none absolute -right-20 -top-24 h-56 w-56 rounded-full bg-primary-200/25 blur-3xl dark:bg-primary-500/10"
          aria-hidden="true"
        />
        <button
          type="button"
          onClick={dismiss}
          title="Browse the builders instead"
          aria-label="Dismiss the creation prompt"
          className="absolute right-3 top-3 z-10 flex min-h-11 min-w-11 items-center justify-center rounded-lg text-gray-400 transition-colors hover:bg-primary-100/70 hover:text-gray-700 dark:hover:bg-primary-500/20 dark:hover:text-slate-200"
        >
          <X className="h-4 w-4" />
        </button>

        <div className="relative">
          <div className="flex items-start gap-3 pr-8">
            <span className="flex h-10 w-10 flex-none items-center justify-center rounded-2xl bg-primary-100 text-primary-700 ring-1 ring-inset ring-primary-200/80 dark:bg-primary-500/15 dark:text-primary-300 dark:ring-primary-500/20">
              <Sparkles className="h-5 w-5" aria-hidden="true" />
            </span>
            <div className="min-w-0">
              <h2 className="text-lg font-semibold tracking-tight text-gray-900 dark:text-white">What do you want to create?</h2>
              <p className="mt-0.5 text-sm leading-relaxed text-gray-600 dark:text-slate-400">
                Describe a form, workflow or app to start an AI chat. You can attach a reference image.
              </p>
            </div>
          </div>

          <div className="mt-3 rounded-xl border border-gray-200/90 bg-white/90 p-2 shadow-md shadow-gray-900/[0.04] ring-1 ring-white/80 transition focus-within:border-primary-400 focus-within:ring-2 focus-within:ring-primary-500/15 dark:border-slate-700 dark:bg-slate-900/80 dark:ring-white/[0.03] dark:focus-within:border-primary-500/60">
            {pendingImages.length > 0 && (
              <div className="flex flex-wrap gap-2 px-1 pb-2 pt-1" aria-label="Attached images">
                {pendingImages.map((src, index) => (
                  <span key={`${src.slice(-18)}-${index}`} className="relative inline-block">
                    <img
                      src={src}
                      alt={`Attached reference ${index + 1}`}
                      className="h-16 w-16 rounded-xl border border-gray-200 object-cover shadow-sm dark:border-slate-700"
                    />
                    <button
                      type="button"
                      aria-label={`Remove attached image ${index + 1}`}
                      onClick={() => setPendingImages((current) => current.filter((_, i) => i !== index))}
                      className="absolute -right-1.5 -top-1.5 flex h-5 w-5 items-center justify-center rounded-full bg-slate-800 text-white shadow-sm transition hover:bg-slate-950 focus:outline-none focus:ring-2 focus:ring-primary-500 dark:bg-slate-600 dark:hover:bg-slate-500"
                    >
                      <X className="h-3 w-3" aria-hidden="true" />
                    </button>
                  </span>
                ))}
              </div>
            )}

            <textarea
              value={prompt}
              onChange={(event) => {
                // Ignore a late input event once this draft has been handed to
                // chat; otherwise an exceptionally fast click can restore the
                // just-submitted text after the composer has been cleared.
                if (!submitLockRef.current) setPrompt(event.target.value);
              }}
              onKeyDown={onComposerKeyDown}
              onPaste={(event) => {
                const files = Array.from(event.clipboardData?.files ?? []).filter((file) => file.type.startsWith('image/'));
                if (files.length > 0) {
                  event.preventDefault();
                  void addAttachments(files);
                }
              }}
              rows={2}
              placeholder="e.g. Create a maintenance request app for tenants and property managers…"
              aria-label="Describe what you want to create"
              className="max-h-36 min-h-16 w-full resize-none border-0 bg-transparent px-2.5 py-2 text-sm leading-relaxed text-gray-900 placeholder:text-gray-400 focus:outline-none dark:text-white dark:placeholder:text-slate-500"
            />

            <div className="flex flex-col gap-2 border-t border-gray-100 px-1 pt-2 sm:flex-row sm:items-center sm:justify-between dark:border-white/[0.06]">
              <div className="flex min-w-0 items-center gap-2">
                <input
                  ref={attachInputRef}
                  type="file"
                  accept="image/*"
                  multiple
                  className="hidden"
                  onChange={(event) => {
                    if (event.target.files) void addAttachments(event.target.files);
                    event.target.value = '';
                  }}
                />
                <button
                  type="button"
                  onClick={() => attachInputRef.current?.click()}
                  disabled={attaching || submitting || pendingImages.length >= CHAT_IMAGES_PER_MESSAGE}
                  aria-label="Attach reference image"
                  title="Attach an image or paste one into the message"
                  className="inline-flex h-9 flex-none items-center gap-2 rounded-xl px-2.5 text-xs font-medium text-gray-600 transition-colors hover:bg-gray-100 hover:text-gray-900 disabled:cursor-not-allowed disabled:opacity-50 dark:text-slate-400 dark:hover:bg-slate-800 dark:hover:text-white"
                >
                  {attaching
                    ? <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
                    : <ImagePlus className="h-4 w-4" aria-hidden="true" />}
                  {attaching ? 'Adding…' : 'Add image'}
                </button>
                <span className="hidden truncate text-xs text-gray-600 md:inline dark:text-slate-400">
                  Enter to send · Shift+Enter for a new line
                </span>
              </div>
              <button
                type="button"
                onClick={() => startChat(prompt)}
                disabled={!canSubmit || attaching || submitting}
                aria-label="Start creating with AI"
                className={cn(
                  'inline-flex h-10 w-full flex-none items-center justify-center gap-2 rounded-xl bg-primary-600 px-4 text-sm font-semibold text-primary-foreground shadow-sm shadow-primary-900/10 transition hover:bg-primary-700 focus:outline-none focus:ring-2 focus:ring-primary-500 focus:ring-offset-2 sm:w-auto dark:focus:ring-offset-slate-900',
                  (!canSubmit || attaching || submitting) && 'cursor-not-allowed opacity-50',
                )}
              >
                {submitting
                  ? <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
                  : <Send className="h-4 w-4" aria-hidden="true" />}
                {submitting ? 'Opening chat…' : 'Create with AI'}
              </button>
            </div>
          </div>

          <div className="mt-3 flex flex-col gap-2 @2xl/band:flex-row @2xl/band:items-center">
            <span className="flex-none text-[11px] font-semibold uppercase tracking-wider text-gray-600 dark:text-slate-400">
              Try a starting point
            </span>
            <div className="flex flex-wrap gap-1.5">
              {SUGGESTIONS.map((suggestion) => (
                <button
                  key={suggestion}
                  type="button"
                  disabled={submitting}
                  onClick={() => startChat(suggestion)}
                  className="inline-flex min-h-9 items-center rounded-full border border-gray-200 bg-white/70 px-3 text-xs text-gray-600 transition-colors hover:border-primary-300 hover:bg-primary-50 hover:text-primary-700 disabled:cursor-not-allowed disabled:opacity-50 max-sm:min-h-11 dark:border-slate-700 dark:bg-white/[0.025] dark:text-slate-400 dark:hover:border-primary-500/40 dark:hover:bg-primary-500/10 dark:hover:text-primary-300"
                >
                  {suggestion}
                </button>
              ))}
            </div>
          </div>
        </div>
      </section>
    );
  }

  return (
    <aside aria-label="Build your way" className="relative mt-6 flex flex-wrap items-center gap-x-4 gap-y-2 rounded-xl border border-slate-200 bg-white px-4 py-3 dark:border-slate-700 dark:bg-slate-900/60 @2xl/dash:pr-12">
      <div className="flex min-w-0 flex-1 basis-68 items-start gap-3 pr-8 @2xl/dash:pr-0">
        <Sparkles className="mt-0.5 size-5 flex-none text-primary-600 dark:text-primary-400" aria-hidden="true" />
        <div>
          <h2 className="text-sm font-semibold text-gray-900 dark:text-white">Build your way</h2>
          <p className="mt-0.5 text-xs leading-5 text-slate-600 dark:text-slate-400">
            Use the visual builders or connect AI to help create your next app.
          </p>
        </div>
      </div>
      <div className="flex flex-wrap items-center gap-1">
        <button
          type="button"
          onClick={() => navigate('/connect-ai')}
          className="inline-flex min-h-10 items-center gap-1.5 rounded-lg bg-primary-50 px-3 text-sm font-medium text-primary-700 hover:bg-primary-100 max-sm:min-h-11 dark:bg-primary-500/10 dark:text-primary-300 dark:hover:bg-primary-500/20"
        >
          <Plug className="size-4" aria-hidden="true" /> Connect your AI
        </button>
        <button
          type="button"
          onClick={() => navigate('/packs')}
          className="inline-flex min-h-10 items-center gap-1.5 rounded-lg px-3 text-sm font-medium text-gray-700 hover:bg-gray-100 max-sm:min-h-11 dark:text-slate-300 dark:hover:bg-slate-800"
        >
          <MapIcon className="size-4" aria-hidden="true" /> Explore examples
        </button>
      </div>
      <button
        type="button"
        onClick={dismiss}
        title="Skip AI setup for now"
        aria-label="Skip AI setup for now"
        className="absolute right-1 top-2 grid size-11 place-items-center rounded-lg text-gray-500 hover:bg-gray-100 hover:text-gray-700 dark:text-slate-400 dark:hover:bg-slate-800 dark:hover:text-slate-200 @3xl/dash:top-1/2 @3xl/dash:-translate-y-1/2"
      >
        <X className="size-4" aria-hidden="true" />
      </button>
    </aside>
  );
}
