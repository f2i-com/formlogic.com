// The suggested colour schemes: three per industry, drawn from the trade's materials, and a few made for one app.
// Used by catalogue-palettes.mjs (the reviewed screen styles) and catalogue-designs.mjs (apps with their own design).
export const guides = {
  mining: 'Iron ore:833c2d:e8a54e|Safety yellow:f4c344:243944|Blue steel:244b6a:8cb2ce',
  construction: 'Blueprint:225781:d9c490|Sandstone:a05a36:ddd0b1|Workshop:374a40:f1af50',
  hospitality: 'Bistro:782b36:efc595|Pantry:2c533e:bdd187|Espresso:49322b:e29963',
  automotive: 'Race red:ae2a28:16293e|Midnight:19213c:87ccdc|Brushed steel:485b6c:e3ac41',
  'equipment-hire': 'Industrial:34485f:ffc255|Safety orange:c0401c:263849|National park:285a41:aacc84',
  trades: 'Workwear:24466b:ffc04b|Copper:9d4022:efb782|Spruce:0c685c:a2dbbc',
  freight: 'Waybill:284e79:efa249|Port:0c5f65:8ed5cd|Roadside:a93725:323645',
  property: 'Heritage:3c533e:e1ce98|Limestone:746049:d8c5a5|Glass tower:224868:86cbd3',
  travel: 'Lagoon:006473:ffd272|Sand dunes:a54b2a:efc084|Night flight:313b71:9bbbe8',
  retail: 'Boutique:7a335d:f2c7cd|Market:356044:e4bb49|Storefront:214768:98cac7',
  manufacturing: 'Precision:214a69:a8c6d4|Foundry:8c3924:e6a557|Assembly:285952:8ec7b2',
  agriculture: 'Harvest:85530e:f2cb70|Orchard:426023:d1dd77|Berry:87374f:ecaea5',
  environment: 'Canopy:215340:b7d584|River stone:145d78:9bd3dd|Red earth:954125:dcb184',
  'animal-care': 'Woodland:295944:acd7a9|Peach:934636:ffc99c|Blue sky:245f91:a1dcf1',
  health: 'Sea glass:096467:aae1d2|Scrubs:205b99:ace0ee|Quiet lilac:594776:c7bde7',
  'personal-care': 'Rose gold:853953:edbf9f|Porcelain:4b5260:eadfd1|Botanical:31594c:bcd9b5',
  education: 'Campus:3b4579:c4bde5|Chalkboard:225649:ecc36b|Terracotta:a04833:ecc3a1',
  sport: 'Match day:162f5c:f1c847|Finish line:b22637:243348|Club green:196048:bed856',
  community: 'Together:774380:f1c44c|Commons:28604f:b5d88e|Civic blue:224d8b:92ccf2',
  events: 'Spotlight:3f2a70:f5b15f|Festival:b03462:ffca8a|Marquee:265448:d9c583',
  creative: 'Gallery:2e3350:ec9162|Ink:333238:d4d2ca|Iris:563779:e0adf4',
  technology: 'Cobalt:174db6:7dd1ea|Terminal:153e39:63d39e|Ultraviolet:553098:c4a2f7',
  'professional-services': 'Executive:233e63:b7cbdf|Portfolio:4b353e:dea780|Evergreen:294f44:abc9b4',
  staffing: 'Welcome:31518d:aec5fa|People:744369:f1c8df|Office:165e5a:8edac7',
  'small-business': 'Harbour:18566d:9fdce2|Main street:923d30:f3c781|Highland:355541:c3d28e',
}
export const bespoke = {
  'dog-walking': 'Coastal walk:076582:8cdeec|Red collar:a53636:ffc768|Eucalyptus:3e5833:c7dc89',
  'food-orders': 'Pizzeria:a22a24:f6dc9c|Fresh produce:30592d:bada67|Late service:162b4e:f5ae46',
  'salon-beauty-studio-softn': 'Blush:913e64:f6cfce|Onyx:29232f:c49b65|Spa sage:345e4c:c5dacf',
  'fl-228': 'Oat and linen:886347:ead9bf|Olive and brass:4b5932:d3aa5c|Ink and clay:243d5a:d08b61',
  'fl-151': 'Barber pole:1b496a:bd3e35|Black and gold:242120:daa856|Leather:804329:dfc18e',
  'fl-003': 'Darkroom:242536:ec5b53|Daylight:375d86:b9d0e2|Sepia:70412d:dcba80',
  'fl-149': 'Piano:22252f:e0dcd6|Cello:6e3028:cc9653|Blue note:2c4683:83bfcb',
  'fl-018': 'Primer:344c61:d6cbc5|Coral:af4232:ffd6bc|Juniper:225553:98c6b0',
  'fl-106': 'Peony:af3565:f2c8db|Olive:425534:c5cd8c|Iris:664180:d2b3e7',
  'fl-086': 'Sapphire:184989:bbd8ee|Emerald:216345:c3d998|Ruby:8c1f3e:eab191',
}
export const mix = (a,b) => [0,2,4].map(i =>
  Math.round(parseInt(a.slice(i,i+2),16)*.84 + parseInt(b.slice(i,i+2),16)*.16).toString(16).padStart(2,'0')
).join('')
/** Three schemes for one app, leaning towards its own colours (six hex digits, without #). */
export function choices(industry, slug, primary, secondary) {
  const special = bespoke[slug] ?? bespoke[slug.slice(0, 6)]
  return (special ?? guides[industry]).split('|').map(row => {
    const [name, a, b] = row.split(':')
    return { name, primary: '#' + (special ? a : mix(a, primary)), secondary: '#' + (special ? b : mix(b, secondary)) }
  })
}
