// Run the contiguous API section of an authorised SoftN acceptance file against
// a real installed app. The browser tests and the upgrade harness remain separate.
import { createInterface } from 'node:readline';
import { readFileSync } from 'node:fs';
import { createHash } from 'node:crypto';
import vm from 'node:vm';

const lines = createInterface({ input: process.stdin, crlfDelay: Infinity })[Symbol.asyncIterator]();
const send = value => process.stdout.write(JSON.stringify(value) + '\n');
let assertions = 0;
let requests = 0;
let writes = 0;
let last = '';
let status = 0;
const assert = (value, message) => {
  assertions++;
  if (!value) throw new Error(String(message).slice(0, 140));
};
async function fetchApi(method, path, body, headers) {
  last = path.split('?')[0].replace(/\/[0-9a-f-]{10,}/gi, '/id');
  send({ method, path, body, headers });
  const { value, done } = await lines.next();
  if (done) throw new Error('Missing FormLogic response');
  const response = JSON.parse(value);
  status = response.status;
  requests++;
  if (method !== 'GET' && status >= 200 && status < 300) writes++;
  const text = Buffer.from(response.bodyBase64, 'base64').toString('utf-8');
  let json = null;
  try { json = JSON.parse(text); } catch { /* non-JSON export */ }
  return { status, text, json, headers: response.headers };
}
try {
  const source = readFileSync(process.argv[2], 'utf8').replace(/\r\n/g, '\n');
  const fingerprint = createHash('sha256').update(source).digest('hex');
  const rows = source.split('\n');
  const first = rows.findIndex(line => line.includes('app.fetchApi('));
  const stop = rows.findIndex((line, index) => index > first &&
    /\bapp\.(runtimeErrors|handle|shadowRoot|flushAndDispose)|\bmountArchive\(|^\s*}\s*finally\s*\{/.test(line));
  if (first < 0 || stop <= first) throw new Error('Unknown API section');
  const head = rows.findIndex(line => /^export async function runSuite/.test(line));
  if (head < 0) throw new Error('Review external entrypoint');
  // Include the fixture's date arithmetic, helper functions and persistence IDs.
  // The browser harness mounts the app separately. Here the installed instance
  // supplied by FormLogic is the only permitted target.
  const locals = rows.slice(head+1,first).join('\n').match(
    /^  (?:let|const) (?!app\b|opts\b|storagePrefix\b|appId\b|results\b)(?:[A-Za-z_$][\w$]*) [^\n]*?(?:;[ \t]*$|=>\n(?:    [^\n]*\n)*?    [^\n]*;[ \t]*$|\{\n(?:    [^\n]*\n)*  \};)/gm
  ) ?? [];
  // FL-151's filesystem import belongs to a later archive migration. Leave it
  // out of this API-only section. A dependency on that binding must still fail.
  const helpers = [...rows.slice(0,head).filter(line => line !== "import { readFileSync } from 'node:fs';"), ...locals].join('\n');
  let body = rows.slice(first, stop).join('\n');
  // Keep the source assertion on unmodified guests. For installed upgrades, assert the
  // precise reviewed schema in both the package pin and actual health response.
  const schema = Number(process.argv[3]);
  const expected = Number(process.argv[4]);
  let schemaAssertion = false;
  for (const name of ['health.json.schema_version','health.json.schemaVersion','Number(h.json.schema_version)']) {
    if (schema > expected && expected > 0 && body.includes(name+' === '+expected+',')) {
      body = body.replace(name+' === '+expected+',',name+' === '+schema+',');
      schemaAssertion = schema;
    }
  }
  if (/(?<!\.)\b(?:process|require|import|eval|Function)\b\s*[.(]/.test(helpers + '\n' + body)) throw new Error('Review external dependency');
  // No fabricated results from the DOM, VM or storage. Every call crosses the native guest boundary.
  // Two fixtures supply their own throwing assertion. Instrument that function
  // without replacing its condition or evaluating the expression twice.
  const metered = helpers.replace(/^function assert\(cond, msg\) \{$/m, '$&\n  countCheck();');
  const script = new vm.Script('(async (assert) => {\n' + metered + '\n' + body + '\n})(assert)', {filename:'guest-api',lineOffset:first-1-head});
  await script.runInNewContext({app:{fetchApi}, assert, countCheck: () => { assertions++; }, results:{}, TextEncoder, TextDecoder, URLSearchParams},
      {timeout:5000,contextCodeGeneration:{strings:false,wasm:false}});
  if (!requests || !assertions || !writes) throw new Error('Incomplete guest evidence');
  send({done:true, requests, assertions, writes, fingerprint, schemaAssertion, first:first+1, last:stop});
} catch (e) {
  send({failed:true, requests, assertions, writes, last, status, location:e.stack?.match(/guest-api:\d+/)?.[0],
    problem:e.name, hint:String(e.message).split(/[{[]/)[0].slice(0,80)});
  process.exitCode = 1;
} finally {
  process.stdin.destroy();
}
