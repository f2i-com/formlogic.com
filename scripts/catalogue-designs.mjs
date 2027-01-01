// Usage: node scripts/catalogue-designs.mjs path/to/catalogue/apps [--check]
// Lists the apps, in that folder and among the ones that come with FormLogic (resources/softn-packs), that bring their own design and take the business's colours and logo: their style sheet defines the seven
// --brand-* colours and their header has an .app-mark. Writes formlogic/backend/resources/catalogue-designs.json with the
// fingerprint FormLogic recognises them by, their own two colours and three suggestions. See docs/catalogue-presentation.md.
import { createHash } from 'node:crypto'
import { existsSync, readFileSync, readdirSync, writeFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import { join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { choices } from './catalogue-palette-recipes.mjs'

const { unzipSync } = createRequire(new URL('../formlogic/ui/package.json', import.meta.url))('fflate')
const resources = fileURLToPath(new URL('../formlogic/backend/resources/', import.meta.url))
const read = file => JSON.parse(readFileSync(join(resources, file), 'utf8'))
const output = join(resources, 'catalogue-designs.json')
const industryOf = {}
for (const [key, industry] of Object.entries(read('catalogue-industries.json'))) for (const slug of industry.listings) industryOf[slug] = key
for (const [key, listings] of Object.entries(read('catalogue-additions.json'))) for (const slug of Object.keys(listings)) industryOf[slug] ??= key
const names = ['primary', 'secondary', 'ink', 'on', 'on-secondary', 'soft', 'paper']

const root = process.argv[2]
if (!root || !existsSync(root)) throw Error('Name the folder that holds the catalogue apps')
const designs = {}
const bundled = join(resources, 'softn-packs')
const packs = [...readdirSync(root).sort().map(folder => join(root, folder, 'pack')), ...readdirSync(bundled).sort().map(folder => join(bundled, folder))]
for (const pack of packs) {
  const archive = existsSync(pack) && readdirSync(pack).find(file => file.endsWith('.softn'))
  if (!archive) continue
  const slug = archive.slice(0, -6)
  const files = unzipSync(readFileSync(join(pack, archive)), { filter: ({ name }) => ['index.html', 'app.css', 'app.js', 'styles.css'].includes(name) })
  if (!files['index.html'] || !files['app.css'] || !files['app.js'] || !files['styles.css']) continue
  const text = name => Buffer.from(files[name]).toString()
  const source = text('styles.css')
  const colour = Object.fromEntries(names.map(name => [name, source.match(new RegExp(`--brand-${name}:\\s*#([0-9a-f]{6})\\b`, 'i'))?.[1].toLowerCase()]))
  const missing = names.filter(name => !colour[name])
  if (missing.length === names.length) continue // not one of these
  if (missing.length) throw Error(`${slug}: --brand-${missing.join(', --brand-')} must be set in styles.css as six hex digits`)
  if (!text('app.js').includes('app-mark')) throw Error(`${slug}: nothing in the header has the class app-mark, so a logo has no place`)
  if (!industryOf[slug]) throw Error(`${slug}: not in the industry directory`)
  designs[slug] = {
    sha256: createHash('sha256').update((text('index.html') + '\0' + text('app.css')).replaceAll('\r\n', '\n')).digest('hex'),
    primary: '#' + colour.primary, secondary: '#' + colour.secondary,
    choices: choices(industryOf[slug], slug, colour.primary, colour.secondary),
  }
}
const lines = Object.keys(designs).sort().map(slug => '  ' + JSON.stringify(slug) + ': ' + JSON.stringify(designs[slug]))
const content = lines.length ? '{\n' + lines.join(',\n') + '\n}\n' : '{}\n'
if (process.argv.includes('--check')) {
  if (!existsSync(output) || readFileSync(output, 'utf8').replaceAll('\r\n', '\n') !== content) throw Error('Rebuild the list of apps with their own design')
} else writeFileSync(output, content)
console.log(lines.length + ' apps with their own design')
