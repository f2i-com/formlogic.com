import { api } from '../../lib/api';
import { bytesToBase64 } from '../../lib/nativeHosting';

export type Dish = { id: number; name: string; price_cents: number };
export const money = (cents: number) => '$' + (cents / 100).toFixed(2);

export async function kitchen(slug: string, ticket?: object) {
  const { data, error } = await api.runNativeContainerRequest(slug, {
    method: ticket ? 'POST' : 'GET', path: ticket ? '/api/orders' : '/api/menu', query: '',
    headers: ticket ? { 'content-type': 'application/json' } : {},
    bodyBase64: ticket ? bytesToBase64(new TextEncoder().encode(JSON.stringify(ticket))) : '',
  });
  if (!data?.result || error) throw new Error(error || 'Kitchen unavailable. Check Food Orders before retrying.');
  const { status, bodyBase64 } = data.result;
  const result = JSON.parse(new TextDecoder().decode(Uint8Array.from(atob(bodyBase64), c => c.charCodeAt(0))));
  if (status !== (ticket ? 201 : 200)) {
    throw new Error(typeof result?.error === 'string' ? result.error : 'Check the menu and kitchen before retrying.');
  }
  return result;
}

export async function getMenu(slug: string): Promise<Dish[]> {
  const { items } = await kitchen(slug);
  if (!Array.isArray(items)) throw new Error('Could not read the menu.');
  return items.filter(dish => dish && (dish.active === true || dish.active === 1 || dish.active === '1') &&
    (dish.is_demo === false || dish.is_demo === 0 || dish.is_demo === '0') &&
    Number.isSafeInteger(dish.id) && dish.id > 0 && typeof dish.name === 'string' && dish.name.trim() &&
    Number.isSafeInteger(dish.price_cents) && dish.price_cents > 0 && dish.price_cents <= 1000000);
}

const begin = '[Pickup menu]';
const end = '[/Pickup menu]';

export const hasCopiedMenu = (info: string) => info.includes(begin) || info.includes(end);

function menuBounds(info: string) {
  const start = info.indexOf(begin);
  const stop = info.indexOf(end);
  if ((start >= 0 || stop >= 0) && (start < 0 || stop < start ||
      start !== info.lastIndexOf(begin) || stop !== info.lastIndexOf(end))) {
    throw new Error('Check the pickup menu markers in Business information before replacing the menu.');
  }
  return { start, after: stop + end.length };
}

export function removeCopiedMenu(info: string) {
  const { start, after } = menuBounds(info);
  if (start < 0) return info;
  return [info.slice(0, start).trimEnd(), info.slice(after).trimStart()].filter(Boolean).join('\n\n');
}

export function menuInfo(info: string, menu: Dish[]) {
  if (!menu.length) throw new Error('Add available dishes to your live menu in Food Orders first.');
  const { start, after } = menuBounds(info);
  const block = [begin, 'Pickup prices in AUD', ...menu.map(d => d.name.replace(/[\r\n[\]]/g, ' ') + ' ' + money(d.price_cents)), end].join('\n');
  const next = start < 0 ? [info.trim(), block].filter(Boolean).join('\n\n') :
    info.slice(0, start) + block + info.slice(after);
  if (next.length > 4000) throw new Error('The menu and business details exceed 4000 characters. Enter a shorter selection in Business information.');
  return next;
}
