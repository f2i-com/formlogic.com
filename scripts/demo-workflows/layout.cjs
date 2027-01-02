// This runs in the guest. Count only rendered type and painted marks.
// The host checks the frame against the browser viewport separately.
module.exports = function inspectLayout() {
  const logos = new Set(), serif = new Set(), clipped = new Set();
  const label = el => el.localName+(el.id ? '#'+el.id : '.'+String(el.getAttribute('class') ?? '').split(' ')[0]);
  for (const el of document.querySelectorAll('body *:not(script,style,svg:not(.app-mark),svg *,option)')) {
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
  const overflow = Math.max(0,document.documentElement.scrollWidth-innerWidth);
  // Name what sticks out, leaving out what a parent cuts off or scrolls.
  const beyond = overflow<2 ? undefined : [...document.querySelectorAll('body *')].filter(el => {
    if (el.getBoundingClientRect().right<=innerWidth+1) return false;
    for (let p = el.parentElement; p && p!==document.body; p = p.parentElement) if (getComputedStyle(p).overflowX!=='visible') return false;
    return true;
  }).map(label).slice(0,6);
  return {width:innerWidth,overflow,
    serif:[...serif].slice(0,6),logos:[...logos],clipped:[...clipped].slice(0,8),...(beyond && {beyond})};
};
