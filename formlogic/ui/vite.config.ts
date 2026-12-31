import { existsSync, readFileSync, statSync } from 'node:fs'
import { resolve as resolvePath, sep as pathSep } from 'node:path'
import { fileURLToPath } from 'node:url'

import { defineConfig, loadEnv } from 'vite'
import react from '@vitejs/plugin-react'
import { VitePWA } from 'vite-plugin-pwa'
import { replayKeepingUnanswered } from './src/lib/swReplay.ts'
import { serverOnlyFiles } from './src/lib/swPrecache.ts'
import { isPublicFormNavigation } from './src/lib/swRoutes.ts'

// Baseline Content-Security-Policy for the app shell (E2EE plan §14 — a P3 gate).
// Injected at BUILD time only: dev mode needs Vite's inline React-refresh preamble,
// which a meta CSP would break. Deliberate allowances:
//   - 'wasm-unsafe-eval': the zipp form-logic VM, esbuild-wasm (Studio screen
//     compiler) and libsodium (private-form crypto) all instantiate WASM.
//   - fonts.googleapis.com / fonts.gstatic.com: the shell webfonts.
//   - www.paypal.com (+ subdomains): the Billing page's PayPal SDK + button iframes.
// NO 'unsafe-eval' for scripts (custom screens run in sandboxed iframes with their
// own strict SCREEN_CSP, see scripts/check-security-invariants.mjs).
// The API is same-origin by default, but VITE_API_URL may be an ABSOLUTE URL
// (e.g. http://api.formlogic.local/api) — its origin is then added to
// connect-src/img-src/media-src or every API call + API-served image breaks.
// frame-ancestors can't be set via <meta> and must stay a server header.
/**
 * Loopback origins the SPA may talk to, one per supported desktop runtime.
 *
 * Lives beside the CSP because this list decides whether the browser will even
 * attempt the request; the client-side candidate list is inert without it.
 */
const DESKTOP_LOOPBACK_ORIGINS = ['http://127.0.0.1:17872', 'http://127.0.0.1:17972']

function buildAppShellCsp(apiUrl: string | undefined): string {
  let apiOrigin = ''
  if (apiUrl && /^https?:\/\//.test(apiUrl)) {
    try {
      apiOrigin = ` ${new URL(apiUrl).origin}`
    } catch {
      apiOrigin = ''
    }
  }
  return [
    "default-src 'self'",
    // Cloudflare may inject its analytics beacon when enabled by the site owner.
    // The optional guide SDK, voice WASM and neural model are local. Keep
    // bot.computer for users who explicitly select the official asset host.
    // This permits those providers in the shell; it does not install analytics or
    // relax the isolated app/custom-screen runtime policies.
    "script-src 'self' 'wasm-unsafe-eval' https://www.paypal.com https://static.cloudflareinsights.com https://bot.computer",
    "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com",
    "font-src 'self' data: https://fonts.gstatic.com",
    `img-src 'self' data: blob:${apiOrigin} https://www.paypal.com https://www.paypalobjects.com`,
    `media-src 'self' data: blob:${apiOrigin}`,
    // The loopback bridge of every supported desktop runtime (detection probe,
    // pairing, connector/AI lanes, SSE) — without these the browser refuses the
    // fetch BEFORE making it, so a perfectly healthy desktop looks absent and
    // nothing in the UI can explain why.
    //
    // MORE THAN ONE because a desktop runtime is no longer a single product:
    // 17872 is FormLogic Desktop, 17972 is OAIY Desktop. Must stay in step with
    // DESKTOP_BASE_URL_CANDIDATES in client-runtime/desktop/desktopTypes.ts — a
    // runtime probed there but missing here can never connect.
    //
    // The bridges still enforce pairing-token auth (LOCAL-SEC-001); this only
    // lets the browser ask.
    //
    // https://esm.sh: a custom screen's npm imports are fetched by THIS page while
    // the screen compiles (ESM_ORIGIN in src/lib/screenCompile.ts) and bundled into
    // it; the sandboxed screen itself keeps connect-src 'none'. Without it every
    // screen with an npm import failed to compile in a production build.
    // check-security-invariants.mjs pins this origin here, and no wildcard.
    //
    // No bare `wss:`: it let this page open a socket to any host, and nothing in the shell opens
    // one. The hosted runtime and the app editors are documents of their own under their own
    // policies. Should the shell ever need a socket, name its wss:// origin here, not every host.
    `connect-src 'self'${apiOrigin} ${DESKTOP_LOOPBACK_ORIGINS.join(' ')} https://esm.sh https://www.paypal.com https://cloudflareinsights.com https://bot.computer`,
    // Per-app PWA manifests are served by the API (AppRuntimeRoot injects
    // <link rel="manifest"> to /api/app/{slug}/manifest.json), which is a
    // separate origin on split-host installs.
    `manifest-src 'self'${apiOrigin}`,
    "worker-src 'self' blob:",
    "frame-src 'self' https://www.paypal.com https://*.paypal.com",
    "object-src 'none'",
    "base-uri 'self'",
    "form-action 'self'",
  ].join('; ')
}

// https://vite.dev/config/
export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd(), '')
  const APP_SHELL_CSP = buildAppShellCsp(env.VITE_API_URL)
  // Keep local development same-origin. Without a proxy Vite's HTML fallback
  // answers /api requests with index.html, which breaks login and app records.
  const apiProxyTarget = env.VITE_API_PROXY_TARGET === 'off'
    ? undefined
    : env.VITE_API_PROXY_TARGET || (mode === 'development' ? 'http://127.0.0.1:8080' : undefined)
  let leftOut: ReadonlySet<string> = new Set()
  return {
  server: {
    watch: { ignored: ['**/public/extensions/**'] },
    ...(apiProxyTarget ? {
      proxy: { '/api': { target: apiProxyTarget, changeOrigin: false, cookieDomainRewrite: '' } },
    } : {}),
  },
  plugins: [
    react(),
    { name: 'hosted-runtime-cors', configureServer(server) {
      const publicDir = resolvePath(fileURLToPath(new URL('./public', import.meta.url)));
      server.middlewares.use((req, res, next) => {
        const pathname = req.url?.split('?')[0] ?? '';
        if (pathname.startsWith('/hosted-runtime/') || pathname.startsWith('/extensions/')) res.setHeader('Access-Control-Allow-Origin', '*');
        // Mirror production .htaccess: missing files under /hosted-runtime/, /extensions/, or
        // /app-editors/ must answer 404 rather than falling through to Vite's SPA index.html
        // (which makes missing .wasm/.glue.js/catalogue.json files fail with cryptic errors).
        if (pathname.startsWith('/hosted-runtime/') || pathname.startsWith('/extensions/') || pathname.startsWith('/app-editors/')) {
          let decoded: string;
          try { decoded = decodeURIComponent(pathname.slice(1)); } catch { res.statusCode = 400; res.end('Bad Request'); return; }
          const candidate = resolvePath(publicDir, decoded.endsWith('/') ? `${decoded}index.html` : decoded);
          if (!candidate.startsWith(publicDir + pathSep)) { res.statusCode = 403; res.end('Forbidden'); return; }
          const isFile = existsSync(candidate) && statSync(candidate).isFile();
          const exists = isFile || (existsSync(candidate) && existsSync(resolvePath(candidate, 'index.html')));
          if (!exists) {
            res.statusCode = 404;
            res.setHeader('Content-Type', 'text/plain; charset=utf-8');
            res.end(`Not Found: ${pathname}`);
            return;
          }
          // Serve /extensions/* directly from disk so runtime-installed packs (and paths excluded
          // from server.watch.ignored) never fall through Vite's publicFiles cache to index.html.
          if (pathname.startsWith('/extensions/') && isFile) {
            const lower = candidate.toLowerCase();
            const contentType = lower.endsWith('.json')
              ? 'application/json; charset=utf-8'
              : lower.endsWith('.js') || lower.endsWith('.mjs')
                ? 'text/javascript; charset=utf-8'
                : lower.endsWith('.wasm')
                  ? 'application/wasm'
                  : lower.endsWith('.css')
                    ? 'text/css; charset=utf-8'
                    : lower.endsWith('.txt') || lower.endsWith('.md') || lower.endsWith('.d.ts')
                      ? 'text/plain; charset=utf-8'
                      : 'application/octet-stream';
            res.setHeader('Content-Type', contentType);
            res.setHeader('X-Content-Type-Options', 'nosniff');
            res.setHeader('Cache-Control', 'no-cache');
            res.end(readFileSync(candidate));
            return;
          }
        }
        next();
      });
      // The site's ZIPP folder, as a build publishes it (scripts/publish-zipp.mjs), from the installed
      // ZIPP: an app frame or an editor running the site's own ZIPP loads its glue and torch package here.
      server.middlewares.use((req, res, next) => {
        const match = /^\/zipp\/[0-9a-f]{12}\/(zipp_wasm\.js|zipp_torch\.wasm|SOURCE\.json)$/.exec(req.url?.split('?')[0] ?? '');
        if (!match) { next(); return; }
        const at = (path: string) => fileURLToPath(new URL(path, import.meta.url));
        const file = { 'zipp_wasm.js': at('./vendor/zipp/zipp_wasm.js'), 'SOURCE.json': at('./vendor/zipp/SOURCE.json'), 'zipp_torch.wasm': existsSync(at('./vendor/zipp-torch/zipp_torch.wasm')) ? at('./vendor/zipp-torch/zipp_torch.wasm') : at('./public/hosted-runtime/assets/core-runtime/zipp_torch.wasm') }[match[1]]!;
        if (!existsSync(file)) { next(); return; }
        res.setHeader('Access-Control-Allow-Origin', '*');
        res.setHeader('Content-Type', match[1].endsWith('.js') ? 'text/javascript' : match[1].endsWith('.wasm') ? 'application/wasm' : 'application/json');
        res.end(readFileSync(file));
      });
    } },
    {
      name: 'inject-app-shell-csp',
      apply: 'build',
      transformIndexHtml: () => [
        {
          tag: 'meta',
          attrs: { 'http-equiv': 'Content-Security-Policy', content: APP_SHELL_CSP },
          injectTo: 'head-prepend',
        },
      ],
    },
    {
      // Before VitePWA, which writes the service worker once the bundle is on disk.
      name: 'server-only-files',
      apply: 'build',
      generateBundle(_, bundle) {
        leftOut = serverOnlyFiles(Object.values(bundle).flatMap((file) => file.type === 'chunk'
          ? [{ ...file, css: file.viteMetadata?.importedCss ?? [] }] : []))
      },
    },
    VitePWA({
      // Dev-only escape hatch: VITE_NO_PWA=1 fully disables the SW (no registration, no
      // caching) so local test builds aren't served stale or intercepted by the SW.
      disable: process.env.VITE_NO_PWA === '1',
      registerType: 'autoUpdate',
      scope: '/',
      includeAssets: ['favicon.ico', 'apple-touch-icon.png', 'mask-icon.svg'],
      manifest: {
        name: 'FormLogic App',
        short_name: 'FormLogic',
        description: 'Forms, apps, flows and local capability — connected. Build the system that runs your business.',
        theme_color: '#6366f1',
        background_color: '#ffffff',
        display: 'standalone',
        // Platform shell lives at '/', not '/app/' (which only matches
        // '/app/:slug'); '/app/' resolved to the 404 page on launch. Per-app
        // installs use the dynamic /api/app/{slug}/manifest.json instead.
        scope: '/',
        start_url: '/',
        icons: [
          {
            src: 'pwa-192x192.png',
            sizes: '192x192',
            type: 'image/png',
          },
          {
            src: 'pwa-512x512.png',
            sizes: '512x512',
            type: 'image/png',
          },
          {
            src: 'pwa-512x512.png',
            sizes: '512x512',
            type: 'image/png',
            purpose: 'any maskable',
          },
        ],
      },
      workbox: {
        maximumFileSizeToCacheInBytes: 3 * 1024 * 1024, // 3 MiB for WASM
        // The Monaco editor + esbuild-wasm compiler are large, lazy, Studio-only chunks — they load on
        // demand (online authoring), so keep them OUT of the offline precache instead of bloating it.
        // screen-host.html stays out too: its FRESH response headers (frame-ancestors scope in
        // .htaccess) are load-bearing, and a precached copy would pin stale ones.
        // The zipp expression engine (ZIPP's javascript-python-base module, installed from
        // the Softn release) is 7.4 MB at ZIPP v0.0.58 and is only needed by a form that
        // actually HAS logic (a calculated field, a conditional rule, a validation
        // expression). Precaching it would make every visitor pay for it at
        // service-worker install — including the majority who never open such a
        // form. It gets a CacheFirst runtime rule below instead.
        //   TRADE-OFF, stated plainly: a visitor who has never loaded the engine and
        //   is ALREADY offline cannot evaluate form logic. Previously the engine was
        //   0.79 MB and fit inside the precache, so that case worked. Buying it back
        //   would cost every visitor those 7.4 MB up front, which is the worse trade.
        //
        // The pages that are nothing without the server are left out as well, by the build's own
        // graph (`leftOut`, from src/lib/swPrecache.ts), and kept once opened by the /assets/ rule below.
        globIgnores: [
          // The backend, where it is copied in beside the build (see emptyOutDir below).
          'api/**',
          // Activation loads the guide, AIML and speech files, even on returning visits.
          'bot/**',
          '**/BotComputerGuide-*.js',
          '**/formlogicAiml-*.js',
          '**/formlogicTour-*.js',
          'hosted-runtime/**',
          'extensions/**',
          // The site's ZIPP folder: a frame's and an editor's, fetched on their own.
          'zipp/**',
          'app-editors/**',
          '**/esbuild-*.wasm',
          '**/ts.worker-*.js',
          '**/editor.worker-*.js',
          '**/css.worker-*.js',
          '**/html.worker-*.js',
          '**/json.worker-*.js',
          '**/editor.api-*.js',
          '**/MonacoEditorImpl-*.js',
          '**/screen-host.html',
          '**/zipp_wasm_bg-*.wasm',
        ],
        manifestTransforms: [(manifest) => ({ manifest: manifest.filter(({ url }) => !leftOut.has(url)) })],
        navigateFallback: '/index.html',
        // SPA fallback for all client routes (the whole app is one SPA), except
        // the API and the sandboxed custom-screen host document (a REAL file the
        // iframe must load — serving index.html there would break every screen).
        // Was limited to '/app/', which broke offline routing for the platform
        // shell now that scope is '/'.
        // Public forms have a route of their own below: this fallback would answer
        // them from the precache even online, and an embed needs the network's headers.
        navigateFallbackAllowlist: [/^\/(?!api\/|app-editors\/|extensions\/|form\/|hosted-runtime\/|zipp\/|screen-host\.html|\.well-known\/|manifest\.json$|robots\.txt$|sitemap\.xml$)/i],

        runtimeCaching: [
          // SECURITY: authenticated, tenant-scoped GET responses (/api/app/{slug},
          // .../forms/{id}, .../responses) are intentionally NOT cached. Workbox
          // caches purely on HTTP status and ignores the backend's Cache-Control:
          // no-store, so caching them leaked one user's app config / forms /
          // responses to the next user on a SHARED device (and private uploads via
          // the image cache). Offline submission still works via the background-sync
          // POST queues below; the app shell + static assets are precached.

          // Public forms: the network online, for its frame headers, the app shell offline
          // (src/lib/swRoutes.ts).
          {
            urlPattern: isPublicFormNavigation,
            handler: 'NetworkOnly',
            options: {
              precacheFallback: { fallbackURL: 'index.html' },
            },
          },
          // Queue failed app form submissions for background sync (no response cached).
          // NOTE: this queue is emptied by teardownUserSession — Workbox replays with
          // whatever cookies exist at sync time, and the server attributes the
          // submission to that session's user. See authStore.purgeBackgroundSyncQueue.
          {
            urlPattern: /^https?:\/\/.*\/api\/app\/[^/]+\/forms\/[^/]+\/responses$/,
            handler: 'NetworkOnly',
            method: 'POST',
            options: {
              backgroundSync: {
                name: 'formSubmissionQueue',
                options: {
                  maxRetentionTime: 24 * 60, // Retry for up to 24 hours (in minutes)
                  // A 502/503/504/408/429 is kept for the next try, not dropped (src/lib/swReplay.ts).
                  onSync: replayKeepingUnanswered,
                },
              },
            },
          },
          // Also queue public form submissions
          {
            urlPattern: /^https?:\/\/.*\/api\/forms\/[^/]+\/responses$/,
            handler: 'NetworkOnly',
            method: 'POST',
            options: {
              backgroundSync: {
                name: 'publicFormSubmissionQueue',
                options: {
                  maxRetentionTime: 24 * 60,
                  onSync: replayKeepingUnanswered,
                },
              },
            },
          },
          // App PWA manifest (branding only — name/icons/theme; needed for install)
          {
            urlPattern: ({ sameOrigin, url }) => sameOrigin && /^\/api\/app\/[^/]+\/manifest\.json$/i.test(url.pathname),
            handler: 'StaleWhileRevalidate',
            options: {
              cacheName: 'app-manifest-cache',
              plugins: [
                {
                  cacheWillUpdate: async ({ response }) => {
                    if (!response || !response.ok) return null;
                    const cc = (response.headers.get('cache-control') || '').toLowerCase();
                    if (cc.includes('no-store') || cc.includes('private')) return null;
                    return response;
                  },
                },
              ],
              expiration: {
                maxEntries: 20,
                maxAgeSeconds: 60 * 60 * 24, // 24 hours
              },
            },
          },
          // The expression engine (see globIgnores above). Content-hashed, so a new
          // build is a new URL and CacheFirst can never serve a stale engine; the
          // small maxEntries lets the previous one age out after a deploy.
          {
            urlPattern: ({ sameOrigin, url }) => sameOrigin && /zipp_wasm_bg-[^/]*\.wasm$/.test(url.pathname),
            handler: 'CacheFirst',
            options: {
              cacheName: 'formlogic-engine-cache',
              expiration: {
                maxEntries: 2,
                maxAgeSeconds: 60 * 60 * 24 * 30, // 30 days
              },
            },
          },
          // The rest of the build's scripts and styles, as pages ask for them (globIgnores above).
          // Named after their content, so what is kept is never stale. The editor's workers are
          // megabytes each and are left to the browser's own cache.
          {
            urlPattern: ({ sameOrigin, url }) =>
              sameOrigin && /^\/assets\/[^/]+-[\w-]{8}\.(?:js|css)$/.test(url.pathname) && !/\.worker-/.test(url.pathname),
            handler: 'CacheFirst',
            options: {
              cacheName: 'formlogic-build-cache',
              expiration: {
                maxEntries: 200,
                maxAgeSeconds: 60 * 60 * 24 * 30, // 30 days
                purgeOnQuotaError: true,
              },
            },
          },
          // Static image assets ONLY on this origin. Excludes /api/ (case-insensitive) and skips
          // any response marked private or no-store so private uploads are never cached.
          {
            urlPattern: ({ sameOrigin, url }) =>
              sameOrigin &&
              !/^\/api(?:\/|$)/i.test(url.pathname) &&
              /\.(?:png|jpg|jpeg|svg|gif|webp)$/i.test(url.pathname),
            handler: 'CacheFirst',
            options: {
              cacheName: 'app-images-cache',
              plugins: [
                {
                  cacheWillUpdate: async ({ response }) => {
                    if (!response || !response.ok) return null;
                    const cc = (response.headers.get('cache-control') || '').toLowerCase();
                    if (cc.includes('no-store') || cc.includes('private')) return null;
                    return response;
                  },
                },
              ],
              expiration: {
                maxEntries: 50,
                maxAgeSeconds: 60 * 60 * 24 * 30, // 30 days
              },
            },
          },
        ],
      },
    }),
  ],
  // The FormLogic evaluation worker (src/lib/formlogic/formlogic.worker.ts) is a
  // module worker and pulls in the zipp WASM sandbox, which code-splits; module
  // workers require the ES output format (the default 'iife' can't code-split).
  worker: {
    format: 'es',
  },
  build: {
    // Keep the Vite 7 browser support floor while migrating the bundler.
    target: ['chrome107', 'edge107', 'firefox104', 'safari16'],
    // Do NOT wipe the output directory.
    //
    // In the bundle deployment this repo documents, the PHP backend is COPIED
    // to dist/api and the web root's .htaccess rewrites /api/* into
    // api/public/index.php — explicitly 404ing every API request when that file
    // is missing. Vite's default emptyOutDir deletes it (dotfiles like
    // .htaccess survive, which makes the damage look like nothing happened), so
    // building the UI on a live install takes the entire API down until someone
    // re-copies the backend by hand.
    //
    // The cost is stale chunks accumulating in dist/ across builds; filenames
    // are content-hashed so they are inert, and `git clean`/a fresh package run
    // clears them. That is a far better trade than a build step that silently
    // breaks the deployment it is building for.
    emptyOutDir: false,
    rolldownOptions: {
      input: { main: 'index.html', narratorStudio: 'narrator-studio.html' },
      output: {
        // Split large vendor libs out of the main chunk so the initial app
        // bundle is smaller and these cache independently across deploys.
        codeSplitting: {
          groups: [
            { name: 'react', test: /[/\\]node_modules[/\\](react|react-dom|react-router|react-router-dom|scheduler)[/\\]/, priority: 20 },
            { name: 'motion', test: /[/\\]node_modules[/\\](framer-motion|motion-dom|motion-utils)[/\\]/ },
            // The icons more than one page draws, together: each is a few hundred bytes, and left
            // to themselves every one became a file of its own, a hundred requests on Home. They
            // are imported by name (see lib/iconUtils.ts), so this holds the icons in use and not
            // the whole ~1,500-icon set.
            { name: 'icons', test: /[/\\]node_modules[/\\]lucide-react[/\\]/, minShareCount: 2 },
            { name: 'dnd', test: /[/\\]node_modules[/\\]@dnd-kit[/\\](core|sortable|utilities)[/\\]/ },
          ],
        },
      },
    },
  },
  }
})
