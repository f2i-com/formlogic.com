// This runs in the guest. Count only rendered type and painted marks.
// The host checks the frame against the browser viewport separately.
module.exports = function inspectLayout() {
  const logos = new Set(), serif = new Set(), clipped = new Set();
  const label = el => el.localName+(el.id ? '#'+el.id : '.'+String(el.className).split(' ')[0]);
  for (const el of document.querySelectorAll('body *:not(script,style,svg,svg *,option)')) {
    if (!el.checkVisibility({opacityProperty:true,visibilityProperty:true})) continue;
    const rect = el.getBoundingClientRect();
    if (!rect.width || !rect.height) continue;
    const s = getComputedStyle(el);
    if (el.matches('input,textarea,button,select') || [...el.childNodes].some(c=>c.nodeType===3 && c.textContent.trim())) {
      if (/(^|,\s*)(serif|ui-serif)(,|$)|times new roman|georgia|palatino|cambria|baskerville|garamond|didot|constantia|book antiqua/i.test(s.fontFamily))
        serif.add(label(el)+' '+s.fontFamily);
    }
    if (el.matches('h1,h2,h3,button,label,a') && el.scrollWidth>el.clientWidth+3 && s.display!=='inline'
      && !['auto','scroll'].includes(s.overflowX)) clipped.add(label(el));
    if (!document.documentElement.hasAttribute('data-fl-logo')) continue;
    for (const pseudo of ['', '::before', '::after']) {
      const css = pseudo ? getComputedStyle(el,pseudo) : s;
      if (css.backgroundImage.includes('data:image/png;base64,') && css.backgroundImage.includes(
        getComputedStyle(document.documentElement).getPropertyValue('--brand-logo').split('base64,')[1]?.split('"')[0]
      ) && css.display !== 'none' && css.visibility !== 'hidden' && css.opacity !== '0'
        && (!pseudo || (!['none','normal'].includes(css.content) && parseFloat(css.width)>0 && parseFloat(css.height)>0))) {
        logos.add(label(el)+pseudo);
      }
    }
  }
  return {width:innerWidth,overflow:Math.max(0,document.documentElement.scrollWidth-innerWidth),
    serif:[...serif].slice(0,6),logos:[...logos],clipped:[...clipped].slice(0,8)};
};
