// Only the finished PNG is passed back to the app. Never mount an uploaded SVG as live markup.
const SIDE = 128;
const SVG = 'http://www.w3.org/2000/svg';
const MAX_BYTES = 8 * 1024 * 1024;
const MAX_VECTOR_BYTES = 512 * 1024;
const SIMPLE_SVG = 'Choose a simple SVG with shapes and text only, or export your logo as a PNG.';
const BAD_IMAGE = 'This image could not be read. Try a PNG, JPEG, WebP or simple SVG.';

export function isLogoPng(value: string | undefined): value is string {
  return !!value && value.length <= 100_000 && /^data:image\/png;base64,iVBORw0KGgo[A-Za-z0-9+/]+=*$/.test(value);
}

export function logoFit(width: number, height: number) {
  if (!Number.isFinite(width) || !Number.isFinite(height) || width <= 0 || height <= 0) {
    throw new Error(BAD_IMAGE);
  }
  const scale = SIDE / Math.max(width, height);
  const w = Math.max(1, Math.round(width * scale));
  const h = Math.max(1, Math.round(height * scale));
  return { x: Math.floor((SIDE - w) / 2), y: Math.floor((SIDE - h) / 2), w, h };
}

export function logoColors(input: string) {
  const accent = /^#[\da-f]{6}$/i.test(input) ? input : '#315aab';
  const [r, g, b] = [1, 3, 5].map((i) => {
    const x = parseInt(accent.slice(i, i + 2), 16) / 255;
    return x <= .04045 ? x / 12.92 : ((x + .055) / 1.055) ** 2.4;
  });
  return { accent, ink: .2126 * r + .7152 * g + .0722 * b > .38 ? '#101827' : '#ffffff' };
}

const shapes = new Set(['g', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'tspan', 'title', 'desc',
  'defs', 'linearGradient', 'radialGradient', 'stop']);
const dimensions = new Set(['x', 'y', 'dx', 'dy', 'x1', 'x2', 'y1', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'fx', 'fy', 'fr', 'offset', 'stop-opacity', 'width', 'height', 'points',
  'stroke-width', 'stroke-dasharray', 'stroke-dashoffset', 'stroke-miterlimit', 'opacity', 'stroke-opacity', 'fill-opacity', 'font-size']);
const keywords = new Set(['stroke-linecap', 'stroke-linejoin', 'fill-rule', 'clip-rule', 'vector-effect', 'text-anchor', 'font-weight']);
const lengths = /^[-+\d.eE,\s%]+(?:px)?$/;
const color = /^(?:#[\da-f]{3,8}|[a-z]+|(?:rgba?|hsla?)\([\d\s.,%+\-/]+\))$/i;

function allowed(name: string, value: string) {
  if (dimensions.has(name)) return lengths.test(value) || (name === 'stroke-dasharray' && value === 'none');
  if (keywords.has(name)) return /^[\w-]+$/.test(value);
  if (['fill', 'stroke', 'color', 'stop-color'].includes(name)) return color.test(value);
  if (name === 'd') return /^[mMlLhHvVcCsSqQtTaAzZ\d.eE+\-,\s]+$/.test(value);
  if (name === 'gradientUnits') return value === 'userSpaceOnUse' || value === 'objectBoundingBox';
  if (name === 'transform' || name === 'gradientTransform') return /^(?:(?:matrix|translate|scale|rotate|skew[XY])\([+\-.\deE\s,]+\)[,\s]*)+$/.test(value);
  return false;
}

// Reject DTDs and processing instructions before parsing. Build a fresh detached XML
// document from allowlisted geometry, paint and text. No source nodes are adopted.
export function simpleSvg(source: string) {
  const xml = source.trim().replace(/^<\?xml\s+[^?]*\?>/i, '');
  if (xml.length > MAX_VECTOR_BYTES || /<!\s*(?:doctype|entity)|<\?/i.test(xml)) throw new Error(SIMPLE_SVG);
  const input = new DOMParser().parseFromString(xml, 'image/svg+xml');
  const root = input.documentElement;
  if (root.localName !== 'svg' || input.querySelector('parsererror')) throw new Error(SIMPLE_SVG);
  const doc = document.implementation.createDocument(SVG, 'svg');
  const target = doc.documentElement;
  // Re-key local gradient definitions in the new document. No href, imported style or
  // source URL is carried over. Only an exact local paint can refer to a known gradient.
  const gradients = new Map<string, string>();
  for (const node of root.querySelectorAll('linearGradient[id], radialGradient[id]')) {
    const id = node.id;
    if (!/^[a-z0-9_.-]+$/i.test(id) || gradients.has(id)) throw new Error(SIMPLE_SVG);
    gradients.set(id, 'p' + gradients.size);
  }
  function paint(into: Element, name: string, value: string) {
    const local = /^url\(\s*#([\w.-]+)\s*\)$/.exec(value);
    const gradient = local && gradients.get(local[1]);
    if (gradient && (name === 'fill' || name === 'stroke')) {
      into.setAttribute(name, 'url(#' + gradient + ')');
      return;
    }
    if (!allowed(name, value)) throw new Error(SIMPLE_SVG);
    into.setAttribute(name, value);
  }
  let count = 0;
  function copy(from: Element, into: Element, depth: number) {
    if (++count > 3000 || depth > 32 || from.prefix || (from.namespaceURI && from.namespaceURI !== SVG)) {
      throw new Error(SIMPLE_SVG);
    }
    if (['linearGradient', 'radialGradient'].includes(from.localName) && gradients.has(from.id)) {
      into.id = gradients.get(from.id)!;
    }
    for (const attr of from.attributes) {
      const name = attr.name;
      const value = attr.value.trim();
      if (name === 'xmlns' || name === 'xmlns:xlink' || name.startsWith('aria-') ||
        ['id', 'class', 'role', 'focusable', 'version'].includes(name)) continue;
      if (from === root && ['width', 'height', 'viewBox', 'preserveAspectRatio'].includes(name)) continue;
      if (name === 'style') {
        for (const declaration of value.split(';')) {
          if (!declaration.trim()) continue;
          const rule = /^\s*([a-z-]+)\s*:\s*(.+?)\s*$/.exec(declaration);
          if (!rule) throw new Error(SIMPLE_SVG);
          paint(into, rule[1], rule[2]);
        }
      } else {
        paint(into, name, value);
      }
    }
    for (const node of from.childNodes) {
      if (node.nodeType === Node.TEXT_NODE) {
        if (['text', 'tspan'].includes(from.localName)) into.append(doc.createTextNode(node.textContent || ''));
      } else if (node.nodeType !== Node.COMMENT_NODE) {
        if (!(node instanceof Element) || !shapes.has(node.localName)) throw new Error(SIMPLE_SVG);
        const child = doc.createElementNS(SVG, node.localName);
        copy(node, child, depth + 1);
        into.append(child);
      }
    }
  }
  copy(root, target, 0);
  const size = (attr: string) => {
    const value = root.getAttribute(attr)?.trim() || '';
    return /^[\d.]+(?:px)?$/.test(value) ? parseFloat(value) : 0;
  };
  const box = root.getAttribute('viewBox')?.trim().split(/[\s,]+/).map(Number) ?? [0, 0, size('width'), size('height')];
  if (box.length !== 4 || box.some(v => !Number.isFinite(v)) || box[2] <= 0 || box[3] <= 0) throw new Error(SIMPLE_SVG);
  target.setAttribute('viewBox', box.join(' '));
  target.setAttribute('width', String(SIDE));
  target.setAttribute('height', String(SIDE));
  target.setAttribute('preserveAspectRatio', 'xMidYMid meet');
  return new XMLSerializer().serializeToString(doc);
}

function canvasPng(source: CanvasImageSource, width: number, height: number, accent?: string): string {
  if (width > 8192 || height > 8192 || width * height > 25_000_000) {
    throw new Error('Choose an image up to 25 megapixels and 8,192 pixels per side.');
  }
  const canvas = document.createElement('canvas');
  canvas.width = canvas.height = SIDE;
  const ctx = canvas.getContext('2d');
  if (!ctx) throw new Error('Your browser could not create a logo preview.');
  ctx.imageSmoothingEnabled = true;
  ctx.imageSmoothingQuality = 'high';
  if (accent) {
    ctx.fillStyle = accent;
    ctx.beginPath();
    ctx.roundRect(0, 0, SIDE, SIDE, 30);
    ctx.fill();
    const light = ctx.createLinearGradient(0, 0, SIDE, SIDE);
    light.addColorStop(0, 'rgba(255,255,255,.12)');
    light.addColorStop(1, 'rgba(0,0,0,.07)');
    ctx.fillStyle = light;
    ctx.fill();
    ctx.drawImage(source, 28, 28, 72, 72);
  } else {
    const { x, y, w, h } = logoFit(width, height);
    ctx.drawImage(source, x, y, w, h);
    if (!ctx.getImageData(0, 0, SIDE, SIDE).data.some((value, i) => i % 4 === 3 && value > 0)) {
      throw new Error('This image is completely transparent. Choose an image with visible artwork.');
    }
  }
  const png = canvas.toDataURL('image/png');
  if (!isLogoPng(png)) throw new Error('This logo could not be saved at 128 × 128 pixels. Try a simpler image.');
  return png;
}

async function svgPng(xml: string, accent?: string) {
  const url = URL.createObjectURL(new Blob([simpleSvg(xml)], { type: 'image/svg+xml' }));
  try {
    const image = new Image();
    image.src = url;
    await image.decode().catch(() => { throw new Error(SIMPLE_SVG); });
    return canvasPng(image, SIDE, SIDE, accent);
  } finally {
    URL.revokeObjectURL(url);
  }
}

export async function iconLogo(svg: SVGSVGElement, input: string) {
  const { accent, ink } = logoColors(input);
  const clone = svg.cloneNode(true) as SVGSVGElement;
  clone.setAttribute('stroke', ink);
  return svgPng(new XMLSerializer().serializeToString(clone), accent);
}

export async function fileLogo(file: File) {
  if (!file.size) throw new Error(BAD_IMAGE);
  if (file.size > MAX_BYTES) throw new Error('Choose a file smaller than 8 MB.');
  if (/\.svg$/i.test(file.name) || file.type === 'image/svg+xml') {
    if (file.size > MAX_VECTOR_BYTES) throw new Error('Choose an SVG smaller than 512 KB or export a PNG.');
    return svgPng(await file.text());
  }
  if (file.type && !file.type.startsWith('image/')) throw new Error(BAD_IMAGE);
  // Ignore the supplied MIME type. The browser's bitmap decoder sniffs binary image
  // formats, and cannot treat this untyped blob as an SVG document.
  const bitmap = await createImageBitmap(file.slice()).catch(() => { throw new Error(BAD_IMAGE); });
  try {
    return canvasPng(bitmap, bitmap.width, bitmap.height);
  } finally {
    bitmap.close();
  }
}
