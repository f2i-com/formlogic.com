import type { Choice, Description, Field, FormInfo, History, Preview } from './client';
import { matchesRoute } from './guidance';

export interface Draft { [key: string]: string | boolean | (string | Draft)[] | undefined }

const text = (value: unknown): value is string => typeof value === 'string' && value.trim().length > 0;
const strings = (value: unknown): value is string[] => Array.isArray(value) && value.every(text);
const choices = (values: Choice[]) => Array.isArray(values) && values.every(c => c && text(c.id) && text(c.label)) &&
  new Set(values.map(item => item.id)).size === values.length;

export function validHistory(item: History) {
  return !!item && text(item.label) && text(item.id) && text(item.status) && Number.isSafeInteger(item.expires) &&
    typeof item.canSend === 'boolean' && typeof item.canRevoke === 'boolean' &&
    (item.link == null || typeof item.link === 'string');
}

export function validDescription(info: Description, route: string) {
  return !!info && matchesRoute(info, route) && text(info.purpose) && text(info.sourceApp) &&
    text(info.destinationApp) && text(info.site) && strings(info.fields) && choices(info.sources) &&
    choices(info.targets) && choices(info.reviewers) && Array.isArray(info.history) && info.history.every(validHistory);
}

function validFields(fields: Field[], listAllowed: boolean): boolean {
  return Array.isArray(fields) && fields.length <= 128 && fields.every(field => {
    if (!field || typeof field.key !== 'string' || !/^[a-zA-Z][a-zA-Z0-9_]*$/.test(field.key) ||
        Object.hasOwn(Object.prototype, field.key) || !text(field.label) ||
        (field.help != null && typeof field.help !== 'string')) return false;
    if (field.type === 'list') return listAllowed && (!field.children || validFields(field.children, false)) &&
      (!field.options || choices(field.options)) && (field.min ?? 1) >= 0 && (field.min ?? 1) <= 64;
    if (field.type === 'select') return choices(field.options ?? []);
    return ['text', 'integer', 'instant', 'date', 'check'].includes(field.type);
  }) && new Set(fields.map(field => field.key)).size === fields.length;
}

export function validForm(form: FormInfo) {
  return !!form && text(form.revision) && strings(form.summary) && validFields(form.fields, true);
}

export function validPreview(data: Preview, info: Description) {
  if (!data || !text(data.confirm) || !strings(data.summary) || !data.fields || typeof data.fields !== 'object') return false;
  const keys = Object.keys(data.fields);
  if (info.kind !== 'authority' && (!keys.length || keys.length !== info.fields.length ||
      !keys.every(key => info.fields.includes(key)))) return false;
  return keys.every(key => text(data.fields[key]) || Number.isSafeInteger(data.fields[key]));
}

export function day(value: string) {
  return /^\d{4}-\d\d-\d\d$/.test(value) && Number.isFinite(Date.parse(value)) &&
    new Date(value).toISOString().slice(0, 10) === value;
}

export function validReference(value: string, authority: boolean) {
  return authority ? /^[A-Za-z0-9][A-Za-z0-9_./-]{0,63}$/.test(value) : /^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/.test(value);
}

// datetime-local provides a wall clock. The label is explicitly UTC, independent of the device zone.
function encode(field: Field, raw: Draft[string]): unknown {
  const bad = () => { throw new Error('Check ' + field.label + ' before continuing.'); };
  if (field.type === 'check') {
    if (raw !== true) bad();
    return true;
  }
  if (field.type === 'list') {
    if (!Array.isArray(raw) || raw.length < (field.min ?? 1) || raw.length > (field.max ?? 64)) return bad();
    if (field.children?.length) {
      return raw.map(row => typeof row === 'string' ? bad() : answers(field.children!, row));
    }
    const items = raw.map(item => {
      if (!text(item)) return bad();
      const value = item.trim();
      if (field.options && !field.options.some(option => option.id === value)) bad();
      return value;
    });
    if (new Set(items).size !== items.length) bad();
    return items.sort();
  }
  if (!text(raw)) return bad();
  const value = raw.trim();
  if (field.type === 'select') {
    if (!field.options?.some(item => item.id === value)) bad();
    return value;
  }
  if (field.type === 'integer') {
    const number = Number(value);
    if (!/^-?\d+$/.test(value) || !Number.isSafeInteger(number) ||
        number < (field.min ?? -2147483648) || number > (field.max ?? 2147483647)) bad();
    return number;
  }
  if (field.type === 'date' && !day(value)) bad();
  if (field.type === 'instant') {
    if (!day(value.slice(0, 10)) || !/^\d{4}-\d\d-\d\dT(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/.test(value)) bad();
    return value + (value.length === 16 ? ':00Z' : 'Z');
  }
  if (field.key === 'route_ref' && !/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/.test(value)) bad();
  if (field.key === 'plot_code' && !/^[A-Z0-9][A-Z0-9_-]{0,31}$/.test(value)) bad();
  return value;
}

export function answers(fields: Field[], draft: Draft): Record<string, unknown> {
  return Object.fromEntries(fields.map(field => [field.key, encode(field, draft[field.key])]));
}

export function formatTime(seconds: number) {
  return new Date(seconds * 1000).toLocaleString(undefined, {
    dateStyle: 'medium', timeStyle: 'short',
  });
}
