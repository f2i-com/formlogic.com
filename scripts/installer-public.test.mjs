import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { spawn, spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, statSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';

const source = resolve(dirname(fileURLToPath(import.meta.url)), '../formlogic');
const php = process.env.FORMLOGIC_TEST_PHP || 'php';

function fixture(t, extra = {}) {
  const root = mkdtempSync(join(tmpdir(), 'formlogic-layout-'));
  t.after(() => rmSync(root, { recursive: true, force: true, maxRetries: 3 }));
  const zip = join(root, 'release');
  const site = join(root, 'test site');
  const files = {};
  const release = {
    'api/bin/install-public.php': readFileSync(join(source, 'backend/bin/install-public.php')),
    'api/src/Support/DeploymentLayout.php': readFileSync(join(source, 'backend/src/Support/DeploymentLayout.php')),
    'api/resources/apache-public.conf': readFileSync(join(source, 'backend/resources/apache-public.conf')),
    'api/public/index.php': '<?php echo "API ", $_SERVER["REQUEST_URI"];',
    'api/.env.example': 'APP_ENV=production',
    'api/vendor/autoload.php': 'private',
    'api/VERSION': '1.0.0',
    'api/storage/forms/.gitkeep': '',
    'api/logs/.htaccess': 'Require all denied',
    '.htaccess': readFileSync(join(source, 'ui/public/.htaccess')),
    'hosted-runtime/.htaccess': 'Header always set Access-Control-Allow-Origin "*"',
    'hosted-runtime/index.html': 'runtime',
    'zipp/.htaccess': 'AddType application/wasm .wasm',
    '.well-known/assetlinks.json': '[]',
    'index.html': 'formlogic',
    'assets/app.js': 'app',
    'install.php': '<?php echo "setup";',
    'engine-identity.json': '{}',
    'INSTALL.txt': 'instructions',
    'UPGRADE.txt': 'instructions',
    VERSION: '1.0.0',
    ...extra,
  };
  for (const [path, value] of Object.entries(release)) {
    mkdirSync(dirname(join(zip, path)), { recursive: true });
    writeFileSync(join(zip, path), value);
    files[path] = createHash('sha256').update(value).digest('hex');
  }
  writeFileSync(join(zip, 'manifest.json'), JSON.stringify({
    name: 'formlogic', layout: 'single-domain-v1', version: '1.0.0', files, fileCount: Object.keys(files).length,
  }));
  writeFileSync(join(zip, 'manifest.sig.json'), '{}');
  function run(...args) {
    const result = spawnSync(php, ['api/bin/install-public.php', ...args], { cwd: zip, encoding: 'utf8' });
    assert.ifError(result.error);
    return result;
  }
  return { root, zip, site, run };
}

test('the installer refuses a web request before loading the release', t => {
  const { zip, site } = fixture(t);
  const result = spawnSync(php, ['-r',
    '$_SERVER["REQUEST_METHOD"]="GET"; register_shutdown_function(function(){echo http_response_code();}); require "api/bin/install-public.php";',
    'install-public.php', site], { cwd: zip, encoding: 'utf8' });
  assert.ifError(result.error);
  assert.equal(result.stdout, '404');
  assert.ok(!existsSync(site));
});

test('a new public site serves the UI and keeps backend, inventory and setup private', t => {
  const { zip, site, run } = fixture(t);
  writeFileSync(join(zip, 'ignored.php'), 'must never be copied');
  const check = run('--check');
  assert.equal(check.status, 0, check.stderr);
  assert.ok(!existsSync(site));
  const result = run(site);
  assert.equal(result.status, 0, result.stderr);
  for (const file of ['index.html', 'assets/app.js', '.htaccess', '.well-known/assetlinks.json']) {
    assert.deepEqual(readFileSync(join(site, 'public', file)), readFileSync(join(zip, file)));
  }
  for (const file of ['manifest.json', 'manifest.sig.json', 'engine-identity.json', 'VERSION', '.env.example',
    'public/index.php', 'storage/forms/.gitkeep', 'logs/.htaccess']) {
    assert.ok(existsSync(join(site, 'api', file)), file);
    assert.ok(!existsSync(join(site, 'public', file)), file);
  }
  for (const file of ['api', 'INSTALL.txt', 'UPGRADE.txt', 'install.php', 'ignored.php', 'apache-formlogic.conf']) {
    assert.ok(!existsSync(join(site, 'public', file)), file);
  }
  const conf = readFileSync(join(site, 'apache-formlogic.conf'), 'utf8');
  if (process.platform !== 'win32') {
    assert.equal(statSync(join(site, 'api/storage/forms')).mode & 0o777, 0o750);
    assert.equal(statSync(join(site, 'api/manifest.json')).mode & 0o777, 0o640);
    assert.equal(statSync(join(site, 'public/assets')).mode & 0o777, 0o755);
  }
  assert.match(conf, /DocumentRoot ".*\/public"/);
  assert.match(conf, /%\{DOCUMENT_ROOT\}\/\.\.\/api\/\.env -f/);
  assert.doesNotMatch(conf, /@(?:SITE|ROUTES|ZIPP|WIZARD|RUNTIME)@|<Files "install.php">/);
  assert.equal(run(site, '--wizard').status, 1);
  assert.ok(!existsSync(join(site, 'public/install.php')));
});

test('wizard is opt-in and an existing or nested installation cannot be overwritten', t => {
  const { zip, site, run } = fixture(t);
  assert.equal(run(join(zip, 'public')).status, 1);
  const result = run(site, '--wizard');
  assert.equal(result.status, 0, result.stderr);
  assert.ok(existsSync(join(site, 'public/install.php')));
  writeFileSync(join(site, 'public/.htaccess'), 'local routing');
  const refreshed = run(site, '--apache-config');
  assert.equal(refreshed.status, 0, refreshed.stderr);
  assert.match(refreshed.stdout, /DocumentRoot ".*test site\/public"/);
  assert.doesNotMatch(refreshed.stdout, /local routing|<Files "install.php">/);
  assert.equal(readFileSync(join(site, 'public/.htaccess'), 'utf8'), 'local routing');
  writeFileSync(join(zip, 'api/.env'), 'local configuration');
  assert.equal(run('--check').status, 1);
});

test('corrupt or unclassified release files stop installation before publishing', t => {
  const { zip, site, run } = fixture(t);
  writeFileSync(join(zip, 'api/public/index.php'), 'changed');
  assert.match(run(site).stderr, /integrity check failed/);
  assert.ok(!existsSync(site));
  for (const path of ['assets/test.php.js', 'assets/.env', 'extensions/pack.js', 'secret.json']) {
    const bad = fixture(t, { [path]: 'not a public file' });
    assert.match(bad.run('--check').stderr, /Unmapped release file/);
  }
});

// Optional Windows Apache 2.4 integration check, using temporary files and a loopback port.
const httpd = process.env.FORMLOGIC_TEST_HTTPD;
const phpModule = process.env.FORMLOGIC_TEST_PHP_MODULE;
test('the generated Apache include serves only the public tree and the PHP controller', {
  skip: !httpd || !phpModule,
}, async t => {
  const { root, site, run } = fixture(t);
  const result = run(site, '--wizard');
  assert.equal(result.status, 0, result.stderr);
  writeFileSync(join(site, 'api/.env'), 'sensitive');
  writeFileSync(join(site, 'public/assets/unexpected.php'), '<?php echo "unexpected";');
  const server = createServer();
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const { port } = server.address();
  await new Promise(resolve => server.close(resolve));
  const apachePath = path => path.replaceAll('\\', '/');
  const modules = ['authz_core', 'authz_host', 'headers', 'setenvif', 'rewrite', 'dir', 'mime', 'alias'];
  const config = join(root, 'httpd.conf');
  const log = join(root, 'error.log');
  writeFileSync(config, [
    'ServerRoot "' + apachePath(dirname(dirname(httpd))) + '"',
    'Listen 127.0.0.1:' + port, 'ServerName 127.0.0.1',
    'PidFile "' + apachePath(join(root, 'httpd.pid')) + '"',
    'ErrorLog "' + apachePath(log) + '"',
    ...modules.map(m => 'LoadModule ' + m + '_module modules/mod_' + m + '.so'),
    'LoadModule php_module "' + apachePath(phpModule) + '"',
    'Include "' + apachePath(join(site, 'apache-formlogic.conf')) + '"',
  ].join('\n'));
  const opts = { windowsHide: true, env: { ...process.env, PATH: dirname(phpModule) + ';' + process.env.PATH } };
  const syntax = spawnSync(httpd, ['-t', '-f', config], { ...opts, encoding: 'utf8' });
  assert.equal(syntax.status, 0, syntax.stderr);
  const child = spawn(httpd, ['-X', '-f', config], opts);
  try {
    const request = path => fetch('http://127.0.0.1:' + port + path, { signal: AbortSignal.timeout(3000) });
    for (let i = 0; i < 80; i++) {
      if (await request('/index.html').catch(() => null)) break;
      await delay(100);
    }
    for (const path of ['/', '/api/health?detail=1', '/robots.txt', '/app/about', '/manifest.json',
      '/.well-known/assetlinks.json', '/api/vendor/autoload.php']) {
      assert.equal(await (await request(path)).text(), 'API ' + path, path);
    }
    assert.equal(await (await request('/install.php')).text(), 'setup');
    assert.equal(await (await request('/assets/app.js')).text(), 'app');
    assert.equal(await (await request('/settings')).text(), 'formlogic');
    assert.equal((await request('/hosted-runtime/index.html')).headers.get('access-control-allow-origin'), '*');
    for (const path of ['/api/.env', '/assets/unexpected.php', '/.htaccess']) {
      assert.equal((await request(path)).status, 403, path);
    }
  } catch (error) {
    if (existsSync(log)) t.diagnostic(readFileSync(log, 'utf8').slice(-2000));
    throw error;
  } finally {
    if (child.exitCode === null) {
      child.kill();
      await new Promise(resolve => child.once('exit', resolve));
    }
  }
});
