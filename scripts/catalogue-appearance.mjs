// Usage: node scripts/catalogue-appearance.mjs path/to/reviewed/staged [--check]
// Rebuild only from the qualified packs. See docs/connections/guest-text.md.
import { createHash } from 'node:crypto'
import { readFileSync, readdirSync, writeFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import { join } from 'node:path'
import { fileURLToPath } from 'node:url'

const ui = createRequire(new URL('../formlogic/ui/package.json', import.meta.url))
const { unzipSync } = ui('fflate')
const { createElement } = ui('react')
const { renderToStaticMarkup } = ui('react-dom/server')
const icons = ui('lucide-react')
const resources = fileURLToPath(new URL('../formlogic/backend/resources/', import.meta.url))
const bundled = join(resources, 'softn-packs')
const output = join(resources, 'catalogue-appearance.json')
const inventory = JSON.parse(readFileSync(join(resources, 'catalogue-search.json'), 'utf8'))

// Ten apps per industry, in FL number order. Dark accents support white labels.
const themes = [
  '006c72 Wrench PartyPopper Camera Drama Truck Bath Construction Blocks Warehouse Guitar',
  '1d6651 Waves Sprout Zap Bug SprayCan Fan KeyRound PaintRoller Sun Fence',
  '965018 HardHat DraftingCompass Handshake CalendarDays Hammer Ruler House ClipboardCheck MapPinned Receipt',
  '235e96 PackageOpen Trash2 Bike Sofa Truck Warehouse Boxes Container Newspaper FileWarning',
  '275587 CarFront Disc Gauge Hammer Car Caravan Anchor Ship Gavel Bike',
  '664899 Warehouse Building2 Home KeyRound Laptop DoorOpen FileSignature House ParkingSquare LampDesk',
  '036b74 Caravan BedDouble Mountain MapPinned Shirt Sailboat TentTree Luggage MapPin Briefcase',
  'a13f27 Croissant Cake Coffee Salad Beef Store Apple Utensils Truck CupSoda',
  '913866 Scissors Shirt Flower2 Store Bike Gem BookOpen Frame Heart ShoppingBag',
  '48577b Factory ListTree Hammer Boxes PackageCheck Tags Cog PackageSearch Tags Drill',
  '366637 Sprout Apple Tractor Wrench Hexagon Flower2 Egg Grape Droplets Scissors',
  '865019 HardHat Scale Cog Pickaxe Mountain Truck Wrench Tent Calculator Power',
  '206a52 Recycle Scale Blocks Leaf FlaskConical Trees Sun Gauge Sprout Plug',
  '835022 PawPrint Scissors Medal HeartHandshake Droplets House Truck Dog Fish Trophy',
  '0b697c ClipboardList Accessibility Smile Bus HeartPulse Languages Glasses HandHeart DoorOpen LockKeyhole',
  '98375a Scissors Palette Sparkles PenTool ShoppingBag Shirt Gift Armchair Tags Ruler',
  '414ea3 Drama Car Music GraduationCap Bus BookOpen Hammer Shirt Clock Library',
  '00685c Trophy Users Flag Waves Award Timer Mountain Medal Fish Volleyball',
  '6f448b Users CalendarHeart ShoppingBasket HandHeart MessagesSquare Flower2 Gift Building2 Heart Radio',
  '953e66 Heart Tent Music Theater CalendarRange PartyPopper Camera PanelsTopLeft Film Key',
  '6d43ad Printer Camera Clapperboard Mic Palette Image MicVocal BookOpen Newspaper AudioLines',
  '2759ae Headset Globe PanelsTopLeft KeyRound Monitor Rocket Database Wrench Projector Inbox',
  '355481 Calculator Scale Languages Milestone ShieldCheck NotebookPen Handshake Armchair FileCheck GraduationCap',
  '106568 CalendarClock Users Shirt Clock Laptop LogOut BadgeCheck Lightbulb Car CalendarDays',
  '355a96 Files Receipt Boxes PackageCheck CalendarClock RefreshCw ShieldCheck ClipboardCheck ListChecks ChartNoAxesCombined',
].map(row => row.split(' '))
// Rendering was checked in the guest host. Many bespoke apps also ship the
// shared variables, so detect the actual shell by its reviewed template ID.
const standardShell = new Set([
  3, 4, 5, 8, 9, 10, 11, 12, 13, 16, 17, 18, 19, 20, 21, 22, 25, 26, 27, 28,
  29, 30, 33, 34, 36, 38, 46, 50, 54, 58, 66, 67, 75, 82, 86, 87, 94, 95, 102,
  106, 109, 115, 119, 122, 123, 124, 128, 129, 130, 131, 132, 134, 136, 138,
  141, 144, 149, 160, 165, 166, 175, 176, 178, 181, 186, 189, 193, 201, 202,
  204, 209, 210, 212, 218, 228, 235,
])
// These templates currently use their numeric catalogue ID as an app icon.
const numberMarks = new Set([
  1, 2, 7, 15, 23, 31, 35, 41, 43, 49, 52, 55, 57, 62, 63, 71, 73, 81,
  142, 169, 174, 185, 194, 199, 200, 205, 213, 220, 225, 226, 229, 230, 233, 234, 237,
])
const entries = {}
function register(directory, family, n = 0) {
  const names = readdirSync(directory).filter(file => file.endsWith('.softn'))
  if (names.length !== 1) throw Error(directory)
  const slug = names[0].slice(0, -6)
  if (!inventory[slug] || entries[slug] || (n && Number(slug.slice(3, 6)) !== n)) throw Error(slug)
  const files = unzipSync(readFileSync(join(directory, names[0])), {
    filter: ({ name }) => ['index.html', 'app.css', 'kit/base.css'].includes(name),
  })
  const css = Buffer.from(files[family === 'bundled' ? 'kit/base.css' : 'app.css']).toString()
  const html = Buffer.from(files['index.html']).toString()
  const sha256 = createHash('sha256').update((html + '\0' + css).replaceAll('\r\n', '\n')).digest('hex')
  const entry = { family, sha256 }
  if (n) {
    const [accent, ...names] = themes[Math.floor((n - 1) / 10)]
    const icon = names[(n - 1) % 10]
    if (!icons[icon] || names.length !== 10) throw Error('Unknown icon ' + icon)
    if (standardShell.has(n)) entry.family = 'standard'
    entry.accent = '#' + accent
    if (entry.family === 'standard' || numberMarks.has(n)) {
      const svg = renderToStaticMarkup(createElement(icons[icon], { color: '#fff', strokeWidth: 1.8 }))
      entry.glyph = encodeURIComponent(svg)
    }
  }
  entries[slug] = entry
}
for (const dir of readdirSync(bundled)) register(join(bundled, dir), 'bundled')
for (const name of ['FoodOrders', 'DogWalking']) {
  register(join(process.argv[2], name, 'pack'), name === 'FoodOrders' ? 'food' : 'walking')
}
for (let n = 1; n <= 250; ++n) {
  register(join(process.argv[2], 'FL-' + String(n).padStart(3, '0'), 'pack'), 'custom', n)
}
const lines = Object.keys(inventory).sort().map(slug => {
  if (!entries[slug]) throw Error(slug)
  return '  ' + JSON.stringify(slug) + ': ' + JSON.stringify(entries[slug])
})
const content = '{\n' + lines.join(',\n') + '\n}\n'
if (process.argv.includes('--check')) {
  if (readFileSync(output, 'utf8').replaceAll('\r\n', '\n') !== content) throw Error('Catalogue appearance out of date')
} else writeFileSync(output, content)
console.log(lines.length + ' appearance fingerprints verified')
