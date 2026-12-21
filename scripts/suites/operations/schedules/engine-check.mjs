// A FormLogic container starts a new PHP WebAssembly instance for every API call.
// Check that a second record from the same request path can get its own ID.
import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
import { createHash } from 'node:crypto'
import { resolve } from 'node:path'
import { pathToFileURL, fileURLToPath } from 'node:url'

const root = resolve(process.argv[2], 'formlogic/backend/resources/softn-native')
const dir = resolve(root, 'wasm/container')
const meta = JSON.parse(readFileSync(resolve(root, 'provenance.json')))
for (const name of ['zipp-php.wasm', 'zipp-php.glue.js']) {
  const digest = createHash('sha256').update(readFileSync(resolve(dir, name))).digest('hex')
  assert.equal(meta.containerEngines[name], digest)
}

if (process.argv[3]) {
  const engine = await import(pathToFileURL(resolve(dir, 'zipp-php.glue.js')))
  engine.initSync({module:readFileSync(resolve(dir, 'zipp-php.wasm'))})
  assert.ok(JSON.parse(engine.zippProfile()).features.includes('safe-sandbox'))
  const app = new engine.PhpApp()
  const blocked = process.argv[3] === 'unavailable'
  if (blocked) Object.defineProperty(globalThis, 'crypto', { value: undefined })
  try {
    app.mountFiles({'index.php':'<?php echo bin2hex(random_bytes(16));'})
    const req = {sapi:'zipp-server', server:{REQUEST_METHOD:'GET', REQUEST_URI:'/', SCRIPT_FILENAME:'/index.php'}}
    const raw = app.handleRequest('index.php', JSON.stringify(req))
    const result = JSON.parse(raw.metaJson)
    const body = raw.bodyBase64 ? Buffer.from(raw.bodyBase64, 'base64').toString() : result.body
    if (blocked) {
      assert.equal(result.status, 500)
      assert.match(body, /host randomness unavailable/)
    } else {
      assert.equal(result.status, 200)
      assert.match(body, /^[a-f0-9]{32}$/)
      process.stdout.write(body)
    }
  } finally {
    app.free()
  }
} else {
  const run = mode => {
    const child = spawnSync(process.execPath, [fileURLToPath(import.meta.url), process.argv[2], mode],
      {encoding:'utf8', timeout:30000, windowsHide:true})
    assert.equal(child.status, 0, child.error?.message || child.stderr)
    return child.stdout
  }
  const ids = Array.from({length:5}, () => run('create'))
  assert.equal(new Set(ids).size, ids.length, 'Duplicate guest IDs across requests')
  run('unavailable')
  console.log('Passed independent PHP record IDs and unavailable host provider checks')
}
