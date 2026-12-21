// Checked in CI without a server or a checkout of external apps.
import { readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { resolve } from 'node:path';
import assert from 'node:assert/strict';

const root = fileURLToPath(new URL('..', import.meta.url));
const text = file => readFileSync(resolve(root, file), 'utf8').replaceAll('\r\n', '\n');
const json = file => JSON.parse(text(file));
function inventory(name) {
  const dir = 'formlogic/backend/resources/' + name;
  const packs = readdirSync(resolve(root, dir), { withFileTypes: true }).filter(d => d.isDirectory()).map(d => {
    const meta = json(dir + '/' + d.name + '/pack.json');
    assert.equal(meta.id, d.name);
    return json(dir + '/' + d.name + '/install.json');
  });
  return { projects: packs.length, apps: packs.reduce((sum, row) => sum + row.apps.length, 0) };
}

function generated(file, value) {
  if (process.argv.includes('--write')) writeFileSync(resolve(root, file), value);
  else assert(text(file) === value, file + ' is stale. Run node scripts/catalogue-inventory.mjs --write');
}

const forms = inventory('packs');
const native = inventory('softn-packs');
const readme = text('README.md');
const section = /<!-- catalogue:start -->[\s\S]*?<!-- catalogue:end -->/;
assert(section.test(readme));
const body = 'The repository includes **' + native.projects + ' SoftN app packs** and **' + forms.projects + ' form pack projects**. The form projects define **' + forms.apps + ' apps** across their portals. Some of these describe the same business workflow as a SoftN app. These counts exclude site-published projects, database listings and demo sessions.';
generated('README.md', readme.replace(section, '<!-- catalogue:start -->\n' + body + '\n<!-- catalogue:end -->'));

const source = text('formlogic/ui/src/data/turnkeyReceptionists.json');
const profiles = JSON.parse(source);
assert.equal(new Set(Object.keys(profiles).map(s => s.slice(0, 6))).size, Object.keys(profiles).length, 'duplicate profile code');
assert.equal((source.match(/"fl-\d{3}-[^"]+"\s*:/g) ?? []).length, Object.keys(profiles).length, 'duplicate or unexpected profile slug');
const modes = { 'dog-walking': 'booking', 'food-orders': 'order' };
for (const [slug, profile] of Object.entries(profiles)) {
  assert(['booking', 'order', 'support', 'enquiry'].includes(profile.mode));
  modes[slug] = profile.mode;
}
generated('formlogic/backend/resources/catalogue-profiles.json', JSON.stringify(modes, null, 2) + '\n');
console.log({ native, forms, profiles: Object.keys(modes).length });
