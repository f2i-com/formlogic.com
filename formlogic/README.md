# FormLogic — Developer Setup

This is the developer guide for installing, running, testing, and deploying FormLogic. For the product tour and screenshots, see the **[root README](../README.md)**. For task guides and API references, start with the **[documentation index](../docs/README.md)**.

The web application lives in this directory:

- `backend/` — PHP 8.2 / Slim 4 API
- `ui/` — React 19 + TypeScript + Vite SPA
- `native-runtime/` — Tauri v2 desktop/mobile shell (optional; has its own [README](native-runtime/README.md))
- `install.php` / `install.sh` — assisted installers

OAIY is the separate desktop host for local AI, services, plugins and background flows. Aokie runs as an OAIY plugin and connects its call, message and appointment records to FormLogic. Their source lives in the sibling `oaiy.com` and `aokie.com` repositories; the optional `native-runtime/` shell here is not OAIY. See [connected apps](../docs/CONNECTED_APPS.md) for pairing, account linking and app bindings.

The web build uses [SoftN](../docs/ecosystem/SOFTN_RELEASE.md) for hosted apps and editors, and [bot.computer](../DEPLOYMENT.md#optional-interactive-guide) for the optional guide. Both run from local assets after installation. The standard setup downloads verified release files without a sibling checkout.

## Prerequisites

| Requirement | Version | Check |
|-------------|---------|-------|
| PHP | 8.2+ | `php -v` |
| PHP extensions | pdo_mysql, pdo_sqlite, sqlite3, mbstring, json, openssl, fileinfo, sodium | `php -m` |
| Composer | any | `composer --version` |
| MySQL | 8.0+ | `mysql --version` |
| Node.js | Use `.node-version` (24.19.0); frontend supports ^22.22.2, ^24.15.0 or >=26 | `node -v` |
| npm | any | `npm -v` |
| Git | any | `git --version` |

Use the Node version in [`.node-version`](../.node-version) for source builds and the server’s Node fallback. The supported UI range above applies to the frontend only.

- **Native app backends.** The SoftN release includes `softn-runner` for Linux and Windows x86-64 in `backend/resources/softn-native/bin/`. The server needs Node with `node:sqlite` when using the Node fallback, including when `FORMLOGIC_NATIVE_RUNNER=node`. Set `FORMLOGIC_NODE_BIN` if PHP cannot find it on its PATH.
- **Form scripts and named hosted actions.** These use a separate ZIPP guest embedded in a Wasmtime launcher under `backend/bin/runtime/`. Source installations need a matching launcher from a release or a local Rust build. See [Form scripting runtime](#6-form-scripting-runtime).

## Install

For a release ZIP, use the [public folder guide](../docs/PUBLIC_FOLDER.md). Run
`php api/bin/install-public.php /srv/formlogic --wizard` from the extracted release
and serve only `/srv/formlogic/public`. The backend is its sibling `api/`.
The options below cover local source checkouts.

### Option 1: Web install wizard (Windows / WAMP / XAMPP)

For a source checkout, complete the [frontend dependency setup](#4-frontend) and [hosted runtime build](#5-hosted-app-runtime) before building the UI. The runtime is required; the wizard does not generate it. A packaged release already includes the built runtime assets.

Serve the repo from your web root and open the wizard in a browser (the URL must include the `/formlogic/` segment, since that's where `install.php` lives):

```
http://localhost/<your-folder>/formlogic/install.php
```

For the default checkout under your web root that's:

```
http://localhost/formlogic.com/formlogic/install.php
```

A first install opens only there: on the server itself, at its own `localhost` (or `127.0.0.1`) address. A request for any other name (a custom local domain, the site's public address), or one that arrives through a proxy or tunnel, counts as remote, even from the same machine. To install that way, set `INSTALL_TOKEN` to a long random secret in the server environment (`SetEnv INSTALL_TOKEN <secret>` at the top of the web-root `.htaccess`), open `install.php?token=<secret>`, and remove the line when you are done. Whoever finishes the wizard owns the site, so the secret is what keeps a stranger from finishing it first; `INSTALL_ENABLE=1` does not open a first install.

The wizard checks requirements and file permissions (fixing what it can — including the execute bit on the Linux sandbox launcher), tests the MySQL connection, and writes the config files, database, and security keys. It then tells you which of `composer install` / `npm install` are still outstanding, and prints cron lines for the maintenance CLIs. On an already-installed deployment it instead offers an **"Upgrade existing installation"** mode (same guarded migrations as `backend/bin/upgrade.php`; requires `INSTALL_ENABLE=1` since the wizard locks itself once installed). The wizard also ships at the root of the release zip (`install.php` beside `api/`). **Delete `install.php` when done.**

### Option 2: Install script (Linux / macOS / Git Bash)

The installer handles the frontend dependencies and both runtime downloads before building the UI. Run it from a source checkout with access to npm and GitHub Releases.

```bash
git clone git@github.com:f2i-com/formlogic.com.git
cd formlogic.com/formlogic
bash install.sh
```

For the SoftN version recorded in this checkout, use `SOFTN_RELEASE=v0.0.66 bash install.sh`. With no override, the script resolves the latest published SoftN release.

The installer runs Composer, creates missing configuration files and generates `JWT_SECRET`, `AUDIT_HMAC_KEY` and `DATA_ENCRYPTION_KEY` for a new backend. It sets up the MySQL database when a password is provided. If you skip that step, configure the database and credentials in `backend/.env` before starting the API.

The frontend setup runs `npm ci`, fetches SoftN and runs `npm run build`, which also prepares the guide's voice files. For server scripting, the installer checks any existing launcher against the selected ZIPP release. If needed, it tries to build one with Cargo or explains how to install a matching release artifact. A successful UI build alone does not verify the server launcher.

`backend/.env` holds the secrets, so the script creates it readable by its owner only (mode 600), as the wizard does; an existing `.env` is left as it is. If the web server runs PHP as another user (`www-data`, `apache`, `nginx`), make that user its owner (`sudo chown www-data backend/.env`). The script reads the database settings as the backend does (quoted values and values holding `=` or `#` included) and gives the password to the `mysql` client in a temporary option file only it can read, never on its command line.

### Option 3: Manual setup

#### 1. Clone

```bash
git clone git@github.com:f2i-com/formlogic.com.git
cd formlogic.com/formlogic
```

#### 2. Backend

```bash
cd backend
composer install
cp .env.example .env
```

Edit `backend/.env` and set at minimum:

```ini
DB_DATABASE=formlogic
DB_USERNAME=formlogic
DB_PASSWORD=your_password_here

# Generate each with: php -r "echo bin2hex(random_bytes(32));"
JWT_SECRET=your_generated_secret_here
AUDIT_HMAC_KEY=your_generated_key_here
DATA_ENCRYPTION_KEY=your_separate_encryption_key_here
```

Create the storage directories:

```bash
mkdir -p storage/forms storage/hosted-apps storage/native-apps storage/native-app-uploads storage/packs storage/uploads storage/pack-screenshots logs
```

#### 3. Database

Create the database and give the MySQL user from `backend/.env` access to it. The API can create its tables on the first request.

```bash
mysql -u root -p -e "CREATE DATABASE formlogic CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
```

To import the schema yourself before the first request, run this from `backend/`.

```bash
mysql -u root -p formlogic < database/schema.sql
```

#### 4. Frontend

```bash
cd ../ui
npm ci
cp .env.example .env
```

Keep the default `VITE_API_URL=/api` for development and same-domain production. In development, Vite forwards `/api` to `http://127.0.0.1:8080`, keeping requests and session cookies on the browser's frontend origin. If your PHP server uses another address, set `VITE_API_PROXY_TARGET` in `ui/.env`; use `off` only when you intentionally do not want the proxy. Restart Vite after changing environment variables.

#### 5. Hosted app runtime

From `formlogic/ui/`, install SoftN before running Vite, tests or a production build. The [compatibility manifest](../docs/ecosystem/compatibility-manifest.json) records SoftN **v0.0.66** with ZIPP **v0.0.56**. The command below selects that release for a POSIX shell or Git Bash.

```bash
SOFTN_RELEASE=v0.0.66 node ../../scripts/fetch-softn-release.mjs
node ../../scripts/fetch-softn-release.mjs --check
```

In PowerShell, set `$env:SOFTN_RELEASE = 'v0.0.66'` on its own line, then run `node ../../scripts/fetch-softn-release.mjs` and repeat with `--check`. Leave `SOFTN_RELEASE` unset to follow the latest published release.

The fetcher verifies the archive, engine, protocols and adapter. It installs the browser engine under `ui/vendor/`, hosted runtime and editors under `ui/public/`, native backend modules under `backend/resources/softn-native/` and the generated AI reference under `backend/resources/`. The check runs offline.

**Guide assets.** Both `npm run dev` and `npm run build` verify the local bot.computer **v1.7.0** SDK and fetch missing or mismatched voice assets from the [TTS v1.8.0 release](https://github.com/f2i-com/tts/releases/tag/v1.8.0). The [release record](ui/src/lib/botRelease.json) pins all three SHA-256 digests. To prepare an offline build, run the first command while connected and the second to check the local copies.

```bash
node ../../scripts/fetch-bot-release.mjs
node ../../scripts/fetch-bot-release.mjs --check
```

Keep `bot-embed.js`, `tts.wasm` and `neural.ttsn` together in `ui/public/bot/`. The SDK is tracked in Git. The build copies the complete directory into `ui/dist/bot/`. The guide is optional for visitors.

See [SoftN release and source workflows](../docs/ecosystem/SOFTN_RELEASE.md) for development with a sibling checkout and [hosted app deployment](../docs/HOSTED_APPS.md#build-and-operate) for the iframe’s static asset headers.

When editing the canonical workspace or Aokie client templates in Softn, also run `node scripts/sync-workspace-project.mjs` from `ui/` to refresh the UI and PHP resource copies. See [maintaining shared clients](../docs/CONNECTED_APPS.md#maintain-the-shared-clients).

#### 6. Form scripting runtime

The browser and server use ZIPP with a shared prelude in `ui/src/lib/formlogic/prelude.js`. Vite bundles the worker’s engine from `ui/vendor/zipp/`. The UI build copies the prelude to `backend/resources/formlogic-prelude.js`.

The server launcher is a separate build. After installing SoftN, use a matching release artifact or run the following from the **repository root** with Rust, Cargo and Bash. On Linux, the static launcher build uses `musl-gcc` or Docker. The [runtime guide](runtime/README.md#building) covers Windows, supported targets and the checks for each platform.

```bash
bash scripts/build-runtime.sh all
```

The launchers and their `SOURCE.json` record go in `formlogic/backend/bin/runtime/`. The Linux launcher must be executable. The installers set that permission when the file is present.

By default the site follows the ZIPP version supplied by SoftN. For a separate site-wide ZIPP release, see [the site’s ZIPP settings](../docs/ecosystem/SOFTN_RELEASE.md#the-sites-zipp-softn-v0038-on). Rebuild the server launcher when changing that release. Hosted app backends continue to use the ZIPP shipped in the native SoftN runtime.

## Running

### Development (two terminals)

Start both terminals in `formlogic/`. The API address below matches Vite’s default proxy target. You can also use `composer start` if `localhost:8080` is reachable through that target.

```bash
# Terminal 1: backend API
cd backend
php -S 127.0.0.1:8080 -t public public/index.php
# API at http://127.0.0.1:8080/api

# Terminal 2: frontend dev server (hot reload)
cd ui
npm run dev
# App at http://localhost:5173
```

Open http://localhost:5173 and create an account. Keep using one hostname (`localhost` or `127.0.0.1`) throughout the browser session. A request to `/api/health` on the frontend origin should return JSON through the Vite proxy.

The workspace is free by default and does not need AI for manual editing or starters. The public `/ai-setup` guide explains the options; `/connect-ai` opens the setup wizard after login. Operator-funded Site AI and payments are off by default in the admin platform settings. See [free plans and AI setup](../docs/FREE_PLANS_AND_AI_SETUP.md) for BYO providers, OAIY, MCP and the separate Site AI switch.

### Production

For packaged sites, use the [generated Apache include](../docs/PUBLIC_FOLDER.md#configure-apache).
For a source build, prepare the frontend and serve two directories from your web server.

```bash
cd ui
npm run build     # output: ui/dist/
```

- Serve the full `ui/dist/` tree as the document root, including `bot/` and `app-editors/`. Use `index.html` for SPA routes.
- Route `/api/*` to `backend/public/index.php`
- Serve `/hosted-runtime/*` as real static files, with `Access-Control-Allow-Origin: *` and `X-Content-Type-Options: nosniff` for the sandboxed app frame. Missing assets must return 404, not the SPA HTML. Apply these headers only to this static directory, not authenticated API routes.
- Send `Content-Security-Policy: sandbox allow-scripts allow-downloads; frame-ancestors 'self'; base-uri 'self'; object-src 'none'`, `X-Frame-Options: SAMEORIGIN` and `Cache-Control: no-cache, no-transform` on the two runtime documents, `/hosted-runtime/index.html` and `/hosted-runtime/host.html`. They run other people's code: without this, a page elsewhere could frame them and run that code at your origin. The examples below do it, and the bundled `.htaccess` does it for you.

> **Production must be HTTPS.** Auth uses `Secure` cookies in production, so login fails over plain HTTP. Terminate TLS directly or at a reverse proxy (which must send `X-Forwarded-Proto: https`), and redirect port 80 → 443. See [DEPLOYMENT.md](../DEPLOYMENT.md) for the full launch checklist.
>
> **Only expose two directories:** `ui/dist` and `backend/public`. **Never** let the web server reach `backend/storage` (form and hosted-app SQLite databases, private action source and uploads), `backend/logs`, or any `.env` — those hold your data and secrets.

<details>
<summary><strong>Example Apache VirtualHost (HTTPS)</strong></summary>

```apache
# Redirect all plain HTTP to HTTPS.
<VirtualHost *:80>
    ServerName formlogic.example.com
    Redirect permanent / https://formlogic.example.com/
</VirtualHost>

<VirtualHost *:443>
    ServerName formlogic.example.com
    DocumentRoot /var/www/formlogic/ui/dist

    SSLEngine on
    SSLCertificateFile      /etc/letsencrypt/live/formlogic.example.com/fullchain.pem
    SSLCertificateKeyFile   /etc/letsencrypt/live/formlogic.example.com/privkey.pem

    # Frontend (SPA fallback) — document root is ui/dist ONLY. The bundled .htaccess holds the
    # framing rules (the shell, /screen-host.html and /app-editors), so it has to apply here.
    <Directory /var/www/formlogic/ui/dist>
        AllowOverride All
        FallbackResource /index.html
    </Directory>

    # Sandboxed hosted apps load these static assets without an origin identity.
    # Requires mod_headers; missing runtime assets must not fall back to the SPA.
    <Directory /var/www/formlogic/ui/dist/hosted-runtime>
        FallbackResource disabled
        Header always set Access-Control-Allow-Origin "*"
        Header always set X-Content-Type-Options "nosniff"
        <FilesMatch "^(index|host)\.html$">
            Header always set X-Frame-Options "SAMEORIGIN"
            # allow-downloads: the frame's own sandbox decides which app may save a file.
            Header always set Content-Security-Policy "sandbox allow-scripts allow-downloads; frame-ancestors 'self'; base-uri 'self'; object-src 'none'"
            # no-transform: a CDN leaves them as sent (Cloudflare's Web Analytics adds its script otherwise).
            Header set Cache-Control "no-cache, no-transform"
        </FilesMatch>
    </Directory>

    # Backend API — exposes backend/public ONLY (never backend/storage, backend/logs, or .env).
    Alias /api /var/www/formlogic/backend/public
    <Directory /var/www/formlogic/backend/public>
        AllowOverride All
        Require all granted
    </Directory>

    # PT hands the result on to Alias: without it the rule is taken as a file under the document root.
    RewriteEngine On
    RewriteRule ^/api/(.*)$ /api/index.php [QSA,PT,L]
    # The backend also answers at the domain root, per Host, as in the nginx example below.
    RewriteRule ^/(manifest\.json|\.well-known/((formlogic-app|assetlinks)\.json|aokie-companion(\.json)?|oauth-authorization-server|oauth-protected-resource(/.*)?))$ /api/index.php [QSA,PT,L]
    # A link-preview service fetching the site or an app gets its name, description and image, as the
    # bundled .htaccess does where the backend sits beside it (it cannot see it from here).
    RewriteCond %{HTTP_USER_AGENT} (facebookexternalhit|Twitterbot|Slackbot|Discordbot|LinkedInBot|WhatsApp|TelegramBot|SkypeUriPreview|redditbot|Pinterestbot|Embedly|vkShare|Iframely|Mastodon|Bluesky) [NC]
    RewriteRule ^/(app/[^/]+(/native)?/?)?$ /api/index.php [QSA,PT,L]
</VirtualHost>
```

</details>

<details>
<summary><strong>Example Nginx config (HTTPS)</strong></summary>

```nginx
# What a browser has to ask for every time. sw.js is how it learns of a release, and a CDN keeps a
# script sent with no Cache-Control, which leaves returning visitors on the old release's page.
# As in the bundled .htaccess; an empty value sends no header.
map $uri $formlogic_cache {
    default          "";
    /index.html      "no-cache";
    /sw.js           "no-cache";
    /registerSW.js   "no-cache";
    /domain-head.js  "no-cache";
    # A build file named after its content never changes, so a browser keeps it.
    "~^/(assets|hosted-runtime/assets|app-editors/[^/]+/assets)/[^/]+-[A-Za-z0-9_-]{8}\.[a-z0-9]+$" "public, max-age=31536000, immutable";
}

# Redirect all plain HTTP to HTTPS.
server {
    listen 80;
    server_name formlogic.example.com;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl;
    server_name formlogic.example.com;

    ssl_certificate     /etc/letsencrypt/live/formlogic.example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/formlogic.example.com/privkey.pem;

    # Serve ui/dist ONLY (never expose backend/storage, backend/logs, or .env).
    root /var/www/formlogic/ui/dist;
    index index.html;

    # The app engine (assets/zipp_wasm_bg-*.wasm, 4.4 MB) has a brotli twin the build wrote beside
    # it (.wasm.br, about 1.3 MB), as the bundled .htaccess sends it. brotli_static is the ngx_brotli
    # module (Debian and Ubuntu: libnginx-mod-http-brotli-static), and nginx refuses to start on a
    # directive it does not know, so it waits here for that module: uncomment it then. Until then
    # gzip compresses the engine, and the rest, per request.
    # brotli_static on;
    gzip on;
    gzip_vary on;
    gzip_types text/css text/javascript application/javascript application/json application/manifest+json application/wasm image/svg+xml;


    # nginx stops at 1 MB unless told. The app keeps ordinary requests far below this, and grants
    # the full size to backup and upgrade uploads alone: see "Request-size layers" in DEPLOYMENT.md.
    client_max_body_size 220m;

    # Frontend (SPA fallback). Nothing else may frame the shell, as in the bundled .htaccess.
    location / {
        try_files $uri $uri/ /index.html;
        add_header Cache-Control $formlogic_cache;
        add_header X-Content-Type-Options "nosniff" always;
        add_header Referrer-Policy "strict-origin-when-cross-origin" always;
        add_header Permissions-Policy "geolocation=(self), microphone=(self), camera=(self), payment=()" always;
        add_header X-Frame-Options "DENY" always;
        add_header Content-Security-Policy "frame-ancestors 'none'; base-uri 'self'; object-src 'none'" always;
    }

    # Files nobody meant to publish, as in the bundled .htaccess: a dot folder or file (.git/config)
    # and a backup or a dump left beside the site. /api/ is matched first (^~), so its routes are
    # untouched, and .well-known is answered by the backend below.
    location ~ /\.(?!well-known(?:/|$)) { return 404; }
    location ~* \.(?:bak|old|orig|save|swp|sql(?:\.gz)?|sqlite3?(?:-wal|-shm)?|db|tar|tar\.gz|tgz|zip|7z|rar)$ { return 404; }

    # A build file that isn't here is a page from an older release asking for it. Answered with the
    # app shell it is an HTML "script", and a CDN keeps that under the script's name.
    location ^~ /assets/ {
        try_files $uri =404;
        add_header Cache-Control $formlogic_cache;
        add_header X-Content-Type-Options "nosniff" always;
    }

    # The public form runtime is meant to be embedded. rewrite stays in this block, so these headers
    # are the ones sent: try_files would go back through location /, which refuses every frame.
    location /form/ {
        rewrite ^ /index.html break;
        add_header Cache-Control "no-cache";
        add_header X-Content-Type-Options "nosniff" always;
        add_header Referrer-Policy "strict-origin-when-cross-origin" always;
        add_header Permissions-Policy "geolocation=(self), microphone=(self), camera=(self), payment=()" always;
        add_header Content-Security-Policy "frame-ancestors *; base-uri 'self'; object-src 'none'" always;
    }

    # The custom-screen host is framed by a form, which any page may embed, so it sandboxes itself:
    # anything may frame it, and nothing that does gets this origin.
    location = /screen-host.html {
        add_header Content-Security-Policy "sandbox allow-scripts; frame-ancestors *; base-uri 'self'; object-src 'none'" always;
    }
    # The app editors are framed by the shell, and by nothing else.
    location ^~ /app-editors/ {
        try_files $uri $uri/ =404;
        add_header Cache-Control $formlogic_cache;
        add_header X-Frame-Options "SAMEORIGIN" always;
        add_header Content-Security-Policy "frame-ancestors 'self'; base-uri 'self'; object-src 'none'" always;
    }

    # Static hosted runtime only; do not apply permissive CORS to /api.
    location ^~ /hosted-runtime/ {
        try_files $uri $uri/ =404;
        add_header Cache-Control $formlogic_cache;
        add_header Access-Control-Allow-Origin "*" always;
        add_header X-Content-Type-Options "nosniff" always;
    }

    # The site's ZIPP folder, one folder per ZIPP named by its engine (as ui/public/zipp/.htaccess
    # has it): the app frame, an opaque origin, imports the glue and fetches the torch package from
    # here. A missing file is a 404, never the app shell; a folder's files never change.
    location ^~ /zipp/ {
        try_files $uri =404;
        types { text/javascript js; application/wasm wasm; application/json json; }
        add_header Access-Control-Allow-Origin "*" always;
        add_header X-Content-Type-Options "nosniff" always;
        add_header Cache-Control "public, max-age=31536000, immutable";
    }

    # The two runtime documents sandbox themselves. nginx drops inherited add_header lines, so
    # these repeat them, and exact matches win over the prefix above. allow-downloads: the frame's own
    # sandbox decides which app may save a file (only one its owner lets use files). no-transform:
    # a CDN leaves them as sent (Cloudflare's Web Analytics adds its script to pages otherwise).
    location = /hosted-runtime/index.html {
        add_header Cache-Control "no-cache, no-transform";
        add_header Access-Control-Allow-Origin "*" always;
        add_header X-Content-Type-Options "nosniff" always;
        add_header X-Frame-Options "SAMEORIGIN" always;
        add_header Content-Security-Policy "sandbox allow-scripts allow-downloads; frame-ancestors 'self'; base-uri 'self'; object-src 'none'" always;
    }
    location = /hosted-runtime/host.html {
        add_header Cache-Control "no-cache, no-transform";
        add_header Access-Control-Allow-Origin "*" always;
        add_header X-Content-Type-Options "nosniff" always;
        add_header X-Frame-Options "SAMEORIGIN" always;
        add_header Content-Security-Policy "sandbox allow-scripts allow-downloads; frame-ancestors 'self'; base-uri 'self'; object-src 'none'" always;
    }

    # Backend API: everything under /api/ goes to its one front controller, and no file is served.
    # nginx gives up on a quiet request at 60 seconds. A Studio round, an update and a backup may
    # each take ten minutes, and PHP goes on working behind the 504.
    location ^~ /api/ {
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
        include fastcgi_params;
        fastcgi_read_timeout 660s;
        fastcgi_param SCRIPT_FILENAME /var/www/formlogic/backend/public/index.php;
    }

    # A link to a SoftN app (at /app/<slug>, or the root of its own domain), fetched by a service that
    # shows a preview of it and runs no script: the backend writes the app's name, description and
    # image into the page. rewrite keeps the address the backend reads (REQUEST_URI). Everyone else
    # gets the SPA, as above.
    set $formlogic_preview 0;
    if ($http_user_agent ~* "(facebookexternalhit|Twitterbot|Slackbot|Discordbot|LinkedInBot|WhatsApp|TelegramBot|SkypeUriPreview|redditbot|Pinterestbot|Embedly|vkShare|Iframely|Mastodon|Bluesky)") { set $formlogic_preview 1; }
    location = / {
        if ($formlogic_preview) { rewrite ^ /api/ last; }
        try_files /index.html =404;
        # nginx drops inherited add_header lines: these are location /'s, every one.
        add_header Cache-Control $formlogic_cache;
        add_header X-Content-Type-Options "nosniff" always;
        add_header Referrer-Policy "strict-origin-when-cross-origin" always;
        add_header Permissions-Policy "geolocation=(self), microphone=(self), camera=(self), payment=()" always;
        add_header X-Frame-Options "DENY" always;
        add_header Content-Security-Policy "frame-ancestors 'none'; base-uri 'self'; object-src 'none'" always;
    }
    location ~ ^/app/[^/]+(/native)?/?$ {
        if ($formlogic_preview) { rewrite ^ /api/ last; }
        try_files /index.html =404;
        # nginx drops inherited add_header lines: these are location /'s, every one.
        add_header Cache-Control $formlogic_cache;
        add_header X-Content-Type-Options "nosniff" always;
        add_header Referrer-Policy "strict-origin-when-cross-origin" always;
        add_header Permissions-Policy "geolocation=(self), microphone=(self), camera=(self), payment=()" always;
        add_header X-Frame-Options "DENY" always;
        add_header Content-Security-Policy "frame-ancestors 'none'; base-uri 'self'; object-src 'none'" always;
    }

    # The backend also answers at the domain root, per Host: custom-domain launch, the OAuth discovery
    # the MCP connector flow reads, and Aokie Companion discovery. /oauth/authorize needs no rule: the
    # consent page is an SPA route.
    location ~ ^/(manifest\.json|\.well-known/((formlogic-app|assetlinks)\.json|aokie-companion(\.json)?|oauth-authorization-server|oauth-protected-resource(/.*)?))$ {
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME /var/www/formlogic/backend/public/index.php;
    }
}
```

Behind a TLS-terminating reverse proxy or load balancer instead? Keep the server blocks on HTTP internally but ensure the proxy sets `X-Forwarded-Proto: https` so the app treats the request as secure (and still issues `Secure` cookies).

</details>

For production also update `backend/.env`:

```ini
APP_ENV=production
APP_DEBUG=false
CORS_ORIGIN=https://formlogic.example.com
COOKIE_DOMAIN=.example.com
```

And `ui/.env`, then rebuild (`cd ui && npm run build`):

```ini
VITE_API_URL=/api
```

> **One domain, no separate API host.** With `VITE_API_URL=/api` the SPA calls the backend on the **same origin**, so a single domain serves both — route `/api` to PHP and serve `ui/dist` for everything else. No second domain and no CORS config are needed. Only set a separate `VITE_API_URL` + `CORS_ORIGIN` if you deliberately host the API on its own domain.

Custom app domains (running an app on a customer's own domain) additionally use three root-level paths — `/.well-known/formlogic-app.json`, `/manifest.json`, `/.well-known/assetlinks.json` — which the shipped `ui/public/.htaccess` already routes to the API on single-domain Apache deploys, as the nginx example does. See [docs/CUSTOM_APP_PLATFORM.md](../docs/CUSTOM_APP_PLATFORM.md#custom-domains--app-launch).

### Distributable zip (packaged release)

`node scripts/package-dist.mjs` (from the repo root) builds a ready-to-upload release zip in the single-domain layout: the built UI at the zip root, the production-filtered backend under `api/`, plus the `install.php` wizard, `INSTALL.txt`, `UPGRADE.txt`, and `VERSION` — output at `dist-package/formlogic-<version>.zip` (flags: `--skip-ui-build`, `--no-install`, `--out <dir>`, `--keep-staging`).
The packager checks the release inventory with `php api/bin/install-public.php --check`.
If a new public asset type fails that check, review its destination in
`backend/src/Support/DeploymentLayout.php` and add a test in `scripts/installer-public.test.mjs`.
The original archive layout keeps existing updaters compatible.

The [package workflow](../.github/workflows/package.yml) is **manual-only**. Use Actions → **Package (distributable zip)** → **Run workflow**. Selecting a `v*` tag attaches the zip to that tag's GitHub release after its verification jobs pass. Selecting a branch creates an artifact without publishing a release. Pushing a tag alone does not start this workflow. Prepare the [hosted runtime](#5-hosted-app-runtime) and matching [server sandbox](#6-form-scripting-runtime) before packaging from source. Packaging checks the three files in `ui/dist/bot/` even with `--skip-ui-build`.

## Tests and checks

Automatic push/PR checks are temporarily paused. Run the relevant checks locally, or explicitly start a manual workflow; a push does not establish that its checks passed. Use a disposable local test database and account for tests that create or remove records.

### Backend (PHPUnit)

```bash
cd backend
composer test          # runs phpunit (unit + integration suites, tests/)
composer analyse       # PHPStan
php -l path/to/File.php   # quick syntax check on a single file
```

### Frontend

```bash
cd ui
npm run test           # vitest run (unit tests, single pass)
npm run test:unit      # vitest in watch mode
npm run typecheck:test # type-check test files
npm run lint           # eslint
npm run build          # type-check and build the production SPA
npx playwright install chromium
npm run test:zipp-sharing
npm run test:ui        # isolated production preview on 127.0.0.1:4173
```

### End-to-end (Playwright)

The full suite needs a running frontend and API, a disposable test database and a provisioned demo. To serve the built UI and API together, build with `VITE_API_URL=/api`, free port 8080 and run the [CI router](ci/router.php) from `formlogic/`.

```bash
php -S 127.0.0.1:8080 -t ui/dist ci/router.php
```

In a second terminal, start in `formlogic/` and point both variables to that server.

```bash
cd ui
E2E_BASE_URL=http://127.0.0.1:8080 E2E_API_URL=http://127.0.0.1:8080 npm run test:e2e
```

The default `E2E_BASE_URL` is `http://formlogic.local` (see `ui/playwright.config.ts`). Tests use the system-installed Chrome (`channel: 'chrome'`), so no Playwright browser download is needed.

## Tech stack

### Frontend

| Layer | Technology |
|-------|-----------|
| Framework | React 19 + TypeScript |
| Build | Vite 8 |
| Styling | Tailwind CSS 4 |
| State | Zustand 5 (persisted stores) |
| Routing | React Router 7 |
| Charts | recharts (widget dashboards + reports) |
| Drag & Drop | @dnd-kit |
| Animation | Framer Motion |
| Icons | Lucide React |
| PWA | vite-plugin-pwa |
| Scripting (browser) | ZIPP WASM in a Web Worker |
| Hosted app UI | Softn shared runtime in a sandboxed frame |

### Backend

| Layer | Technology |
|-------|-----------|
| Framework | PHP 8.2+ / Slim 4 |
| Auth | HttpOnly cookie sessions (JWT-signed) + scoped API keys + ephemeral MCP tokens |
| Database | MySQL (global metadata), per-form SQLite responses, per-hosted-app SQLite deployment and records |
| Logging | Monolog |
| DI | PHP-DI |
| Scripting (server) | zipp, as a WebAssembly guest under a wasmtime launcher built from the installed Softn release's ZIPP release (no Node.js) |
| Signing | Ed25519 via libsodium (packages + client manifests) |

### Scripting engine

The [form scripting runtime](#6-form-scripting-runtime) uses a shared expression corpus to check browser and server behavior. The parity check requires both sides to run the same ZIPP release.

- **Browser** — the `ui/vendor/zipp/` module runs in a dedicated Web Worker for validation, conditional logic and calculated fields. Engine limits and the worker watchdog bound evaluation.
- **Server** — a launcher (under `backend/bin/runtime/`, selected per-OS, built from ZIPP source by CI or `scripts/build-runtime.sh`) invoked by `SandboxRunner` via `proc_open`; inside it the [zipp](https://github.com/f2i-com/zipp.org) engine runs as a WASI guest under wasmtime, behind a hard memory ceiling, a fuel budget and no filesystem or network capability. `onSubmit` `ctx.db`/`ctx.http`/`ctx.utils` calls are handled in PHP over a synchronous RPC, keeping the SSRF/DNS-pinning guards on the trusted side.

Host access is denied by default; each evaluation receives only its permitted bindings, and runaway scripts are stopped by the sandbox budgets or watchdog. The same sandbox also runs app-level and form-level **custom logic** (effect + permission model — see [custom app platform](../docs/CUSTOM_APP_PLATFORM.md#app-logic-zipp-sandbox)).

**Edit the prelude only at `ui/src/lib/formlogic/prelude.js`** — the build's `prebuild` step (`npm run sync:prelude`) syncs it into `backend/resources/`.

Hosted client `.logic` calls named private backend actions through FormLogic's authenticated bridge. The backend resolves the app identity and gives each action access to that app's records. Private action source stays on the server; the client download contains only public interface files. See [hosted apps](../docs/HOSTED_APPS.md) for the action API, access rules and limits.

Hosted databases live in `backend/storage/hosted-apps/<sha256(appId)>.sqlite`; `SQLITE_STORAGE_PATH` configures form response databases separately. The PHP user needs write access to both directories. Include hosted databases in operator backups: current account/form exports do not include them. Use **Download database** for a consistent hosted-app snapshot, or the SQLite backup procedure in the hosting guide.

## Project structure

```
formlogic/
├── install.php                    # Browser install wizard (delete after install)
├── install.sh                     # CLI install script (Linux / macOS / Git Bash)
├── backend/
│   ├── public/index.php           # All routes, DI container, middleware wiring
│   ├── config/settings.php        # Environment config
│   ├── database/schema.sql        # MySQL schema export (+ migrate.php)
│   ├── bin/                       # Maintenance CLIs (upgrade, provision-demo, workers) + runtime/ sandbox launchers
│   ├── resources/                 # Synced prelude + bundled sample apps
│   ├── scripts/                   # dev-only: build-expression-corpus.php (provision-demo.php lives in bin/ so it ships)
│   ├── .env.example               # Annotated backend environment template
│   ├── tests/                     # PHPUnit (Unit/ + Integration/)
│   └── src/
│       ├── Controllers/           # Auth, Form, Response, App, AppDomain, AppManifest, Pack, AI, Mcp, Billing, ...
│       ├── Services/              # FormLogicRuntime, PackService, SigningService, AppDomainService, ReportService, ...
│       ├── Middleware/            # Auth, ApiKey, CORS, CSRF, RateLimit, SecurityHeaders, BodySize, DemoReadOnly, CloudWriteGate
│       ├── Models/                # User, Form, App, AppRole, AppUser, AppUserGroup
│       ├── Database/              # MySQLConnection + SQLiteConnection
│       ├── Constants/             # AppPermissions
│       └── Helpers/               # IpResolver, IpSafety, AppUrl, CustomLogicSanitizer, PackCapabilities, RecordLabel
│
├── ui/
│   ├── .env.example               # Frontend environment template
│   ├── e2e/                       # Playwright specs (run against a live deploy)
│   ├── public/hosted-runtime/      # Generated Softn runtime assets (not tracked)
│   ├── public/app-editors/         # Generated SoftN editors
│   ├── public/bot/                 # Guide SDK and generated voice assets
│   ├── vendor/zipp-wasm/           # Engine shipped by SoftN
│   ├── vendor/zipp/                # Engine selected for the browser worker
│   ├── scripts/                   # Prelude/template sync, runtime build, marketplace and QA tooling
│   └── src/
│       ├── pages/                 # Top-level pages + pages/apps/ (app admin)
│       ├── components/
│       │   ├── app-runtime/       # App runtime (form views, widget dashboards, data tables)
│       │   ├── apps/              # App management panels (domains, logic, deploy)
│       │   ├── builder/           # Form builder (field palette, script editor, AI generator)
│       │   ├── layout/            # App shell, sidebar, header, mobile nav
│       │   └── ui/                # Shared UI components
│       ├── stores/                # Zustand stores (auth, form, app, response, runtime, ...)
│       ├── client-runtime/        # App-logic host, effects/permissions, connectors
│       ├── sdk/                   # FormLogic SDK (permission-aware hooks + components)
│       ├── application-package/   # .formlogic package types + validator
│       ├── lib/formlogic/         # zipp engine wrapper (Web Worker) + shared prelude
│       ├── types/                 # TypeScript interfaces (form, app, custom logic)
│       └── data/packs/            # Marketplace pack bundles
│
├── native-runtime/                # Tauri v2 shell (Rust) — see its README
└── README.md                      # This file
```

## Architecture notes

- **Data storage** — MySQL holds users, forms (metadata + field definitions), apps, roles, permissions, audit log, webhooks and response metadata. Each form has a SQLite response database; each hosted project has a separate SQLite deployment/record database. Back up both storage paths.
- **One backend, many portals** — a form can be attached to many apps (`app_forms` many-to-many) and every app reads/writes the same records; member payloads are filtered server-side by role. See [docs/ONE_BACKEND_MANY_PORTALS.md](../docs/ONE_BACKEND_MANY_PORTALS.md).
- **Auth** — HttpOnly cookies with JWT-signed tokens; CSRF via double-submit cookie, validated on state-changing requests.
- **Storage modes** — forms can live in browser localStorage (no account) or sync to the backend; the preference persists.
- **Scripting** — conditional visibility, custom validation, calculated fields, and a server-authoritative `onSubmit` script that can read the record (`ctx.answers` / `ctx.db.getField`), write derived fields (`ctx.db.setField`), set tags/status, or reject. Scripts run **synchronously** (don't `await` `ctx.http`/`ctx.db`). `hidden` fields are the natural home for computed output.

## Environment variables

Start with **`backend/.env.example`** for local configuration. The defaults below describe runtime fallbacks; the example explicitly enables development mode. Admin-managed plan and Site AI settings are separate from environment variables; see [platform settings](../docs/FREE_PLANS_AND_AI_SETUP.md#administrator-controls).

### Backend (`backend/.env`)

| Variable | Default | Description |
|----------|---------|-------------|
| `APP_ENV` | `production` | Only explicit `development` enables development behavior |
| `APP_DEBUG` | `false` | Detailed errors only when also in development mode |
| `DB_HOST` | `localhost` | MySQL host |
| `DB_PORT` | `3306` | MySQL port |
| `DB_DATABASE` | `formlogic` | MySQL database name |
| `DB_USERNAME` | `formlogic` | MySQL user |
| `DB_PASSWORD` | | MySQL password (**required in production**) |
| `SQLITE_STORAGE_PATH` | `storage/forms` | Per-form SQLite directory (relative to `backend/`) |
| `JWT_SECRET` | | JWT signing secret, min 32 chars (**required in production**) |
| `JWT_EXPIRY` | `86400` | Token lifetime in seconds (24h) |
| `AUDIT_HMAC_KEY` | | HMAC key for audit-log integrity (**required in production**) |
| `DATA_ENCRYPTION_KEY` | | Encrypts hosted app records and stored secrets. Keep a copy away from the server: see `docs/DATA_ENCRYPTION.md` |
| `DATA_ENCRYPTION_KEY_PREVIOUS` | | Old keys while changing the key |
| `BACKUP_PUBLIC_KEY` | | Seals nightly backups to this key (`bin/open-backup.php --new-key-pair`) |
| `CORS_ORIGIN` | `http://localhost:5173` | Allowed CORS origin |
| `CORS_ALLOWED_ORIGINS` | | Additional CORS origins (comma-separated) |
| `COOKIE_DOMAIN` | | Cookie domain (empty = current domain) |
| `UPLOAD_MAX_FILE_SIZE` | `10485760` | Max upload size in bytes (10MB) |
| `AI_BASE_URL` | `https://api.openai.com/v1` | Operator-funded Site AI endpoint; an OpenAI-compatible API base URL |
| `AI_API_KEY` | | API key; optional — leave blank for a keyless local server |
| `AI_MODEL` | `gpt-4o` | Text model for AI generation |
| `AI_VISION_MODEL` | `AI_MODEL` | Vision model for image/document extraction |
| `AI_ENABLED` | `true` | Additional Site AI gate: `false` disables it. Site AI still defaults **off** in admin settings, even with a server key present. Does not disable BYO providers or MCP. |
| `REQUIRE_VERIFIED_PACKAGES` | `false` | Require every package/pack import to be verified for the importing account (signed by this server and exported by that account) |

Legacy `OPENAI_API_KEY` / `OPENAI_API_URL` / `OPENAI_MODEL` names are still honored as fallbacks for the `AI_*` variables.

### Frontend (`ui/.env`)

| Variable | Default | Description |
|----------|---------|-------------|
| `VITE_API_URL` | `/api` | Same-origin API path in development and production |
| `VITE_API_PROXY_TARGET` | `http://127.0.0.1:8080` in development | PHP target for Vite's `/api` proxy; `off` disables it. No production proxy is started by this setting. |
| `VITE_PUBLIC_DOMAIN` | `formlogic.com` | Domain shown in landing-page mockups + sales contact (baked in at build time) |

## API overview

Three ways in, all documented elsewhere:

- **Internal API** (`/api/...`) — cookie-authenticated; everything the SPA does: auth, forms, responses, apps (incl. companion apps, form relations, custom domains, signed exports), app runtime (incl. `sync/batch` offline sync, activity, reports), packs/marketplace, billing. Routes are all declared in `backend/public/index.php`.
- **External REST API** (`/api/v1/...`) — API-key authenticated (`Authorization: Bearer flk_…`, scoped keys created in Settings → API keys). Submissions run the full pipeline including the `onSubmit` script. Full reference: **[docs/API.md](../docs/API.md)**.
- **MCP server** (`POST /api/mcp`) — scoped access for external AI clients to build and edit apps. See **[MCP setup and tool reference](../docs/MCP.md)**.

## Field types

| Type | Description |
|------|-------------|
| `short_text` | Single-line text input |
| `long_text` | Multi-line textarea |
| `email` | Email with validation |
| `phone` | Phone number |
| `number` | Numeric input |
| `url` | URL input |
| `date` | Date picker |
| `time` | Time picker |
| `datetime` | Date + time picker |
| `dropdown` | Select dropdown |
| `multiple_choice` | Radio buttons |
| `checkboxes` | Multiple selection |
| `rating` | Star rating |
| `scale` | Linear scale (1-10) |
| `file_upload` | File attachment |
| `signature` | Signature pad |
| `calculated` | Computed from expression |
| `linked_record` | Reference to another form's response |
| `location` | Latitude / longitude capture |
| `hidden` | Stores a default, computed, or script-set value — never shown to respondents, saved with the response and included in exports |
| `statement` | Display-only text/media |
| `welcome_screen` | Form intro screen |
| `thank_you` | Form completion screen |

## Security

- **HttpOnly cookies** for session tokens (not accessible to JavaScript)
- **CSRF protection** with the double-submit cookie pattern
- **Rate limiting** per endpoint class: auth 10/min, form mutations 20/min, submissions 30/min, public form views 60/min, external API + MCP 120/min
- **Mail limits** on mail sent to an address an account chose, which carries text the account wrote: app invitations (an account may send 50 an hour and 200 a day; one address may be sent 5 a day) and form new-response notifications (200 an hour and 1000 a day per form owner; 100 a day to one address, except the owner's own sign-in address). An invitation past a limit is refused with HTTP 429 `email_limit` and a plain message; a notification past one is not sent, and the submission is unaffected. Every mail not sent is logged (`Email not sent: limit reached`). Limits apply only when mail is configured.
- **Security headers** (X-Content-Type-Options, X-Frame-Options, CSP, etc.)
- **Input validation** with type checking and constraint enforcement
- **SSRF protection** on webhooks, `ctx.http`, and domain probes — DNS resolution checks and private/reserved IP blocking, re-resolved per request
- **Sandboxed scripting** — user scripts run in isolated zipp sandboxes with bounded execution and explicitly granted host bindings; no direct DOM, filesystem or network access
- **Signed packages & manifests** — Ed25519 signatures over `.formlogic` exports and client manifests; tampered archives are rejected on import
- **Hash-chained audit log** with HMAC-SHA256 integrity verification (`GET /api/admin/audit/verify`)
- **Body size limits** on uploads; **User-Agent sanitization** against stored XSS

## Troubleshooting

### "SECURITY ERROR: JWT_SECRET must be set" on first request
`APP_ENV` is `production` but `JWT_SECRET` is empty. Either set `APP_ENV=development` in `backend/.env` for local development, or generate a secret (`php -r "echo bin2hex(random_bytes(32));"`) and set it.

### API requests fail or return HTML instead of JSON
Keep `VITE_API_URL=/api`; confirm the PHP server is running and Vite's proxy target reaches it. Restart Vite after editing `.env`. In production, route `/api` to PHP before the SPA fallback. If you deliberately use a separate API origin, configure `CORS_ORIGIN`/`CORS_ALLOWED_ORIGINS` for the frontend and verify cookie policy.

### Hosted preview is blank or a build reports a missing hosted runtime
From `formlogic/ui/`, run `node ../../scripts/fetch-softn-release.mjs --check`. If files are missing or the inventory fails, repeat the [runtime installation](#5-hosted-app-runtime) and rebuild the UI. Verify that the deployed `/hosted-runtime/index.html` and its JS/WASM files load with the required static asset headers. See [hosting troubleshooting](../docs/HOSTED_APPS.md#troubleshooting).

### Guide download or checksum failure

From `formlogic/ui/`, run `node ../../scripts/fetch-bot-release.mjs --check` to identify the failing file. Rerun without `--check` to fetch the two voice assets as needed. If the SDK fails, compare `public/bot/bot-embed.js` with the tracked file for this checkout. The fetcher never overwrites the SDK.

### Scripting (form logic / validation / calculations) not running

- **Browser** — run `node scripts/fetch-softn-release.mjs --check` at the repository root. Confirm the worker can load the WASM bundled from `formlogic/ui/vendor/zipp/`.
- **Server** — check the [launcher for your platform](runtime/README.md#building) under `backend/bin/runtime/` and make sure its ZIPP release matches the browser. On Linux, run `chmod +x backend/bin/runtime/formlogic-runtime-linux-x86_64` from `formlogic/` if the executable bit is missing.

### MySQL connection refused
- Verify MySQL is running: `mysql -u root -p -e "SELECT 1"`
- Check `DB_HOST`, `DB_PORT`, `DB_USERNAME`, `DB_PASSWORD` in `backend/.env`
- Ensure the database exists: `mysql -u root -p -e "CREATE DATABASE IF NOT EXISTS formlogic CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"`

### PHP extensions missing
Check with `php -m`. On Ubuntu/Debian:
```bash
sudo apt install php8.2-mysql php8.2-sqlite3 php8.2-mbstring php8.2-xml
```

### AI generation not working
Check the selected source in **Connect your AI** and run its connection test. For OAIY, confirm browser pairing, provider readiness and the exact advertised gateway endpoint; browser pairing is separate from linking the FormLogic account for background records and flows. Direct browser providers need browser-compatible CORS.

Some server-side generation routes still require operator-funded Site AI. For those, an admin must enable Site AI and configure `AI_BASE_URL`, model and any required key; `AI_ENABLED=false` overrides the admin switch. Check `GET /api/ai/status`. Production blocks provider keys over plain HTTP unless the explicit loopback-only exception is enabled. See [AI setup and limits](../docs/FREE_PLANS_AND_AI_SETUP.md).

## Upstream scripting runtime

- **[zipp](https://github.com/f2i-com/zipp.org)** — the JavaScript engine behind form logic in the browser, on the server and on the desktop; **[wasmtime](https://wasmtime.dev)** — the WebAssembly runtime the server launcher embeds

## License

Proprietary, source-available. Free to self-host and modify for your own use; selling or offering it as a paid/hosted service requires a commercial agreement. See [LICENSE](../LICENSE).

### Installer recovery and marketplace setup

The web installer publishes the installable marketplace catalogue using a bounded `--catalog-only` run. Bulk demo-account installation and sample records run separately from a shell to avoid hosting/Cloudflare request timeouts:

```sh
php api/bin/provision-demo.php
```

Use `backend/bin/provision-demo.php` in a source checkout. The command is idempotent. If catalogue setup could not finish during web installation, rerun it with `--catalog-only` to publish only the catalogue. Failures show an error reference in the wizard and are logged in the hosting PHP error log and, when writable, `api/logs/installer.log`. The browser retains the last request error for that tab. After an interrupted install, preserve `.env` and storage; reload the wizard and use its existing-installation checks before retrying. Never enable environment replacement merely to recover from a timeout.
