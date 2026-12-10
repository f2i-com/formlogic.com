/**
 * Fast, deterministic guards for security invariants that a careless edit could silently break.
 * Runs in CI (frontend job). Currently pins the custom-screen CSP (the P0 no-egress exfil boundary).
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, resolve } from 'node:path';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const fail = (m) => { console.error('✗ security-invariant: ' + m); process.exitCode = 1; };

// ── Custom-screen CSP must stay no-egress ────────────────────────────────────
// A sandboxed screen can read records via the FormLogic SDK, so ANY outbound request is an exfil
// channel. img/font/media must be data:/blob: only (no remote http/https), and connect-src 'none'.
{
  const src = readFileSync(resolve(root, 'src/components/custom-screen/sdkRuntime.ts'), 'utf8');
  // Grab the concatenated SCREEN_CSP string literal(s). Match only "..."(+ "...")* so the ';'
  // characters INSIDE the CSP string don't prematurely terminate the capture.
  const m = src.match(/export const SCREEN_CSP\s*=\s*((?:"[^"]*"\s*\+?\s*)+);/);
  if (!m) {
    fail('could not find SCREEN_CSP in sdkRuntime.ts');
  } else {
    const csp = (m[1].match(/"([^"]*)"/g) || []).map((s) => s.slice(1, -1)).join('');
    const need = [
      "default-src 'none'", "connect-src 'none'", "base-uri 'none'", "form-action 'none'",
      // Close the remaining egress channels: nested frames, objects, workers. Self-navigation is not one of them: browsers
      // implement no navigation directive, so `navigate-to` is left out of the policy (see sdkRuntime.ts).
      "frame-src 'none'", "object-src 'none'", "worker-src 'none'",
    ];
    for (const d of need) {
      if (!csp.includes(d)) fail(`SCREEN_CSP missing "${d}"`);
    }
    // No remote hosts in resource directives.
    for (const dir of ['img-src', 'font-src', 'media-src']) {
      const seg = csp.split(';').map((s) => s.trim()).find((s) => s.startsWith(dir + ' '));
      if (seg && /https?:/.test(seg)) {
        fail(`SCREEN_CSP "${dir}" allows remote hosts (${seg.trim()}) — must be data:/blob: only`);
      }
    }
    if (/\bscript-src[^;]*\b(https?:|'unsafe-eval')/.test(csp)) {
      fail('SCREEN_CSP script-src must not allow remote scripts or unsafe-eval');
    }
  }
}

// ── screen-host.html must carry the SAME policy ─────────────────────────────
// The sandbox host document (public/screen-host.html) exists because srcdoc
// inherits the app shell's CSP; its own meta CSP must stay byte-identical to
// SCREEN_CSP or the two policies drift and one side silently loosens.
{
  const src = readFileSync(resolve(root, 'src/components/custom-screen/sdkRuntime.ts'), 'utf8');
  const m = src.match(/export const SCREEN_CSP\s*=\s*((?:"[^"]*"\s*\+?\s*)+);/);
  const host = readFileSync(resolve(root, 'public/screen-host.html'), 'utf8');
  const hostCsp = host.match(/http-equiv="Content-Security-Policy"\s*\n?\s*content="([^"]*)"/);
  if (!m || !hostCsp) {
    fail('could not compare SCREEN_CSP with public/screen-host.html');
  } else {
    const csp = (m[1].match(/"([^"]*)"/g) || []).map((s) => s.slice(1, -1)).join('');
    if (hostCsp[1] !== csp) {
      fail('public/screen-host.html meta CSP differs from SCREEN_CSP (sdkRuntime.ts) — keep them byte-identical');
    }
  }
  // The host boot must accept exactly one parent init, from OUR origin only —
  // a cross-origin init in a non-sandboxed embedding would document.write
  // attacker markup at this origin. (Sandboxing itself is asserted on the
  // embedding side — CustomScreenRuntime.tsx; framing is restricted to 'self'
  // in public/.htaccess.)
  if (!host.includes('e.source !== window.parent')) {
    fail('screen-host.html must only accept init messages from window.parent');
  }
  if (!host.includes("e.origin !== location.protocol + '//' + location.host")) {
    fail('screen-host.html must refuse cross-origin init messages');
  }
  const htaccess = readFileSync(resolve(root, 'public/.htaccess'), 'utf8');
  if (!/screen-host\\?\.html[\s\S]{0,400}sandbox allow-scripts; frame-ancestors/.test(htaccess)) {
    fail('.htaccess must send screen-host.html with sandbox allow-scripts: anything may frame it, so it must never run at this origin');
  }
}

// ── The hosted app frame is the containment for host JavaScript ─────────────
// An owner an administrator verified may run their app's logic as ordinary JavaScript, with no VM
// around it. Nothing inside the frame contains that: the shell's own policy is one token WEAKER
// on the host document, by design. What contains it is the attributes the parent sets on the
// iframe and the framing headers the server sends, and both are asserted here rather than left to
// a reviewer to notice. See docs/HOSTED_APPS.md.
{
  const frame = readFileSync(resolve(root, 'src/components/studio/HostedAppFrame.tsx'), 'utf8');
  // Exactly allow-scripts, and allow-downloads beside it only for an app granted files (a saved
  // file is a download; NativeAppView asks the person first unless the owner chose otherwise).
  // allow-same-origin would give the frame this origin's cookies, storage and DOM and undo every
  // other boundary at once; allow-popups / allow-top-navigation / allow-forms each re-open an
  // egress or phishing path the opaque origin closes.
  const sandbox = frame.match(/sandbox=(?:"[^"]*"|\{[^}]*\})/g) || [];
  if (sandbox.length !== 1) fail(`HostedAppFrame.tsx must set the iframe sandbox exactly once (found ${sandbox.length})`);
  const allowedSandbox = ['sandbox="allow-scripts"', 'sandbox={mountNative?.files ? "allow-scripts allow-downloads" : "allow-scripts"}'];
  if (!allowedSandbox.includes(sandbox[0])) fail(`HostedAppFrame.tsx iframe sandbox must be "allow-scripts", with allow-downloads only where the app is granted files (found ${sandbox[0]})`);
  if (/allow-same-origin/.test(frame)) fail('HostedAppFrame.tsx must never name allow-same-origin: the frame\'s opaque origin is the boundary');
  if (!/referrerPolicy="no-referrer"/.test(frame)) fail('HostedAppFrame.tsx must set referrerPolicy="no-referrer" on the app frame');
  // The editors are same-origin and UNSANDBOXED, so they must never be handed an engine choice
  // and must never be pointed at the document whose policy carries 'unsafe-eval'.
  const editor = readFileSync(resolve(root, 'src/components/studio/AppEditorDialog.tsx'), 'utf8');
  if (/host\.html/.test(editor)) fail('AppEditorDialog.tsx must never reference the host-js runtime document: it is same-origin and unsandboxed');
  if (/\bengine\s*[=:]/.test(editor)) fail('AppEditorDialog.tsx must never pass or accept an engine: the editors always run on ZIPP');
  // The Aokie workspace pins its engine rather than taking a server decision, so nothing clamps
  // it at read time. It must stay on the ZIPP VM.
  const aokie = readFileSync(resolve(root, 'src/components/app-runtime/AokieWorkspace.tsx'), 'utf8');
  if (!/AOKIE_ENGINE\s*=\s*\{\s*id:\s*'zipp-web-python'/.test(aokie)) fail("AokieWorkspace.tsx must pin AOKIE_ENGINE to 'zipp-web-python'");
  if (/host-js/.test(aokie)) fail('AokieWorkspace.tsx must never name host-js: its engine is pinned, so no read-time clamp applies to it');

  const htaccess = readFileSync(resolve(root, 'public/.htaccess'), 'utf8');
  // Both hosted-runtime entry documents are framed by this origin alone. The document with the
  // weaker script policy must not be the one with the weaker framing rule.
  if (!/host\\\.html/.test(htaccess)) fail(".htaccess IS_APP_FRAME must name host\\.html so the host-js document is framed by 'self' alone");
  const appFrame = htaccess.split('\n').find((line) => line.includes('IS_APP_FRAME') && line.includes('SetEnvIf')) || '';
  for (const document of ['index\\.html', 'host\\.html']) {
    if (!appFrame.includes(document)) fail(`.htaccess IS_APP_FRAME must cover ${document}`);
  }
  // The runtime documents run other people's code: the response itself keeps them opaque, and
  // a same-origin token there would hand that code this origin.
  const runtime = htaccess.split('\n').find((line) => line.includes('IS_APP_RUNTIME') && line.includes('SetEnvIf')) || '';
  for (const document of ['index\\.html', 'host\\.html']) {
    if (!runtime.includes(document)) fail(`.htaccess IS_APP_RUNTIME must cover ${document}`);
  }
  const runtimePolicy = htaccess.split('\n').find((line) => line.includes('env=IS_APP_RUNTIME')) || '';
  // allow-downloads too: a document's sandbox and its frame's both apply, so the frame's own
  // (HostedAppFrame, above) decides per app; this one only must not refuse what that allows.
  if (!runtimePolicy.includes('sandbox allow-scripts allow-downloads;') || runtimePolicy.includes('allow-same-origin')) {
    fail('.htaccess must send a CSP sandbox of allow-scripts and allow-downloads alone on the runtime documents');
  }
  // The shell's own security headers never replace the API's: where PHP runs as FastCGI its headers
  // are in the table `Header always` writes, and `set` stripped an owner's SVG of its sandbox. Kept
  // off /api/ by an environment condition (Apache 2.2 on), never `setifempty` (2.4.7 on: a 500 on
  // every request before it).
  const headerLines = htaccess.split('\n').map((line) => line.trim());
  if (!headerLines.includes('SetEnvIf Request_URI "^/api/" IS_API')) fail('.htaccess must mark the API\'s answers (SetEnvIf Request_URI "^/api/" IS_API)');
  if (headerLines.some((line) => /^Header\s+(always\s+)?setifempty\b/i.test(line))) fail('.htaccess must not use Header setifempty: it needs Apache 2.4.7, and is a 500 on every request before it');
  for (const name of ['X-Content-Type-Options', 'Referrer-Policy', 'Permissions-Policy', 'X-Frame-Options', 'Content-Security-Policy']) {
    const unconditional = headerLines.filter((line) => line.startsWith(`Header always set ${name} `) && !line.includes(' env='));
    if (unconditional.length) fail(`.htaccess must keep ${name} off the API's answers (env=!IS_API), or it replaces the API's own under PHP-FPM: ${unconditional[0]}`);
    if (!headerLines.some((line) => line.startsWith(`Header always set ${name} `) && line.endsWith(' env=!IS_API'))) fail(`.htaccess must still send ${name} for every other answer (env=!IS_API)`);
  }
  // The site's root comes from the backend (AppLookController::sitePage), which sends the shell's
  // policy as the bundled rules do here: under the API's own it could run nothing.
  const middleware = readFileSync(resolve(root, '../backend/src/Middleware/SecurityHeadersMiddleware.php'), 'utf8');
  const sitePolicy = middleware.match(/const SITE_PAGE = "([^"]*)";/)?.[1];
  const shellPolicy = headerLines.find((line) => line.startsWith('Header always set Content-Security-Policy ') && line.endsWith(' env=!IS_API'))?.match(/"([^"]*)"/)?.[1];
  if (!sitePolicy || sitePolicy !== shellPolicy) fail(`SecurityHeadersMiddleware::SITE_PAGE must be the shell's own policy from .htaccess (${shellPolicy}), not ${sitePolicy}`);
  // Only the root, only to read it, and only once the site is set up: every other path stays a file.
  if (!/RewriteCond %\{REQUEST_METHOD\} \^\(GET\|HEAD\)\$\s+RewriteCond %\{DOCUMENT_ROOT\}\/api\/public\/index\.php -f\s+RewriteCond %\{DOCUMENT_ROOT\}\/api\/\.env -f\s+RewriteRule \^\$ api\/public\/index\.php \[QSA,L\]/.test(htaccess)) {
    fail('.htaccess must send the root, and only the root, to the backend for GET and HEAD once api/.env exists');
  }
  if (!/<FilesMatch "\^domain-head\\\.js\$">\s+Header set Cache-Control "no-cache"/.test(htaccess)) fail('.htaccess must send domain-head.js with Cache-Control: no-cache');
  // A CDN that rewrites HTML (Cloudflare's Web Analytics, which adds its script) leaves alone only
  // what says no-transform; the runtime documents must, after the no-cache section that also names
  // index.html, or that one would replace it.
  const normalized = htaccess.replace(/\r\n/g, '\n');
  const noCache = normalized.indexOf('<FilesMatch "^(sw\\.js|registerSW\\.js|index\\.html)$">');
  const noTransform = normalized.search(/<FilesMatch "\^\(index\|host\)\\\.html\$">\s+Header set Cache-Control "no-cache, no-transform" env=IS_APP_RUNTIME\s+<\/FilesMatch>/);
  if (noTransform < 0 || noTransform < noCache) {
    fail('.htaccess must send the runtime documents Cache-Control: no-cache, no-transform, after the no-cache section');
  }
  // A redirect under either frame tree defeats the shell's connect-src pin: CSP path matching
  // stops at the redirect, so a redirect to /api carries the request (and, in some browsers, the
  // viewer's cookies) out of the frame. Neither tree may contain one. The one rule that may name
  // them leaves the address alone (`-`) and answers 404, which sends no Location, and nothing else.
  for (const line of htaccess.split('\n')) {
    const rule = line.trim();
    if (!/^(Redirect(Match|Permanent|Temp)?|RewriteRule)\s/i.test(rule)) continue;
    // The site's ZIPP folder (Softn v0.0.36+) and extensions folder (v0.0.58+) are in the app frame's connect-src and script-src too.
    if (/\/?(hosted-runtime|app-editors|zipp|extensions)\//.test(rule) && !/^RewriteRule\s+\S+\s+-\s+\[R=404,L\]$/.test(rule)) {
      fail(`ui/public/.htaccess must not redirect or rewrite under the frame trees, ZIPP folder, or extensions folder: ${rule}`);
    }
  }
  // A frame open across an update asks for chunks that have gone. Answered with the app shell, that
  // is an HTML "script" a CDN keeps under the script's name, in the trees as much as in assets/. The
  // rule names them from the root: /app/assets/ is the route of an app with that slug. A file of a
  // ZIPP the site no longer has is the same: a frame imports the glue as a script.
  if (!/^\s*RewriteRule \^\(assets\|hosted-runtime\/assets\|app-editors\/\[\^\/\]\+\/assets\|zipp\|extensions\)\/ - \[R=404,L\]$/m.test(htaccess.replace(/\r\n/g, '\n'))) {
    fail('.htaccess must answer 404 for a missing build file in assets/, hosted-runtime/assets/, app-editors/*/assets/, zipp/ and extensions/');
  }
  // The ZIPP folder answers the opaque-origin frame's module and fetch requests (CORS), types the
  // glue as JavaScript (a module is refused under any other type) and is never sniffed.
  const zippRules = readFileSync(resolve(root, 'public/zipp/.htaccess'), 'utf8');
  for (const [rule, why] of [
    [/^\s*Header always set Access-Control-Allow-Origin "\*"$/m, 'answer the app frame, an opaque origin'],
    [/^\s*Header always set X-Content-Type-Options "nosniff"$/m, 'never be sniffed'],
    [/^\s*AddType text\/javascript \.js$/m, 'type the glue as JavaScript'],
  ]) if (!rule.test(zippRules.replace(/\r\n/g, '\n'))) fail(`ui/public/zipp/.htaccess must ${why}`);

  // The nginx example in the README is what a site without Apache copies, and nothing runs it. It
  // drifted from .htaccess until no /api/ request reached PHP and no embedded form could load.
  const readme = readFileSync(resolve(root, '../README.md'), 'utf8').replace(/\r\n/g, '\n');
  const nginx = readme.match(/```nginx\n([\s\S]*?)```/)?.[1] ?? '';
  if (!nginx) fail('README.md must keep its nginx example, or this check must go with it');
  const nginxBlock = (opening) => nginx.split(/\n(?=    (?:#|location ))/).find((block) => block.startsWith(`    location ${opening} `)) ?? '';
  for (const name of ['/index.html', '/sw.js', '/registerSW.js', '/domain-head.js']) {

    if (!/<FilesMatch "\^\(sw\\\.js\|registerSW\\\.js\|index\\\.html\)\$">\s+Header set Cache-Control "no-cache"/.test(htaccess)) {
      fail('.htaccess must send sw.js, registerSW.js and index.html with Cache-Control: no-cache: a CDN holds them otherwise, and returning visitors stay on the old release');
    }
    if (!new RegExp(`^\\s*${name.replace('.', '\\.')}\\s+"no-cache";`, 'm').test(nginx)) fail(`the nginx example must send ${name} with no-cache, as .htaccess does`);
  }
  if (!nginxBlock('/').includes('add_header Cache-Control $formlogic_cache')) fail('the nginx example must use $formlogic_cache in location /');
  for (const document of ['index.html', 'host.html']) {
    if (!nginxBlock(`= /hosted-runtime/${document}`).includes('add_header Cache-Control "no-cache, no-transform";')) {
      fail(`the nginx example must send /hosted-runtime/${document} with no-cache, no-transform, as .htaccess does`);
    }
  }
  if (!/try_files \$uri =404;/.test(nginxBlock('^~ /assets/'))) fail('the nginx example must answer 404 for a missing build file, as .htaccess does');
  const formBlock = nginxBlock('/form/');
  if (formBlock.includes('try_files') || !formBlock.includes('rewrite ^ /index.html break;')) {
    fail('the nginx example must serve /form/ by rewrite: try_files goes back through location /, whose headers refuse every frame');
  }
  if (formBlock.includes('X-Frame-Options') || !formBlock.includes('frame-ancestors *')) fail('the nginx example must let /form/ be embedded');
  const apiBlock = nginxBlock('^~ /api/');
  if (!/fastcgi_param SCRIPT_FILENAME \S+\/backend\/public\/index\.php;/.test(apiBlock) || /\balias\b|try_files/.test(apiBlock)) {
    fail('the nginx example must hand all of /api/ to the front controller: alias with try_files never reaches PHP');
  }
  if (!/fastcgi_read_timeout\s+\d{3,}s;/.test(apiBlock)) {
    fail('the nginx example must let /api/ run past nginx\'s 60 seconds: a Studio round, an update and a backup may take ten minutes, and PHP goes on behind a 504');
  }
  // A .git folder or a backup left in the web root was a plain download: FilesMatch sees a file's own
  // name only. Both servers refuse them, with one list of endings, and leave /api/ to the backend.
  const flat = htaccess.replace(/\r\n/g, '\n');
  const dotRule = 'RewriteRule (?:^|/)\\.(?!well-known(?:/|$)) - [R=404,L]';
  const endingRule = flat.match(/^\s*RewriteRule \\\.\(\?:([^)]*sql[^\s]*)\)\$ - \[R=404,L,NC\]$/m);
  const funnel = flat.indexOf('RewriteRule ^api/ api/public/index.php');
  if (!flat.includes(dotRule)) fail('.htaccess must refuse dot folders and dot files other than .well-known');
  if (!endingRule) fail('.htaccess must refuse backups and dumps (.sql, .zip, .bak and the rest) in any case');
  if (funnel < 0 || flat.indexOf(dotRule) < funnel || (endingRule && flat.indexOf(endingRule[0]) < funnel)) {
    fail('.htaccess must refuse dot files and backups after /api/ has gone to the backend, whose routes end in what they like');
  }
  if (!nginx.includes('location ~ /\\.(?!well-known(?:/|$)) { return 404; }')) fail('the nginx example must refuse dot folders and dot files, as .htaccess does');
  const nginxEnding = nginx.match(/location ~\* \\\.\(\?:(\S*)\)\$ \{ return 404; \}/);
  if (!nginxEnding || !endingRule || nginxEnding[1] !== endingRule[1]) {
    fail('the nginx example must refuse the same backup and dump endings as .htaccess');
  }
  const apache = readme.match(/```apache\n([\s\S]*?)```/)?.[1] ?? '';
  if (!apache) fail('README.md must keep its Apache example, or this check must go with it');
  if (!/RewriteRule \^\/api\/\(\.\*\)\$ \/api\/index\.php \[[^\]]*\bPT\b/.test(apache)) {
    fail('the Apache example must pass /api/ on with PT: without it Alias never sees the rule, and every /api/ request is a 404');
  }
  const apacheExampleRoot = new RegExp(apache.match(/RewriteRule (\^\/\(manifest\S+\$) /)?.[1] ?? '^$');
  const rootPaths = ['manifest.json', '.well-known/formlogic-app.json', '.well-known/assetlinks.json', '.well-known/aokie-companion', '.well-known/aokie-companion.json', '.well-known/oauth-authorization-server', '.well-known/oauth-protected-resource', '.well-known/oauth-protected-resource/api/mcp'];
  const apacheRoot = [...htaccess.matchAll(/^\s*RewriteRule (\^\S+\$) api\/public\/index\.php/gm)].map((match) => new RegExp(match[1]));
  const nginxRoot = new RegExp(nginx.match(/location ~ (\^\/\(manifest\S+\$) \{/)?.[1] ?? '^$');
  for (const path of rootPaths) {
    if (!apacheRoot.some((rule) => rule.test(path))) fail(`.htaccess must hand /${path} to the backend`);
    if (!nginxRoot.test(`/${path}`)) fail(`the nginx example must hand /${path} to the backend, as .htaccess does`);
    if (!apacheExampleRoot.test(`/${path}`)) fail(`the Apache example must hand /${path} to the backend, as .htaccess does`);
  }
}

// ── No page of the app shell is framed by the app shell ─────────────────────
// public/.htaccess sends frame-ancestors 'none' and X-Frame-Options DENY for every page of the
// app shell; only the documents named above (the hosted runtime, the editors, screen-host.html)
// and the public form runtime accept a frame. An iframe of ours pointed at any other path of this
// origin is refused by the browser on a real server, though it works under a dev server that sends
// no such header: the SoftN workspace's preview framed /app/<slug>/native until v0.1.16, and on a
// real server showed only the browser's refusal.
{
  const { readdirSync } = await import('node:fs');
  const walk = (dir) => readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
    const path = resolve(dir, entry.name);
    return entry.isDirectory() ? walk(path) : /\.tsx?$/.test(entry.name) && !/\.test\.tsx?$/.test(entry.name) ? [path] : [];
  });
  const FRAMEABLE = /^\/(hosted-runtime\/|app-editors\/|screen-host\.html|form\/)/;
  for (const file of walk(resolve(root, 'src'))) {
    const source = readFileSync(file, 'utf8');
    for (const tag of source.match(/<iframe\b[^>]*>/g) || []) {
      const src = /\bsrc=\{?\s*[`'"](\/[^`'"$]*)/.exec(tag)?.[1];
      if (src !== undefined && !FRAMEABLE.test(src)) {
        fail(`${file.slice(root.length + 1)} frames ${src}, a page of the app shell, which public/.htaccess forbids framing; render it in place instead`);
      }
    }
  }
}

// ── The shell reaches exactly one npm origin: the screen compiler's ──────────
// npm imports in a custom screen are fetched by the HOST page while the screen compiles
// (screenCompile.ts), never by the sandbox, whose connect-src stays 'none' above. The shell's
// meta policy must allow that one origin, or every screen with an npm import fails to compile
// in a production build; and nothing broader, so the allowance is that origin and no other.
// No source may name a whole scheme or a wildcard host either: a bare `wss:` let the shell open a
// socket to any host at all, and nothing in the shell opens one.
{
  const compiler = readFileSync(resolve(root, 'src/lib/screenCompile.ts'), 'utf8');
  const origin = compiler.match(/const ESM_ORIGIN = '([^']+)';/)?.[1];
  const config = readFileSync(resolve(root, 'vite.config.ts'), 'utf8');
  const line = config.match(/`connect-src ([^`]*)`/)?.[1];
  if (!origin) fail('could not find ESM_ORIGIN in src/lib/screenCompile.ts');
  else if (!line) fail('could not find the app shell connect-src in vite.config.ts');
  else {
    // ${...} expressions add the API origin and the loopback list; neither is a wildcard.
    const sources = line.replace(/\$\{[^}]*\}/g, ' ').split(/\s+/).filter(Boolean);
    if (!sources.includes(origin)) fail(`the app shell connect-src (vite.config.ts) must allow the screen compiler's npm origin ${origin}`);
    for (const source of sources) {
      // A bare scheme (`https:`, `wss:`, `data:`, ...) allows every host on it.
      if (source === '*' || /^[a-z][a-z0-9+.-]*:$/i.test(source) || /^[a-z][a-z0-9+.-]*:\/\/\*/i.test(source)) {
        fail(`the app shell connect-src (vite.config.ts) must not allow a wildcard source (${source})`);
      }
    }
  }
}

if (process.exitCode) {
  console.error('\nSecurity invariants FAILED. See docs/CUSTOM_SCREEN_DASHBOARD_KIT.md (CSP rule) and docs/HOSTED_APPS.md (frame containment).');
} else {
  console.log('✓ security invariants OK');
}
