import { useEffect, useLayoutEffect, useMemo, useRef, useState, useSyncExternalStore } from "react";
import { AppSplash } from "./AppSplash";
import { readLook, type NativeLook } from "../../lib/appLook";
import { api } from "../../lib/api";
import { loadRuntimeExtensionsConfig } from "../../lib/runtimeExtensionsConfig";
import { workspaceBridge } from "../../lib/softn/workspaceBridge";
import { NATIVE_PROTOCOL } from "../../lib/softn/protocol";
import { engineIdentity, engineNeedsBytes, getEngineBytes, hostZippFiles } from "../../lib/formlogic/zipp-bytes";
import { announcedIdentity, chooseFrameEngine, frameSource, sameIdentity, usesWebContainer } from "../../lib/formlogic/frameEngine";

import { nativeAppStorage, nativeFrameAppId, NativeStorageError, isNativeStorageScope, onNativeStorageChange, SMALL_STORAGE_LIMITS, type NativeStorageLimits, type NativeStorageScope } from "../../lib/nativeAppStorage";
import { NATIVE_IN_FLIGHT_RETRY_SECONDS, nativeRefusal, nativeTooManyRequests } from "../../lib/nativeRefusal";
import { toast } from "../../stores/toastStore";
import { currentSessionGeneration, currentSessionOwner, isSessionGenerationCurrent, subscribeSessionGeneration } from "../../lib/sessionGeneration";
import { copyHostedActor, HOSTED_ACTOR_ERROR, isHostedAdmissionCurrent, sameHostedActor, type HostedAdmission } from '../../lib/hostedActor';
import { outsideLinkOf, type OutsideLink } from "../../lib/outsideLink";
import { bytesToBase64, type NativeMediaFiles } from "../../lib/nativeHosting";
import type { AppReader, NativeHost } from "../../lib/nativeHost";
import { isInstalledNarrator } from "../../lib/narratorSpeech";
import { fitNarratorViewport, positionNarratorStudio } from "./narratorStudioLayout";
import { createCompanionPanel } from "./narratorCompanion";
import { OutsideLinkBar } from "./OutsideLinkBar";
import type { SiteProblem, SoftnConsoleEntry } from "./SiteAppFrame";
import { isValidAppPlace, placeWithoutQuery } from "../../lib/nativeRouteAddress";

const navigate = (path: string) => window.location.assign(path);
/** The largest request a page sends its app's backend: a photo upload (SoftN takes 5.6 MB) and its envelope. */
const NATIVE_REQUEST_INPUT = 6 * 1024 * 1024;
/** Largest base64-encoded upload envelope bridged to FormLogic's sandboxed upload store (server enforces app policy). */
const NATIVE_UPLOAD_INPUT = 34 * 1024 * 1024;
const MAX_UPLOAD_IN_FLIGHT = 2;
const MAX_CONSOLE_MESSAGES = 250;
const MAX_ERROR_MESSAGES = 50;
const UPLOAD_ID_RE = /^[a-f0-9-]{36}$/i;
const CONTAINER_HEADER_NAME_RE = /^[a-z0-9-]+$/;
const BLOCKED_CONTAINER_HEADERS = new Set([
  'host', 'origin', 'referer', 'connection', 'keep-alive', 'transfer-encoding',
  'te', 'trailer', 'upgrade', 'content-length', 'x-real-ip', 'x-http-method-override',
  'x-original-url', 'x-rewrite-url', 'proxy-authorization', 'proxy-authenticate',
]);

function hasControlChars(value: string): boolean {
  for (let i = 0; i < value.length; i++) {
    const code = value.charCodeAt(i);
    if (code <= 0x1f || code === 0x7f) return true;
  }
  return false;
}

/** Fast lower-bound walk so gigantic payloads reject immediately before exact JSON.stringify sizing. */
function exceedsInputLimit(value: unknown, limit: number): boolean {
  let used = 0;
  const seen = new Set<object>();
  const walk = (v: unknown, depth: number): boolean => {
    if (depth > 32) return true;
    if (v === null || v === undefined) { used += 4; return used > limit; }
    const t = typeof v;
    if (t === 'string') { used += (v as string).length + 2; return used > limit; }
    if (t === 'number') { used += 1; return used > limit; }
    if (t === 'boolean') { used += 4; return used > limit; }
    if (t === 'bigint' || t === 'function' || t === 'symbol') return true;
    if (t === 'object') {
      const obj = v as object;
      if (seen.has(obj)) return true;
      seen.add(obj);
      try {
        if (Array.isArray(obj)) {
          used += 2;
          if (used > limit) return true;
          for (let i = 0; i < obj.length; i++) {
            if (walk(obj[i], depth + 1)) return true;
          }
          return false;
        }
        const keys = Object.keys(obj as Record<string, unknown>);
        used += 2;
        if (used > limit) return true;
        for (let i = 0; i < keys.length; i++) {
          const val = (obj as Record<string, unknown>)[keys[i]];
          if (val === undefined) continue;
          used += keys[i].length + 3;
          if (used > limit) return true;
          if (walk(val, depth + 1)) return true;
        }
        return false;
      } finally {
        seen.delete(obj);
      }
    }
    return true;
  };
  if (walk(value, 0)) return true;
  try {
    return JSON.stringify(value).length > limit;
  } catch {
    return true;
  }
}

/** The longest query a container's HTTP call may carry: the server's own bound (NativeAppController). */
const CONTAINER_QUERY_LIMIT = 4096;

/**
 * A container backend's answer to one of its routes (`{status, headers, bodyBase64}`, as the
 * server sends a container app's every answer) in the shape an app's own route answers
 * (`{status, body}`): what reads a route as the person (the files of an app it offers) takes. Its
 * body is read as JSON text, and is none where it is not.
 */
function routeAnswerOf(answer: { status?: unknown; bodyBase64?: unknown } | undefined): { status?: number; body?: unknown } | undefined {
  if (!answer || typeof answer.status !== "number") return undefined;
  let body: unknown;
  if (typeof answer.bodyBase64 === "string" && answer.bodyBase64 !== "") {
    try { body = JSON.parse(new TextDecoder("utf-8", { fatal: true }).decode(Uint8Array.from(atob(answer.bodyBase64), (c) => c.charCodeAt(0)))); } catch { body = undefined; }
  }
  return { status: answer.status, body };
}

/**
 * A container's HTTP call this page will not pass on, said as the response a server would send.
 * The frame hands it to the app's own code with that status. A bare `{ error }` reads there as
 * 502, a gateway that failed, which tells an app nothing about a request that was only too large.
 */
function containerRefusal(status: number, statusText: string, error: string) {
  return { result: { status, statusText, headers: [["content-type", "application/json"]], bodyBase64: btoa(JSON.stringify({ error })) } };
}

/** The server's decision for one mount: the engine to run, and the revision actions send back. */
type FrameEngine = { id: string; revision: string };
/** `files`: the app may open the files the person picks and save files they ask for, as its owner chose and, where asked, the person agreed (NativeAppView). Settled before the frame opens. */
// `visitor`: the app asks for FormLogic's visitors (NativeFormlogic), so its requests carry the marker;
// `wallet`: it takes payments, so it may open FormLogic's wallet.
// `media`: the digest that names `assets` (the server's, of the app's media pack), where there is one.
type NativeFrame = { assets: NativeMediaFiles; media?: string; origins?: string[]; access: 'application' | 'members'; allowCredentialedUploads?: boolean; storageScope: NativeStorageScope; files?: boolean; look?: NativeLook | null; visitor?: boolean; wallet?: boolean; containerBackend?: 'host' };
/** A newer version of a running app's files, to hand to its frame (the `update` prop). */
type FrameUpdate = { version: number; client: Record<string, string>; assets?: NativeMediaFiles; media?: string; engine?: { id: string; revision: string } };
/**
 * An app's media as a frame takes them: each file's bytes as they are, for a frame that takes bytes
 * (SoftN's ready `mediaBytes: 1`, from v0.0.41), and base64 for one before it. The page keeps them as
 * the media pack gave them, bytes, so neither side turns tens of megabytes into text and back.
 */
function mediaForFrame(assets: NativeMediaFiles | undefined, takesBytes: boolean): NativeMediaFiles | undefined {
  if (!assets || takesBytes || Object.values(assets).every(value => typeof value === "string")) return assets;
  return Object.fromEntries(Object.entries(assets).map(([path, value]) => [path, typeof value === "string" ? value : bytesToBase64(value)]));
}
const scopeAllowed = (native: NativeFrame) => isNativeStorageScope(native.storageScope) &&
  native.access === native.storageScope.access &&
  (native.storageScope.access === 'application' || native.storageScope.userId === currentSessionOwner());
// The frame bootstraps once. Its DOM lifetime must match the effect's client
// identity, including replacing source without changing a deployment version.
const clientIdentities = new WeakMap<object, number>();
let nextClientIdentity = 0;
function clientIdentity(client: object): number {
  let identity = clientIdentities.get(client);
  if (identity === undefined) {
    identity = ++nextClientIdentity;
    clientIdentities.set(client, identity);
  }
  return identity;
}

/** A map's stored bytes for an export, or null when there are none or they cannot be read. */
async function readRaw(storage: { exportRaw: () => Promise<string | null> } | undefined): Promise<string | null> {
  try { return (await storage?.exportRaw()) ?? null; } catch { return null; }
}

export function HostedAppFrame({
  slug,
  client,
  version,
  native,
  engine,
  hostedAdmission,
  workspaceOnly = false,
  bare = false,
  domain = false,
  plugin,
  onWallet,
  host,
  update,
  onUpdate,
  initialPlace,
  navigateTo,
  onPlace,
  onProblem,
  onConsole,
  showExtensionLicenseNotice = false,
}: {
  /**
   * Where in the app to start, when the page that shows it knows (its address names a place in
   * the app): `/about.html`, `/docs/guide.html#team`. Read once, as the app is handed to the
   * frame, and only by a frame that follows the app's own page links (SoftN's `places: 1`); the
   * frame takes it as untrusted and starts on the main page for anything that is no place of the app.
   */
  initialPlace?: string | null;
  /** Imperative place navigation driven by browser Back/Forward (`popstate`). */
  navigateTo?: { place: string; seq: number } | null;
  /**
   * The frame says where the app now is (a page link followed, back to the main page, a named
   * page inside it), for the page's address to follow. The same kind of string, to hand back as it came.
   */
  onPlace?: (place: string) => void;
  /** Structured script/runtime errors with source file, line number, code frame, and stack trace. */
  onProblem?: (problem: SiteProblem) => void;
  /** Console debug output emitted by the SoftN app runtime. */
  onConsole?: (entry: SoftnConsoleEntry) => void;
  /**
   * A newer version of this same app's files, to hand to the frame it is running in (SoftN v0.0.39's
   * `formlogic:update`) rather than open a new frame, in which the app would start from nothing.
   * From a later admitted runtime GET of the same session, and only where nothing else about the
   * mount differs (its storage, access, origins, files: NativeAppView checks each): this component
   * hands over files and reads nothing more from it. It is not part of what identifies the mount,
   * so it never makes a new frame, and it stays for as long as it is the newest: a frame opened
   * again for the same props is handed it too.
   * - `assets`: the version's whole media. `media` is the digest that names them: they are sent
   *   only to a frame that holds other media (each one sent is read whole). No `assets`: its media
   *   are the ones the frame has.
   * - `engine`: the engine the server runs this version on. A frame on another (this mount's, or
   *   the one a refused action had it reopened on) is not handed it: `reopen`.
   */
  update?: FrameUpdate;
  /**
   * What became of `update`: `taken`, the frame has that version now (drawn in place, started
   * again, or kept back for a problem it shows itself); or `reopen`, this frame cannot take it
   * (an older runtime, an app not on screen, or the frame's own answer) and the caller opens the
   * version the way it always did, with new props.
   */
  onUpdate?: (version: number, outcome: 'taken' | 'reopen') => void;
  /**
   * FormLogic's wallet for an app that takes payments (`native.wallet`): the app's
   * `formlogicWallet` action opens it over the frame, which can have no PayPal of its own, and is
   * answered when it closes, with the balance then. The app learns nothing else of it.
   */
  onWallet?: () => Promise<{ closed: true; balanceCents: number }>;
  /**
   * What else FormLogic's own page does for a native app that asks (lib/nativeHost; NativeAppView
   * answers): `formlogicHost` says what it can do here, `formlogicDictate` has the page listen
   * (it opens the microphone, which the frame cannot have, and the app is given only the words)
   * and `formlogicAddApp` has it offer the person an app this one made. The page asks the person
   * itself and each call is answered without waiting on them. Never for a plugin's page. Told
   * when this frame goes (`gone`), so nothing stays open for a frame that is no longer there.
   */
  host?: NativeHost;
  /** Only show proprietary ZIPP runtime extension licence notice banner in editor/studio previews, never to end users. */
  showExtensionLicenseNotice?: boolean;
  /** The app IS the page: no card around it, and no minimum height to overflow a short screen. */
  bare?: boolean;
  /**
   * The page is the app's own domain (NativeAppView's `onDomain`): its storage takes the saves the
   * site's earlier SoftN page left, the first time it opens in a browser (nativeAppStorage).
   */
  domain?: boolean;
  slug: string;
  client: Record<string, string>;
  version: number;
  native?: NativeFrame;
  hostedAdmission?: HostedAdmission;
  /** Only trusted built-in clients may use the workspace bridge without hosted actions. */
  workspaceOnly?: boolean;
  /**
   * A plugin's own page (PluginVerifyPage): the things it may ask of this page, and nothing
   * else. `pluginContext` answers with what the server said the page is for; `pluginDone` hands
   * back to the host, which decides where to go from the server's answer, never the frame's;
   * `pluginCamera`, only for a plugin granted the camera, opens the site's camera check in this page.
   */
  plugin?: { context: Record<string, unknown>; onDone: () => void; onCamera?: () => void };
  /**
   * The engine the SERVER decided this app runs on, from the runtime GET, with the revision every
   * action sends back in X-FormLogic-Client-Engine. Absent (a server from before the decision, or
   * a mount with no runtime GET) means the engine every hosted app has always run, claimed to
   * nobody: no revision, so no header.
   */
  engine?: FrameEngine;
}) {
  const frame = useRef<HTMLIFrameElement>(null);
  const designerSlot = useRef<HTMLDivElement>(null);
  const companionSlot = useRef<HTMLDivElement>(null);
  // The wallet's opener, read when the frame asks: a new callback from the page never remounts the app.
  const onWalletRef = useRef(onWallet);
  useLayoutEffect(() => { onWalletRef.current = onWallet; }, [onWallet]);
  // And what else the page does for the app: read as the frame asks, as the wallet's opener is.
  const hostRef = useRef(host);
  useLayoutEffect(() => { hostRef.current = host; }, [host]);
  const generation = useSyncExternalStore(subscribeSessionGeneration, currentSessionGeneration);
  const hosted = useMemo(() => {
    const actor = copyHostedActor(hostedAdmission?.actor);
    return actor && hostedAdmission ? Object.freeze({ actor, slug: hostedAdmission.slug, generation: hostedAdmission.generation }) : null;
  }, [hostedAdmission]);
  const hostedAdmissionId = hostedAdmission ? clientIdentity(hostedAdmission) : 0;
  // Props identify an admitted server GET. A later session may not reuse that admission,
  // even if it belongs to the same user; NativeAppPage must fetch a fresh project first.
  const sourceKey = JSON.stringify([slug, version, clientIdentity(client), native ? clientIdentity(native) : 0,
    native?.access, native?.storageScope?.access, native?.storageScope?.appId,
    native?.storageScope?.access === 'members' ? native.storageScope.userId : null, native?.files === true, engine?.id, engine?.revision, hosted, hostedAdmissionId, workspaceOnly, plugin ? clientIdentity(plugin) : 0]);
  const [admitted, setAdmitted] = useState(() => ({ key: sourceKey, generation }));
  if (admitted.key !== sourceKey) setAdmitted({ key: sourceKey, generation });
  const admission = native || workspaceOnly ? (admitted.key === sourceKey ? admitted.generation : generation) : (hosted?.generation ?? -1);

  const [error, setError] = useState("");
  // The frame whose app has drawn its first page (SoftN's `shown`): until then a native app's frame
  // is covered by the same splash the page showed while it downloaded, so one wheel turns throughout.
  const [shownKey, setShownKey] = useState<string | null>(null);
  // Audit FL-S07: damaged saved browser data stops the app before it starts,
  // with the owner's choices in front of them, rather than being filtered
  // into something that looks healthy. Reset boots a fresh frame.
  const [storageIssue, setStorageIssue] = useState<{ key: string; message: string; exportable: boolean } | null>(null);
  const [storageEpoch, setStorageEpoch] = useState(0);
  // A 409 engine_changed says this mount's decision is no longer the server's. The refetched one
  // stands in for the props only while the parent keeps handing back the decision the server has
  // already refused; a parent that refetches for itself always wins. It carries the whole mount
  // the runtime GET answered with — client, version, native assets — not only the engine: the
  // decision changed because the OWNER changed something, often the bundle itself (a `.py` gone),
  // and a new engine handed the old client is refused by the shell by name.
  const [refetched, setRefetched] = useState<{
    replaced: string;
    engine: FrameEngine;
    client?: Record<string, string>;
    version?: number;
    native?: NativeFrame;
  } | null>(null);
  // An override belongs to this complete admitted mount, not merely its engine string.
  const decided = `${sourceKey}/${admission}`;
  const override = refetched?.replaced === decided ? refetched : null;
  const current = override ? override.engine : engine;
  const mountClient = override?.client ?? client;
  const mountVersion = override?.version ?? version;
  const mountNative = native ? (override?.native ?? native) : undefined;
  const webContainer = useMemo(() => Boolean(mountNative) && usesWebContainer(mountClient), [mountNative, mountClient]);
  const blocked = generation !== admission || (!!mountNative && !scopeAllowed(mountNative)) ||
    (!mountNative && !workspaceOnly && !isHostedAdmissionCurrent(hosted, slug));
  const engineId = current?.id ?? "";
  const engineRevision = current?.revision ?? "";
  // The app opened again where it was stopped (the frame went to another address): a new frame for the same mount.
  const [reopened, setReopened] = useState(0);
  const frameKey = `${decided}/${mountVersion}/${clientIdentity(mountClient)}/${mountNative ? clientIdentity(mountNative) : 0}/${storageEpoch}/${engineId}/${engineRevision}/${reopened}`;
  // The same mount whatever its storage epoch: what a version taken in place belongs to (`taken`).
  const mountBase = `${decided}/${mountVersion}/${clientIdentity(mountClient)}/${mountNative ? clientIdentity(mountNative) : 0}/${engineId}/${engineRevision}`;
  // A version the running frame took in place (`update`). The props still name the version the app
  // was opened with, so a frame opened again for these same props (another tab saved: a new storage
  // epoch) starts from what was on screen, not from the older files. New props drop it.
  const taken = useRef<{ base: string; version: number; client: Record<string, string>; assets?: NativeMediaFiles; media?: string } | null>(null);
  // Hands a version to the mounted frame's port; false where this frame cannot be handed one.
  const handUpdate = useRef<((next: FrameUpdate) => boolean) | null>(null);
  const handed = useRef<{ key: string; version: number } | null>(null);
  const onUpdateRef = useRef(onUpdate);
  useLayoutEffect(() => { onUpdateRef.current = onUpdate; }, [onUpdate]);
  // Read when the frame is handed the app and when it says where it is: not reasons to open it again.
  const placeRef = useRef({ initialPlace, onPlace });
  useLayoutEffect(() => { placeRef.current = { initialPlace, onPlace }; }, [initialPlace, onPlace]);
  const debugRef = useRef({ onProblem, onConsole });
  useLayoutEffect(() => { debugRef.current = { onProblem, onConsole }; }, [onProblem, onConsole]);
  // Source/engine props cannot revive rejected authority. Only a fresh server
  // admission object can release this quarantine, even for the same actor.
  const [quarantined, setQuarantined] = useState(-1);
  const actorRefused = quarantined === hostedAdmissionId;
  // The frame navigated itself (b3/b1: a sandboxed frame may replace its own document). Nothing
  // here can prevent that, so it is detected after the fact and the frame is taken away.
  const [tripped, setTripped] = useState("");
  const navigated = tripped === frameKey;
  // A link in the app to another site, a mail address or a phone number, which the frame cannot open
  // (SoftN's `links: 1`): shown over the app, and opened when the person says so. Its frame's alone.
  const [outside, setOutside] = useState<{ key: string; link: OutsideLink } | null>(null);
  const loads = useRef({ key: "", count: 0 });
  const port = useRef<MessagePort | null>(null);
  const invalidateMount = useRef<(() => void) | null>(null);
  const recovery = useRef<{
    key: string; storage: ReturnType<typeof nativeAppStorage>; isCurrent: () => boolean;
    retireGuest: () => void; invalidate: () => void;
  } | null>(null);
  const booting = useRef(0);
  // Read as a mount opens, not a reason to remount: it decides only what the opening read may take.
  // As a dependency it re-ran the mount on the same document when it changed, which disposed the
  // frame and then waited for a `ready` the frame sends once, so the app never opened.
  const domainRef = useRef(domain);
  useLayoutEffect(() => { domainRef.current = domain; }, [domain]);
  // Layout cleanup fences the previous document synchronously at a source/app/
  // engine replacement, before an old port callback can mutate parent storage.
  useLayoutEffect(() => {
    // In particular, do not even create a storage helper for an older server response.
    if (blocked || actorRefused) return;
    let channel: MessageChannel | undefined;
    let narratorStudio: ReturnType<typeof import('./narratorStudio').createNarratorStudio> | undefined;
    let companion: ReturnType<typeof createCompanionPanel> | undefined;
    let active = true;
    let mountValid = true;
    let recoveryValid = true;
    let channelClosed = false;
    const sessionGeneration = admission;
    const sameSession = () => active && isSessionGenerationCurrent(sessionGeneration) && (!mountNative || scopeAllowed(mountNative)) &&
      (!!mountNative || workspaceOnly || isHostedAdmissionCurrent(hosted, slug));
    const isCurrentMount = () => sameSession() && mountValid;
    let initializing = false;
    let expired = false;
    let inFlight = 0;
    let uploadsInFlight = 0;
    let consoleCount = 0;
    const seenErrors = new Set<string>();
    let remounting = false;
    let hostTold = false;
    // The files this frame opens with: the props', or the version an earlier frame of this same mount
    // took in place.
    if (taken.current && taken.current.base !== mountBase) taken.current = null;
    const opening = taken.current;
    const openClient = opening?.client ?? mountClient;
    const openAssets = opening?.assets ?? mountNative?.assets;
    // Versions handed to this frame and not answered yet, by the id each went with: each with the
    // files and the media that are its own, so two waiting at once never lend each other's.
    const handing = new Map<string, { version: number; client: Record<string, string>; assets?: NativeMediaFiles; media?: string; timer: number }>();
    let handedCount = 0;
    // The media THIS frame holds, by digest: what it opened with, then whatever it was last sent. A
    // frame keeps the media of a version it kept back, for the next version that leaves its media out;
    // a frame opened again holds only what it opened with. So what a version's media are sent against
    // is this frame's own, never what the page knows of an earlier frame.
    let heldAssets = openAssets;
    let heldMedia = opening ? opening.media : mountNative?.media;
    let takesUpdates = false;
    // The frame takes each media file's bytes as they are (ready's `mediaBytes: 1`, SoftN v0.0.41 on).
    let takesBytes = false;
    let frameShown = false;
    const settleUpdate = (id: unknown, outcome: unknown) => {
      const waiting = typeof id === "string" ? handing.get(id) : undefined;
      if (!waiting) return;
      handing.delete(id as string);
      window.clearTimeout(waiting.timer);
      if (!isCurrentMount()) return;
      // `kept`: the version has a problem, the frame says so itself and goes on with the one before.
      // It is not a version to open a later frame with, and not one a new frame could show either.
      const took = outcome === "updated" || outcome === "restarted" || outcome === "unchanged";
      if (took) taken.current = { base: mountBase, version: waiting.version, client: waiting.client, ...(waiting.assets ? { assets: waiting.assets } : {}), ...(waiting.media ? { media: waiting.media } : {}) };
      onUpdateRef.current?.(waiting.version, took || outcome === "kept" ? "taken" : "reopen");
    };
    const hand = (next: FrameUpdate) => {
      if (!isCurrentMount() || !channel || channelClosed || !takesUpdates || !frameShown) return false;
      const id = `update-${++handedCount}`;
      // Its media go with it unless this frame holds those very media already.
      const send = !!next.assets && !(next.media !== undefined && next.media === heldMedia);
      if (send) { heldAssets = next.assets; heldMedia = next.media; }
      // A frame that never answers is one that cannot take it.
      const timer = window.setTimeout(() => settleUpdate(id, "reopen"), 30_000);
      // (what a later frame of this mount opens with, should this version be taken: its media as
      // this frame has them now)
      handing.set(id, { version: next.version, client: next.client, assets: heldAssets, media: heldMedia, timer });
      try { channel.port1.postMessage({ type: "formlogic:update", id, client: next.client, ...(send ? { assets: mediaForFrame(next.assets, takesBytes) } : {}) }); }
      catch { settleUpdate(id, "reopen"); }
      return true;
    };
    const storage = mountNative ? nativeAppStorage(slug, mountNative.storageScope, { domain: domainRef.current }) : undefined;
    if (storage) recovery.current = {
      key: frameKey, storage, isCurrent: () => sameSession() && recoveryValid,
      retireGuest, invalidate,
    };
    const controller = new AbortController();
    // What this mount claims on every action. A revision this frame was not given by a runtime GET
    // (AokieWorkspace pins an id, not a decision) claims nothing, so it sends nothing — and an
    // absent header is not a mismatch to the server, which is how older pages keep working.
    const clientEngine = engineId && engineRevision ? `${engineId};${engineRevision}` : undefined;
    /** Only the typed code remounts: a bare 409 is an ordinary failure the app must hear. */
    const engineChanged = (result: { status?: number; code?: string }) =>
      result.status === 409 && result.code === "engine_changed";
    // One GET of the app's own backend as the person, sent as its `nativeRequest` is: for the files
    // of an app it offers (`formlogicAddApp`), read by the page once the person has agreed. Not
    // stopped with this frame: their yes stands though the frame is opened again meanwhile.
    const readFromApp: AppReader = async (from) => {
      const url = new URL(from, window.location.origin);
      if (url.origin !== window.location.origin) throw new Error("This URL is not part of the app backend");
      // A container backend is asked as the frame asks it (`containerHttp`) and answers in its own
      // shape, its body in base64: read as a route's JSON, or the files of an app a web app with a
      // backend offered were never found in it, and every such offer failed once the person said yes.
      if (webContainer && mountNative?.containerBackend === "host") {
        const result = await api.runNativeContainerRequest(slug, { method: "GET", path: url.pathname, query: url.search.slice(1), headers: {}, bodyBase64: "" }, undefined, clientEngine, !!mountNative.visitor);
        if (isCurrentMount() && engineChanged(result)) void remountOnNewEngine();
        return result.error ? { error: result.error, ...(result.status !== undefined ? { status: result.status } : {}) } : { data: { result: routeAnswerOf(result.data?.result) } };
      }
      const result = await api.runNativeRequest(slug, { path: url.pathname, query: Object.fromEntries(url.searchParams), method: "GET", headers: {}, body: {} }, undefined, clientEngine, !!mountNative?.visitor);
      if (isCurrentMount() && engineChanged(result)) void remountOnNewEngine();
      return result;
    };
    // The server decided differently while this page was open (a revocation, a policy edit). Take
    // its new decision and rebuild the frame on it, rather than telling the person about an
    // engine. One refetch at a time: four actions can be in flight and all of them can be refused.
    async function remountOnNewEngine() {
      if (remounting || !isCurrentMount()) return;
      remounting = true;
      invalidate();
      let result;
      try { result = mountNative ? await api.getNativeRuntime(slug) : await api.getHostedRuntime(slug); }
      catch { if (sameSession()) setError("This app could not be reopened. Please reload to continue."); return; }
      if (!sameSession()) return;
      const data = result.data;
      // A new engine cannot re-admit a different actor or revive the rejected action.
      if (!mountNative && (!hosted || !sameHostedActor(hosted.actor, result.error ? result.actor : data && 'actor' in data ? data.actor : undefined))) {
        quarantine(); return;
      }
      if (result.error) { setError(result.error); return; }
      const nextNative = data && "project" in data && data.project ? {
        assets: data.project.assets,
        media: data.project.media?.sha256,
        origins: data.project.origins, access: data.project.access,
        allowCredentialedUploads: Boolean(data.project.access === 'members' || ("isOwner" in data && data.isOwner === true)),
        storageScope: data.project.storageScope,
        // Never silently carry `files: true` across a policy tightening from `'allow'` to `'ask'`:
        // only explicit `'allow'` grants files without prompting.
        files: data.project.files === 'allow',
        look: ("look" in data ? readLook(data.look) : null) ?? mountNative?.look,
        visitor: !!data.project.formlogic?.visitors, wallet: !!data.project.formlogic?.payments,
        containerBackend: data.project.containerBackend,
      } : undefined;
      if (mountNative && (!nextNative || !scopeAllowed(nextNative))) {
        setError("This app could not verify its browser storage access. Please reload or sign in again.");
        return;
      }
      const next = data?.engine;
      if (!next || (next.id === engineId && next.revision === engineRevision)) {
        // Remounting onto the same refused decision would only be refused again.
        setError("This app is now set to run on a different engine. Please reload to continue.");
        return;
      }
      // The bundle that answer was decided FOR, so the new engine is handed the client it can run.
      // An answer that lacks it keeps this mount's props.
      const bundle = data && "project" in data ? data.project : data && "deployment" in data ? data.deployment : undefined;
      setRefetched({
        replaced: decided,
        engine: next,
        client: bundle?.client,
        version: bundle?.version,
        native: nextNative,
      });
    }
    const timeout = window.setTimeout(
      () => {
        if (!isCurrentMount()) return;
        expired = true;
        invalidate();
        setError(
          "The app runtime did not load in time. Please reload to try again.",
        );
      },
      90000,
    );
    booting.current = timeout;
    function invalidate() {
      recoveryValid = false;
      retireGuest();
    }
    function quarantine() {
      invalidate();
      setQuarantined(hostedAdmissionId);
      setError(HOSTED_ACTOR_ERROR);
    }
    // A failed reset must leave the owner's recovery controls usable without
    // reviving the guest. Lifecycle invalidation still revokes both lifetimes.
    function retireGuest() {
      mountValid = false;
      controller.abort();
      narratorStudio?.close();
      companion?.dispose();
      companion = undefined;
      narratorStudio = undefined;
      clearTimeout(timeout);
      // What the page held open for this frame (the microphone, while it listened) goes with it.
      // Once: a later frame of this app may be listened for, and is not this one's to end.
      if (!hostTold) { hostTold = true; hostRef.current?.gone(); }
      if (!channelClosed && channel) {
        channelClosed = true;
        // Closing a MessagePort does not reliably notify its peer. Explicitly
        // settle the shell's receipts/unsent queue before terminating this port.
        try { channel.port1.postMessage({ type: "formlogic:dispose" }); } catch { /* The peer may already be gone. */ }
        channel.port1.close();
      }
      if (port.current === channel?.port1) port.current = null;
      // No version is handed to a retired frame, and none it was handed is waited for.
      if (handUpdate.current === hand) handUpdate.current = null;
      for (const waiting of handing.values()) window.clearTimeout(waiting.timer);
      handing.clear();
    }
    invalidateMount.current = invalidate;
    // Another tab saved this app's data, so this frame's snapshot is old. It is reopened when
    // someone comes back to it, not on the spot: tabs that each save while opening would
    // otherwise reopen each other for ever. A save from an old snapshot is refused (stale).
    let snapshotOld = false;
    const noteOtherTab = (event: StorageEvent) => {
      if (storage && (event.key === storage.key || event.key === null)) snapshotOld = true;
    };
    // A map kept in IndexedDB is announced on a channel instead (nativeAppStorage), by the handle
    // that wrote it: this mount's own saves are not another tab's.
    const stopChanges = storage ? onNativeStorageChange((key, from) => { if (key === storage.key && from !== storage.id) snapshotOld = true; }) : () => {};
    const reopenIfOld = () => {
      if (!snapshotOld || document.hidden || !isCurrentMount()) return;
      snapshotOld = false;
      setStorageEpoch((epoch) => epoch + 1);
    };
    window.addEventListener("storage", noteOtherTab);
    window.addEventListener("focus", reopenIfOld);
    document.addEventListener("visibilitychange", reopenIfOld);
    // Close the old channel at the session boundary itself, before React cleanup.
    const unsubscribe = subscribeSessionGeneration(() => { if (!sameSession()) invalidate(); });
    async function receive(event: MessageEvent) {
      if (
        !isCurrentMount() ||
        (event.origin !== "null" && event.origin !== "") ||
        event.source !== frame.current?.contentWindow ||
        event.data?.type !== "formlogic:ready" ||
        channel || initializing || expired
      )
        return;
      if (mountNative && event.data.nativeProtocol !== NATIVE_PROTOCOL) {
        clearTimeout(timeout);
        setError("This hosted runtime does not support native apps yet. Update the hosted app runtime and reload.");
        return;
      }
      // The shell answered: now the engine is decided, from what it serves and what this page holds.
      // `null` means the document that was mounted cannot serve what was asked for — the host
      // document, whose shell did not announce host-js — and there is nothing to fall back to on it.
      const runsSiteZipp = event.data.zippGlue === 1;
      if (webContainer !== (event.data.webContainer === 1)) {
        clearTimeout(timeout);
        setError("Update the hosted runtime to open this app format.");
        return;
      }
      const chosen = webContainer ? "web-container" : chooseFrameEngine(engineId ? { id: engineId } : undefined, event.data.engines, engineIdentity, runsSiteZipp);
      // A frame built with this page's ZIPP runs these bytes on the glue it carries, as it always did.
      // One built with another ZIPP that runs the site's own (SoftN v0.0.36 on, ready's `zippGlue: 1`)
      // is sent this site's glue and torch package from its ZIPP folder with the bytes, so it runs the
      // ZIPP this site has. Only then: a site whose server does not answer the ZIPP folder yet keeps
      // working for as long as its ZIPP is the runtime's. Any other frame is out of date.
      const sameZipp = chosen !== null && sameIdentity(announcedIdentity(event.data, chosen), engineIdentity(chosen));
      const siteZipp = chosen !== null && !sameZipp && runsSiteZipp && engineNeedsBytes(chosen);
      if (chosen === null || (!webContainer && !sameZipp && !siteZipp)) {
        clearTimeout(timeout);
        setError("This app runtime is out of date. Please update the hosted app runtime and reload.");
        return;
      }
      initializing = true;
      // Skip the optional SDK lookup for other apps. Only the site configuration
      // matching the server-issued app ID can enable the bridge.
      const narratorHost = webContainer && event.data.narratorHost === 1 && !plugin && !!hostRef.current?.narrator
        && Object.hasOwn(openClient, 'useNarrator.js') && !!mountNative && await isInstalledNarrator(mountNative.storageScope.appId);
      if (!isCurrentMount() || expired) return;
      takesBytes = event.data.mediaBytes === 1;
      // Host JavaScript is the runtime document's own engine: nothing is fetched, nothing is
      // hashed and no bytes are put in `init`. The frame never asks for bytes it would then have
      // to decide what to do with.
      let zippWasm: ArrayBuffer | undefined;
      if (!webContainer && engineNeedsBytes(chosen)) {
        try {
          zippWasm = await getEngineBytes(chosen);
        } catch (reason) {
          clearTimeout(timeout);
          if (isCurrentMount()) setError(reason instanceof Error ? reason.message : "The app engine could not be loaded.");
          initializing = false;
          return;
        }
      }
      if (!isCurrentMount() || expired) return;
      const extConfig = webContainer && typeof api.getRuntimeExtensionsConfig === "function"
        ? await loadRuntimeExtensionsConfig()
        : null;
      if (!isCurrentMount() || expired) return;
      const acknowledgedStorage = !!storage && event.data.storageProtocol === 1;
      let savedStorage: Record<string, string> | undefined;
      // What the store this map is kept in holds (nativeAppStorage): IndexedDB's are the frame's to
      // be told, localStorage's are the ones it already keeps.
      let limits: NativeStorageLimits | undefined;
      try {
        if (storage) { savedStorage = await storage.read(); limits = await storage.storageLimits(); }
      } catch (reason) {
        if (!isCurrentMount() || expired) return;
        clearTimeout(timeout);
        initializing = false;
        const failure = reason instanceof NativeStorageError ? reason : null;
        const exportable = failure?.code !== "unavailable" && !!(await readRaw(storage));
        if (!isCurrentMount()) return;
        setStorageIssue({ key: frameKey, message: failure?.message ?? "This app's saved browser session could not be read.", exportable });
        setError(failure?.code === "unavailable" ? "Browser storage is not available, so this app cannot keep a session here. Check browser privacy settings and reload." : "This app’s saved browser session could not be read, so the app was not started.");
        return;
      }
      if (!isCurrentMount() || expired) return;
      const largeStorage = !!limits && limits.value > SMALL_STORAGE_LIMITS.value;
      setStorageIssue(null);
      setError("");
      channel = new MessageChannel();
      channel.port1.onmessage = async (event) => {
        if (!isCurrentMount()) {
          retireGuest();
          return;
        }
        if (event.data?.type === "shown") {
          frameShown = true;
          setShownKey(frameKey);
          return;
        }
        // The frame's one answer to a version it was handed: only its `id` (one this mount sent and
        // still waits on) and its `outcome` are read.
        if (event.data?.type === "updated") {
          settleUpdate(event.data.id, event.data.outcome);
          return;
        }
        // Where the app now is (SoftN's `places: 1`). Passed on only in the shape a place has.
        if (event.data?.type === "place") {
          const place: unknown = event.data.place;
          if (isValidAppPlace(place)) placeRef.current.onPlace?.(place);
          return;
        }
        // A link the person clicked to another site, a mail address or a phone number (SoftN's
        // `links: 1`): read again here, it is the frame's word, and shown over the app until the
        // person opens it or puts it away. A newer one takes its place. Only right after a press of
        // the person's: a press in the frame is this page's too (a frame's user activation reaches
        // its parents), and an app whose code runs in the frame's own scripts can hand a link on
        // with no click, at a moment of its choosing. A browser that cannot say shows it. An address on
        // this site is no other site's, and is not offered.
        if (event.data?.type === "link") {
          const activation = (navigator as Navigator & { userActivation?: { isActive: boolean } }).userActivation;
          if (activation && !activation.isActive) return;
          const link = outsideLinkOf(event.data.href, window.location.origin);
          if (link) setOutside({ key: frameKey, link });
          return;
        }
        if (event.data?.type === "console") {
          if (consoleCount >= MAX_CONSOLE_MESSAGES) return;
          const rawLevel = event.data.level;
          const level: SoftnConsoleEntry["level"] =
            rawLevel === "info" || rawLevel === "warn" || rawLevel === "error" || rawLevel === "debug" ? rawLevel : "log";
          const text = typeof event.data.text === "string" ? event.data.text.slice(0, 1600) : "";
          if (text) {
            consoleCount++;
            if (level === "error") console.error(`[SoftN:${slug}]`, text);
            else if (level === "warn") console.warn(`[SoftN:${slug}]`, text);
            else console.debug(`[SoftN:${slug}]`, text);
            debugRef.current.onConsole?.({ level, text, at: Date.now() });
          }
          return;
        }
        if (event.data?.type === "error") {
          const reason = typeof event.data.reason === "string" && event.data.reason.trim()
            ? event.data.reason.trim().slice(0, 600)
            : "The app encountered an error.";
          const file = typeof event.data.file === "string" && event.data.file.trim()
            ? event.data.file.trim().slice(0, 240)
            : undefined;
          const line = typeof event.data.line === "number" && Number.isFinite(event.data.line) && event.data.line > 0
            ? Math.floor(event.data.line)
            : undefined;
          const column = typeof event.data.column === "number" && Number.isFinite(event.data.column) && event.data.column > 0
            ? Math.floor(event.data.column)
            : undefined;
          const snippet = typeof event.data.snippet === "string" && event.data.snippet.trim()
            ? event.data.snippet.slice(0, 1500)
            : undefined;
          const stack = typeof event.data.stack === "string" && event.data.stack.trim()
            ? event.data.stack.slice(0, 2400)
            : undefined;
          const phase = typeof event.data.phase === "string" ? event.data.phase : undefined;
          const loc = file ? `${file}${line ? `:${line}${column ? `:${column}` : ""}` : ""}` : "";
          const dedupeKey = `${phase ?? ""}:${loc}:${reason}`;
          if (!seenErrors.has(dedupeKey) && seenErrors.size < MAX_ERROR_MESSAGES) {
            seenErrors.add(dedupeKey);
            const headline = `[SoftN:${slug}] ${loc ? `${loc} — ` : ""}${reason}`;
            if (snippet || stack || loc) {
              console.groupCollapsed(headline);
              if (loc) console.debug("Location:", loc);
              if (snippet) console.debug(`Source:\n${snippet}`);
              if (stack) console.debug(`Stack:\n${stack}`);
              console.groupEnd();
            } else {
              console.error(headline);
            }
            const problem: SiteProblem = { kind: "error", text: reason };
            if (file) problem.file = file;
            if (line) problem.line = line;
            if (column) problem.column = column;
            if (snippet) problem.snippet = snippet;
            if (stack) problem.stack = stack;
            if (phase) problem.phase = phase;
            debugRef.current.onProblem?.(problem);
          }
          // An app that failed after its first page was drawn is still on screen and shows what
          // went wrong inside it (SoftN v0.0.28 says `phase`); once `frameShown` is true, never
          // allow an untrusted guest error message to hijack the parent load-failure alert banner.
          if (phase !== "runtime" && !frameShown) {
            setError(
              loc
                ? `The app could not load (${loc}): ${reason}`
                : "The app could not load. Check its interface and logic files.",
            );
          }
          return;
        }
        const { id, action, input } = event.data ?? {};
        if (
          event.data?.type !== "call" ||
          !Number.isSafeInteger(id) ||
          typeof action !== "string" ||
          !/^[a-z][a-zA-Z0-9_-]{0,63}$/.test(action)
        )
          return;
        const reply = (result: unknown) => {
          if (isCurrentMount()) channel?.port1.postMessage({ id, result });
        };
        const inputLimit = mountNative && !plugin && action === "formlogicUpload" ? NATIVE_UPLOAD_INPUT
          : mountNative && (action === "nativeRequest" || action === "containerHttp") ? NATIVE_REQUEST_INPUT
          : storage && action === "nativeStorage" && limits ? Math.max(32768, limits.input) : 32768;
        if (!input || typeof input !== "object" || Array.isArray(input)) {
          reply({ error: "Invalid action input." });
          return;
        }
        if (exceedsInputLimit(input, inputLimit)) {
          // A container's HTTP call over the limit is the body it carries: the app is told 413, as
          // the server tells it for one this page lets through and the server finds too large.
          reply(webContainer && mountNative?.containerBackend === "host" && action === "containerHttp"
            ? containerRefusal(413, "Payload Too Large", "Request body too large")
            : { error: "Invalid action input." });
          return;
        }
        // A save is answered at once from this page's storage, so it is not held to the four
        // backend calls: a screen busy with its own calls had its saves refused. The frame sends
        // saves in a lane of their own when told it may (`storageLane` below).
        // Only where this mount has storage: in a hosted app without it a call by that name is an
        // ordinary action, a request to the server, and is counted like the rest.
        const counted = !(storage && action === "nativeStorage");
        if (counted && inFlight >= 4) {
          // A fifth request to the app's backend is "too many requests" to the app, as its host says it.
          reply(mountNative && action === "nativeRequest" ? { result: nativeTooManyRequests(NATIVE_IN_FLIGHT_RETRY_SECONDS) } : { error: "Please wait for the current request." });
          return;
        }
        if (counted) inFlight++;
        try {
          if (webContainer && action === "containerEngine") {
            const installed = engineIdentity("zipp-web-python");
            if (typeof installed !== "object" || installed.sha256 !== input.sha256) throw new Error("The full engine and hosted runtime need matching releases.");
            reply({ result: await getEngineBytes("zipp-web-python") });
            return;
          }
          if (storage && action === "nativeStorage") {
            if (input.operation === "batch" && !acknowledgedStorage) throw new Error("This app runtime does not support acknowledged storage batches.");
            // The trusted auth generation and mount are checked BEFORE the
            // mutation, rather than only when replying to the app afterward.
            if (!isCurrentMount()) { retireGuest(); return; }
            reply({ result: await storage.mutate(input) });
            return;
          }
          if (webContainer && mountNative?.containerBackend === "host" && action === "containerHttp") {
            const path = typeof input.path === "string" ? input.path : "";
            const method = typeof input.method === "string" ? input.method.toUpperCase() : "GET";
            if (
              !path.startsWith("/")
              || path.startsWith("//")
              || path.length > 2048
              || path.includes("..")
              || path.includes("\\")
              || /(?:%2e|%2f|%5c)/i.test(path)
              || hasControlChars(path)
            ) {
              throw new Error("Invalid container request path");
            }
            const cleanHeaders: Record<string, string> = {};
            if (input.headers && typeof input.headers === "object" && !Array.isArray(input.headers)) {
              for (const [k, v] of Object.entries(input.headers as Record<string, unknown>)) {
                const lk = k.trim().toLowerCase();
                if (!CONTAINER_HEADER_NAME_RE.test(lk) || lk.startsWith("x-formlogic") || lk.startsWith("x-forwarded-") || lk.startsWith("proxy-") || lk.startsWith("sec-") || BLOCKED_CONTAINER_HEADERS.has(lk)) continue;
                if (typeof v === "string" && v.length <= 8192) cleanHeaders[lk] = v.replace(/[\r\n\0]+/g, "");
              }
            }
            // A query over the server's bound is refused whole. Cut to fit, it reached the app's
            // backend as another request than the one the app made, half a parameter and all.
            const query = typeof input.query === "string" ? input.query : "";
            if (query.length > CONTAINER_QUERY_LIMIT) {
              reply(containerRefusal(414, "URI Too Long", "Query string too long"));
              return;
            }
            const result = await api.runNativeContainerRequest(slug, {
              method,
              path,
              query,
              headers: cleanHeaders,
              bodyBase64: typeof input.bodyBase64 === "string" ? input.bodyBase64 : "",
            }, controller.signal, clientEngine, !!mountNative.visitor);
            if (isCurrentMount() && engineChanged(result)) void remountOnNewEngine();
            reply(result.error ? { error: result.error } : result.data);
            return;
          }
          if (mountNative && !(webContainer && mountNative.containerBackend === "host") && action === "nativeRequest") {
            if (typeof input.url !== "string" || !input.options || typeof input.options !== "object" || Array.isArray(input.options)) throw new Error("Invalid app request");
            const url = new URL(input.url, window.location.origin);
            if (url.origin !== window.location.origin && !mountNative.origins?.includes(url.origin)) throw new Error("This URL is not part of the app backend");
            const options = input.options as Record<string, unknown>;
            // Upper-cased as a browser's fetch sends it: `post` from a frame before SoftN v0.0.28 was refused.
            const result = await api.runNativeRequest(slug, { path: url.pathname, query: Object.fromEntries(url.searchParams), method: String(options.method || "GET").toUpperCase(), headers: options.headers || {}, body: options.body || {} }, controller.signal, clientEngine, !!mountNative.visitor);
            if (isCurrentMount() && engineChanged(result)) void remountOnNewEngine();
            reply(result.error ? nativeRefusal(result) : result.data);
            return;
          }
          if (mountNative && plugin && action === "pluginContext") {
            reply({ result: plugin.context });
            return;
          }
          if (mountNative && plugin && action === "pluginDone") {
            invalidate();
            plugin.onDone();
            return;
          }
          // The site's camera check, for a plugin granted the camera: this page opens it outside the
          // frame, which cannot have the camera. The frame learns only that it opened.
          if (mountNative && plugin?.onCamera && action === "pluginCamera") {
            plugin.onCamera();
            reply({ result: { opened: true } });
            return;
          }
          // Sandboxed per-app file uploads (FormLogic inspects magic bytes, enforces policy & quotas).
          if (mountNative && !plugin && action === "formlogicUpload") {
            const anonymousUploads = mountNative.access !== "members" && !mountNative.allowCredentialedUploads;
            const op = typeof input.op === "string" ? input.op : "upload";
            if (op === "list") {
              const folder = typeof input.folder === "string" ? input.folder : undefined;
              const res = await api.listAppRuntimeUploads(slug, folder, controller.signal, !!mountNative.visitor, anonymousUploads);
              reply(res.error ? { error: res.error } : { result: res.data });
              return;
            }
            if (op === "delete") {
              const uploadId = typeof input.id === "string" ? input.id.trim() : "";
              if (!UPLOAD_ID_RE.test(uploadId)) throw new Error("Invalid upload id.");
              const res = await api.deleteAppRuntimeUpload(slug, uploadId, controller.signal, !!mountNative.visitor, anonymousUploads);
              reply(res.error ? { error: res.error } : { result: res.data });
              return;
            }
            if (uploadsInFlight >= MAX_UPLOAD_IN_FLIGHT) {
              reply({ error: "Please wait for the current upload to finish." });
              return;
            }
            uploadsInFlight++;
            try {
              const filename = typeof input.filename === "string" ? input.filename : "upload.bin";
              const contentBase64 = typeof input.contentBase64 === "string" ? input.contentBase64 : "";
              const mimeType = typeof input.mimeType === "string" ? input.mimeType : undefined;
              const folder = typeof input.folder === "string" ? input.folder : undefined;
              const res = await api.uploadAppRuntimeFile(slug, { filename, contentBase64, mimeType, folder }, controller.signal, !!mountNative.visitor, anonymousUploads);
              reply(res.error ? { error: res.error } : { result: res.data });
            } finally {
              uploadsInFlight--;
            }
            return;
          }
          // FormLogic's wallet, for an app that takes payments: opened by this page over the frame,
          // and answered when the person closes it. The frame hears the balance, never the sheet.
          const openWallet = onWalletRef.current;
          if (mountNative && !plugin && mountNative.wallet && openWallet && action === "formlogicWallet") {
            if (input.op !== "open") throw new Error("Unknown wallet action.");
            const closed = await openWallet();
            if (isCurrentMount()) reply({ result: closed });
            return;
          }
          // What else FormLogic's own page does for an app (`host`): never for a plugin's page. Each
          // is the page's to do where the person sees it; the frame hears only how it went.
          const page = mountNative && !plugin ? hostRef.current : undefined;
          if (mountNative && action.startsWith("narrator")) {
            if (!narratorHost || !page?.narrator) throw new Error("Narrator is unavailable for this app.");
            if (action === 'narratorCompanionLayout') {
              const panel = companionSlot.current;
              if (!panel) throw new Error('The companion panel is unavailable.');
              companion ??= createCompanionPanel(panel, () => hostRef.current?.readAvatarSpeech?.() ?? null);
              reply({ result: await companion.update(input) }); return;
            }
            if (action === 'narratorStudioStatus') { reply({ result: narratorStudio?.status() ?? { open: false } }); return; }
            if (action === 'narratorStudioLayout') {
              if (narratorStudio?.status().open && narratorStudio.status().projectId === input.projectId && designerSlot.current) {
                positionNarratorStudio(designerSlot.current, input.layout);
              }
              reply({ result: true }); return;
            }
            if (action === 'narratorStudioSave' || action === 'narratorStudioClose' || action === 'narratorStudioDownload' || action === 'narratorStudioPrompt') {
              if (!narratorStudio) throw new Error('Open a designer project first.');
              const result = action === 'narratorStudioSave' ? await narratorStudio.save(input.projectId)
                : action === 'narratorStudioClose' ? await narratorStudio.dismiss(input.projectId)
                : action === 'narratorStudioDownload' ? await narratorStudio.download(input.projectId)
                : await narratorStudio.prompt(input.projectId, input.messageId, input.text);
              if (isCurrentMount()) reply({ result });
              return;
            }
            if (action === 'narratorStudioMessage' || action === 'narratorStudioControl') {
              if (!narratorStudio) throw new Error('Open a Studio project first.');
              const result = action === 'narratorStudioControl'
                ? await narratorStudio.control(input.projectId, input.runId, input.command, input.questionId)
                : await narratorStudio.message(input.projectId, input.runId, input.messageId, input.text);
              if (isCurrentMount()) reply({ result });
              return;
            }
            if (action === 'narratorStudioOpen') {
              const { createNarratorStudio } = await import('./narratorStudio');
              if (!isCurrentMount()) return;
              const panel = designerSlot.current;
              if (!panel) throw new Error('The designer panel is unavailable.');
              if (narratorStudio?.status().open) throw new Error('A designer project is already open.');
              positionNarratorStudio(panel, input.layout);
              narratorStudio ??= createNarratorStudio(async (path, body, signal) => {
                if (!isCurrentMount()) throw new Error('The Narrator session has changed. Reopen the designer.');
                const url = new URL(path, window.location.origin);
                const call = await api.runNativeRequest(slug, {
                  method: body ? 'POST' : 'GET', path: url.pathname, query: Object.fromEntries(url.searchParams), body: body ?? {},
                }, signal, clientEngine, !!mountNative.visitor);
                if (!isCurrentMount()) throw new Error('The Narrator session has changed.');
                if (engineChanged(call)) void remountOnNewEngine();
                if (call.error) throw new Error(call.error);
                const result = call.data?.result.body as { ok?: boolean; error?: { message?: string }; data?: Record<string, unknown> } | undefined;
                if (!result?.ok || !result.data) throw new Error(result?.error?.message || 'FormLogic could not complete the Studio request.');
                return result.data;
              }, panel, state => { if (!state.open) panel.hidden = true; });
              try {
                const result = await narratorStudio.open(input.projectId, input.brief, input.kind);
                if (isCurrentMount()) reply({ result });
              } catch (reason) { panel.hidden = true; throw reason; }
              return;
            }
            reply({ result: await page.narrator(action, input) });
            return;
          }
          if (page && action === "formlogicHost") {
            if (input.op !== "abilities") throw new Error("Unknown host action.");
            reply({ result: page.abilities() });
            return;
          }
          // Listening: the page opens the microphone and shows that it has. `stop` waits for the
          // speech server, inside the frame's own deadline; the rest answer at once.
          if (page && action === "formlogicDictate") {
            const answer = await page.dictate(input);
            if (isCurrentMount()) reply({ result: answer });
            return;
          }
          // An app this one made, offered to the person: the page asks them, and fetches its files
          // from this app's backend only on their yes.
          if (page && action === "formlogicAddApp") {
            reply({ result: page.addApp(input, readFromApp) });
            return;
          }
          // Workspace bridge: never for plugins, never for public (`access: 'application'`) third-party
          // native apps (which must not read ambient-cookie form data or navigate the parent page), and
          // never for unverified hosted mounts lacking a current hostedAdmission.
          if (
            !plugin
            && (workspaceOnly || (mountNative ? mountNative.access === "members" : isHostedAdmissionCurrent(hosted, slug)))
            && ["workspaceInfo", "workspaceRecords", "workspaceOpen", "workspaceDashboard"].includes(action)
          ) {
            reply({ result: await workspaceBridge(slug, action, input, (path) => {
              if (!isCurrentMount()) return;
              invalidate();
              navigate(path);
            }, isCurrentMount) });
            return;
          }
          // The guest cannot supply or replace admission; built-in workspace and native
          // bridges have no implicit permission to call private hosted actions.
          if (workspaceOnly || !isHostedAdmissionCurrent(hosted, slug)) {
            reply({ error: HOSTED_ACTOR_ERROR }); return;
          }
          const result = await api.runHostedAction(
            slug,
            action,
            input,
            controller.signal,
            clientEngine,
            hosted.actor,
          );
          if (!isCurrentMount()) return;
          if (result.transportFailure) {
            reply({ error: 'The request could not be completed. Try again.' }); return;
          }
          if (!sameHostedActor(hosted.actor, result.error ? result.actor : result.data?.actor) ||
              ['actor_changed', 'actor_context_required', 'actor_context_unavailable'].includes(result.code || '')) {
            quarantine(); return;
          }
          if (isCurrentMount() && engineChanged(result)) void remountOnNewEngine();
          reply(result.error ? { error: result.error } : { result: result.data?.result });
        } catch (reason) {
          if (action === "nativeStorage" && reason instanceof NativeStorageError && reason.code === "stale" && isCurrentMount()) {
            toast.warning("This app changed in another tab", "It has reopened with the latest saved data. Your last change was not saved.");
            setStorageEpoch((epoch) => epoch + 1);
          }
          // Answered first: what follows reads the store, and the app's save must not wait on it.
          reply({ error: reason instanceof Error ? reason.message : "The request could not be completed." });
          if (action === "nativeStorage" && reason instanceof NativeStorageError && ["corrupt", "too-large", "unavailable"].includes(reason.code) && isCurrentMount()) {
            const exportable = reason.code !== "unavailable" && !!(await readRaw(storage));
            if (isCurrentMount()) {
              setStorageIssue({ key: frameKey, message: reason.message, exportable });
              setError("This app's browser data could not be saved. Export or reset it before continuing.");
            }
          }
        } finally {
          if (counted) inFlight--;
        }
      };
      frame.current?.contentWindow?.postMessage(
        {
          type: "formlogic:init",
          client: openClient,
          appId: mountNative ? nativeFrameAppId(mountNative.storageScope?.appId ?? slug) : `hosted-${slug}-${mountVersion}`,
          native: !!mountNative,
          // Each file's bytes for a frame that takes them (mediaForFrame); base64 for one before it.
          assets: mediaForFrame(openAssets, takesBytes),
          storage: savedStorage,
          ...(acknowledgedStorage ? { storageProtocol: 1 } : {}),
          // Saves are not counted against the four calls above, so the frame (SoftN v0.0.28 on)
          // may send them in a lane of their own; an older frame ignores the key.
          ...(storage ? { storageLane: true } : {}),
          // What the app may do beyond its own frame: files, where granted (a SoftN v0.0.33 frame reads it;
          // an older one grants nothing, as it always did).
          ...(mountNative?.files ? { permissions: { files: true } } : {}),
          // How much the map may hold where it is kept in IndexedDB: a frame from SoftN v0.0.33
          // raises its own limits to these, an older one keeps the small ones it always had,
          // which this side still takes.
          ...(largeStorage && limits ? { storageLimits: { value: limits.value, entries: limits.entries, map: limits.map, input: limits.input, queued: limits.queued } } : {}),
          dark: document.documentElement.classList.contains("dark"),
          // Where to start, for a frame that follows the app's page links and so knows its places.
          // Without the address's query: the frame refuses a place with a `?` in it and opens the
          // main page, so a link that came with `?utm_source=…` on it landed on the wrong page.
          ...(event.data.places === 1 && isValidAppPlace(placeRef.current.initialPlace) ? { place: placeWithoutQuery(placeRef.current.initialPlace) } : {}),
          // The id alone: the shell serves engines by name and refuses one it does not, so an
          // object here would arrive as "[object Object]" and be refused. A shell from before the
          // handshake ignores the key and runs what it always ran.
          engine: chosen,
          ...(narratorHost ? { narratorHost: 1 } : {}),
          ...(webContainer ? { python: !engineId || engineId === "zipp-web-python" } : {}),
          ...(webContainer && mountNative?.containerBackend === "host" ? { containerBackend: "host" } : {}),
          ...(webContainer && extConfig?.installed
            ? {
                extensionRuntime: {
                  catalogueUrl: extConfig.catalogueUrl || "/extensions/catalogue.json",
                  usageMode: "commercial-production",
                  hostname: window.location.hostname,
                  allowExperimental: extConfig.allowExperimental === true,
                  preAcceptedLicense: extConfig.preAcceptedLicense === true,
                  requireLicenseAcceptance: extConfig.preAcceptedLicense !== true,
                  showLicenseNotice: showExtensionLicenseNotice,
                  ...(extConfig.entitlementToken ? { entitlementToken: extConfig.entitlementToken } : {}),
                  ...(extConfig.trustedEntitlementKeys && extConfig.trustedEntitlementKeys.length > 0
                    ? { trustedEntitlementKeys: extConfig.trustedEntitlementKeys }
                    : {}),
                },
              }
            : {}),
          // Clone the public bytes; never transfer/detach the page's cache. The key is ABSENT,
          // not undefined, for an engine that needs none: a structured clone carries an explicit
          // undefined across, and the host document must not be sent an engine field at all.
          ...(zippWasm ? { zippWasm } : {}),
          // The glue and torch package of the ZIPP those bytes are, in this site's ZIPP folder, each
          // with the digest the frame checks before it imports or runs it.
          ...(siteZipp && zippWasm ? (({ glue, torch }) => ({ zippGlue: glue, ...(torch ? { zippTorch: torch } : {}) }))(hostZippFiles()) : {}),
        },
        "*",
        [channel.port2],
      );
      port.current = channel.port1;
      const wrapper = frame.current?.parentElement;
      if (narratorHost && wrapper?.hasAttribute("data-bare")) fitNarratorViewport(wrapper, controller.signal);
      // A frame from SoftN v0.0.39 on takes a newer version of the app's files while it runs
      // (ready's `update: 1`), once it has said `shown`; an older one is opened again, as always.
      takesUpdates = event.data.update === 1;
      handUpdate.current = hand;
      clearTimeout(timeout);
      // A frame before SoftN v0.0.34 never says `shown`: it is uncovered at once, as before. One that
      // does is uncovered by it, or after 45 seconds whatever happened, so nothing is hidden for good.
      if (event.data.shown !== 1) setShownKey(frameKey);
      else uncover = window.setTimeout(() => { if (isCurrentMount()) setShownKey(frameKey); }, 45_000);
    }
    let uncover: number | undefined;
    window.addEventListener("message", receive);
    return () => {
      active = false;
      window.clearTimeout(uncover);
      unsubscribe();
      invalidate();
      stopChanges();
      window.removeEventListener("storage", noteOtherTab);
      window.removeEventListener("focus", reopenIfOld);
      document.removeEventListener("visibilitychange", reopenIfOld);
      window.removeEventListener("message", receive);
      if (invalidateMount.current === invalidate) invalidateMount.current = null;
      if (recovery.current?.key === frameKey) recovery.current = null;
    };
  }, [slug, mountClient, mountVersion, mountNative, webContainer, storageEpoch, engineId, engineRevision, admission, blocked, decided, frameKey, mountBase, hosted, workspaceOnly, actorRefused, hostedAdmissionId, plugin, showExtensionLicenseNotice]);
  // Forward browser Back/Forward navigation from the parent page into the running SoftN frame.
  useEffect(() => {
    if (!navigateTo || blocked || actorRefused || !port.current) return;
    if (!isValidAppPlace(navigateTo.place)) return;
    // As a place is handed at the start: with no query, which the frame takes for its main page.
    try { port.current.postMessage({ type: "formlogic:navigate", to: placeWithoutQuery(navigateTo.place) }); } catch { /* Frame may not support navigate yet. */ }
  }, [navigateTo, blocked, actorRefused]);
  // A newer version to hand to the frame on screen, once: when it arrives, or when the app it is for
  // has drawn. A frame that cannot be handed one answers `reopen` here, at once.
  const onScreen = shownKey === frameKey;
  useEffect(() => {
    if (!update || !onScreen || blocked || actorRefused) return;
    if (handed.current?.key === frameKey && handed.current.version === update.version) return;
    handed.current = { key: frameKey, version: update.version };
    // A version for another engine than this frame runs on is never handed to it. (This mount's
    // engine: the props', or the one a refused action had the frame reopened on.)
    if ((update.engine?.id ?? "") !== engineId || (update.engine?.revision ?? "") !== engineRevision) { onUpdateRef.current?.(update.version, "reopen"); return; }
    if (mountNative && usesWebContainer(update.client) !== webContainer) { onUpdateRef.current?.(update.version, "reopen"); return; }
    // The frame opened with this very version: an earlier frame of this mount took it, or the
    // server's new engine decision brought it (the override).
    if ((taken.current?.base === mountBase && taken.current.version === update.version) || (!taken.current && mountVersion === update.version)) { onUpdateRef.current?.(update.version, "taken"); return; }
    if (!handUpdate.current?.(update)) onUpdateRef.current?.(update.version, "reopen");
  }, [update, onScreen, blocked, actorRefused, frameKey, mountBase, engineId, engineRevision, mountVersion, mountNative, webContainer]);
  // Every engine: the first load is the frame starting, a second is the document being replaced
  // under it. Counted per frame, so a remount (new source, reset data, a new engine) starts over.
  const countLoad = () => {
    if (blocked || !isSessionGenerationCurrent(admission)) return;
    if (loads.current.key !== frameKey) loads.current = { key: frameKey, count: 0 };
    if (++loads.current.count < 2) return;
    invalidateMount.current?.();
    // The frame is gone: a boot that never finished is not news on top of that.
    clearTimeout(booting.current);
    setTripped(frameKey);
  };
  const exportSavedData = async () => {
    const current = recovery.current;
    if (blocked || current?.key !== frameKey || !current.isCurrent()) return;
    const raw = await readRaw(current.storage);
    if (raw === null || !current.isCurrent()) return;
    const url = URL.createObjectURL(new Blob([raw], { type: "application/json" }));
    const link = document.createElement("a");
    link.href = url;
    link.download = `${slug}-browser-data.json`;
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  };
  const resetSavedData = async () => {
    const current = recovery.current;
    if (blocked || current?.key !== frameKey || !current.isCurrent()) return;
    if (!window.confirm("Reset this app’s saved browser data on this device? Export it first if you may need it.")) return;
    if (!current.isCurrent()) return;
    current.retireGuest();
    try { await current.storage.reset(); } catch (reason) { setError(reason instanceof Error ? reason.message : "Browser storage is not available."); return; }
    current.invalidate();
    setStorageIssue(null);
    setError("");
    setStorageEpoch((epoch) => epoch + 1);
  };
  return (
    <div className={`flex h-full min-w-0 flex-col overflow-hidden bg-white dark:bg-slate-950 ${bare ? "" : "min-h-[420px] rounded-2xl border border-slate-200 dark:border-slate-700"}`}>
      {!blocked && error && (
        <div
          role="alert"
          className="bg-amber-50 p-4 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-200"
        >
          <p>{error}</p>
          {storageIssue?.key === frameKey && (
            <div className="mt-3 space-y-2">
              <p>{storageIssue.message}</p>
              <div className="flex flex-wrap gap-2">
                {storageIssue.exportable && (
                  <button type="button" className="min-h-11 rounded-lg border border-amber-300 px-3 font-medium dark:border-amber-700" onClick={exportSavedData}>
                    Export saved data
                  </button>
                )}
                <button type="button" className="min-h-11 rounded-lg border border-amber-300 px-3 font-medium dark:border-amber-700" onClick={resetSavedData}>
                  Reset saved data
                </button>
              </div>
            </div>
          )}
        </div>
      )}
      {blocked ? <p role="alert" className="p-4 text-sm">{mountNative ? "This app's browser storage access could not be verified. Please reload or sign in again." : HOSTED_ACTOR_ERROR}</p> : actorRefused ? null : navigated ? (
        <div role="alert" className="bg-amber-50 p-4 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-200">
          <p>This app tried to navigate away and was stopped</p>
          {/* A new frame for the same app: what it saved in this browser is still there. */}
          <button type="button" className="mt-3 min-h-11 rounded-lg border border-amber-300 px-3 font-medium dark:border-amber-700" onClick={() => setReopened((count) => count + 1)}>
            Open the app again
          </button>
        </div>
      ) : (
        <div data-bare={bare ? "" : undefined} className={`relative isolate flex min-h-0 w-full flex-1 flex-col overflow-hidden ${bare ? "" : "min-h-[420px]"}`}>
        <iframe
          key={frameKey}
          ref={frame}
          title="Hosted app"
          // The document the SERVER's decision needs, chosen before the frame loads because it is
          // the document that decides the shell's policy. `frameKey` carries the engine id, so a
          // decision that changes builds a new frame on the right document rather than reusing one.
          src={frameSource(engineId, webContainer)}
          // The containment, for EVERY engine and unchanged by any of them. Scripts and nothing
          // else: the frame keeps an opaque origin, so it has none of this origin's cookies,
          // storage or DOM, and no popups, top-level navigation, forms or downloads. Host
          // JavaScript relaxes the shell's own policy by one token; it does not touch this.
          // check-security-invariants.mjs pins this literal, and the token it must never contain.
          // A file the app saves is a download, which the sandbox blocks unless it allows them: only for
          // an app granted files, and that frame keeps everything else above.
          sandbox={mountNative?.files ? "allow-scripts allow-downloads" : "allow-scripts"}
          referrerPolicy="no-referrer"
          className={`w-full flex-1 border-0 ${bare ? "" : "min-h-[420px]"}`}
          onLoad={countLoad}
        />
        {mountNative && webContainer && !plugin && <div ref={designerSlot} hidden className="absolute overflow-hidden rounded-b-xl" data-narrator-designer="" />}
        {mountNative && webContainer && !plugin && <div ref={companionSlot} hidden aria-hidden="true" className="pointer-events-none absolute overflow-hidden rounded-full" />}
        {mountNative && !error && shownKey !== frameKey && <AppSplash look={mountNative.look} className="absolute inset-0" />}
        {outside?.key === frameKey && <OutsideLinkBar link={outside.link} onClose={() => setOutside(null)} />}
        </div>
      )}
    </div>
  );
}
