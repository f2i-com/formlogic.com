// Each app takes its starting colours from its own stylesheet. Give it three
// alternatives drawn from the trade's materials, adjusted for that app's inks.
import { readFileSync, writeFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { join } from 'node:path'
import { choices } from './catalogue-palette-recipes.mjs'

const dir = fileURLToPath(new URL('../formlogic/backend/resources/', import.meta.url))
const read = file => readFileSync(join(dir, file), 'utf8')
const industries = JSON.parse(read('catalogue-industries.json'))
const index = JSON.parse(read('catalogue-appearance.json'))
const result = {}
for (const [key, industry] of Object.entries(industries)) {
  for (const slug of industry.listings) {
    const css = read('catalogue-styles/' + slug + '.css')
    const primary = (css.match(/--(?:ink-accent|desk-ink|catalogue-accent):\s*#([\da-f]{6})/i)?.[1]
      ?? (slug === 'food-orders' ? '12483d' : slug === 'dog-walking' ? '16503d' : slug === 'event-management-softn' ? '58219e' : null))
    if (!primary) throw Error('Missing design colour for ' + slug)
    const secondary = css.match(/--desk-detail:\s*#([\da-f]{6})/i)?.[1]
      ?? [...css.matchAll(/#([a-f\d]{6})\b/ig)].map(m=>m[1]).find(c=>!['ffffff','000000',primary].includes(c))
      ?? 'cfb582'
    result[slug] = {primary:'#'+primary, secondary:'#'+secondary, choices:choices(key, slug, primary, secondary)}
  }
}
const lines = Object.keys(index).sort().map(slug => {
  if (!result[slug]) throw Error(slug)
  return '  ' + JSON.stringify(slug) + ': ' + JSON.stringify(result[slug])
})
const content = '{\n'+lines.join(',\n')+'\n}\n'
if (process.argv.includes('--check')) {
  if (read('catalogue-palettes.json').replaceAll('\r\n','\n') !== content) throw Error('Rebuild catalogue palettes')
} else writeFileSync(join(dir,'catalogue-palettes.json'), content)
console.log(lines.length + ' app palettes verified')
