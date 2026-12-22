import { clsx, type ClassValue } from 'clsx';
import { twMerge } from 'tailwind-merge';

export function cn(...inputs: ClassValue[]) {
  return twMerge(clsx(inputs));
}

/** 3,145,728 → "3.0 MB": a size on disk, to one decimal above a kilobyte. */
export function formatBytes(bytes: number): string {
  if (!Number.isFinite(bytes) || bytes < 0) return '';
  if (bytes < 1024) return `${bytes} B`;
  const units = ['KB', 'MB', 'GB', 'TB'];
  let value = bytes / 1024, unit = 0;
  while (value >= 1024 && unit < units.length - 1) { value /= 1024; unit++; }
  return `${value >= 100 ? Math.round(value) : value.toFixed(1)} ${units[unit]}`;
}

/**
 * Copy text to the clipboard. The async Clipboard API only works in secure contexts (HTTPS/localhost),
 * so fall back to a hidden-textarea + execCommand for plain-HTTP deployments. Returns true on success.
 */
export async function copyToClipboard(text: string): Promise<boolean> {
  try {
    if (navigator.clipboard && window.isSecureContext) {
      await navigator.clipboard.writeText(text);
      return true;
    }
  } catch { /* fall through to the legacy path */ }
  try {
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.style.position = 'fixed';
    ta.style.opacity = '0';
    document.body.appendChild(ta);
    ta.focus();
    ta.select();
    const ok = document.execCommand('copy');
    document.body.removeChild(ta);
    return ok;
  } catch {
    return false;
  }
}

export function generateId(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }
  // Fallback for older browsers
  return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
    const r = (Math.random() * 16) | 0;
    const v = c === 'x' ? r : (r & 0x3) | 0x8;
    return v.toString(16);
  });
}

/**
 * Parse a timestamp coming from the API. The backend stores/returns UTC as a
 * space-separated, offset-less string ("YYYY-MM-DD HH:MM:SS", some with a fraction); the JS Date parser
 * interprets that form in the BROWSER's local zone, which shifts every displayed
 * time by the viewer's UTC offset (e.g. ~10h in AU). Normalize it to an explicit
 * UTC instant. Strings already carrying a T + Z/offset (ISO-8601) pass through,
 * and Date instances are returned as-is.
 */
export function parseServerDate(date: string | Date): Date {
  if (date instanceof Date) return date;
  const isOffsetlessSql = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d+)?$/.test(date);
  return new Date(isOffsetlessSql ? date.replace(' ', 'T') + 'Z' : date);
}

export function formatDate(date: string | Date): string {
  const d = parseServerDate(date);
  if (isNaN(d.getTime())) return 'Unknown';
  return d.toLocaleDateString(undefined, {
    year: 'numeric',
    month: 'short',
    day: 'numeric',
  });
}

export function formatRelativeTime(date: string | Date): string {
  const d = parseServerDate(date);
  if (isNaN(d.getTime())) return 'Unknown';
  const now = new Date();
  const diffMs = now.getTime() - d.getTime();
  if (diffMs < 0) return 'just now';
  const diffSec = Math.floor(diffMs / 1000);
  const diffMin = Math.floor(diffSec / 60);
  const diffHour = Math.floor(diffMin / 60);
  const diffDay = Math.floor(diffHour / 24);

  if (diffSec < 60) return 'just now';
  if (diffMin < 60) return `${diffMin}m ago`;
  if (diffHour < 24) return `${diffHour}h ago`;
  if (diffDay < 7) return `${diffDay}d ago`;
  return formatDate(d);
}

/** Relative time for a FUTURE date, e.g. "in 45m" / "in 12h" (or "expired" if it's already past). */
export function formatTimeUntil(date: string | Date): string {
  const d = parseServerDate(date);
  if (isNaN(d.getTime())) return 'unknown';
  const diffMs = d.getTime() - Date.now();
  if (diffMs <= 0) return 'expired';
  const min = Math.floor(diffMs / 60000);
  if (min < 1) return 'in under a minute';
  if (min < 60) return `in ${min}m`;
  const hr = Math.floor(min / 60);
  if (hr < 24) return `in ${hr}h`;
  return `in ${Math.floor(hr / 24)}d`;
}

export function debounce<T extends (...args: unknown[]) => unknown>(
  fn: T,
  delay: number
): (...args: Parameters<T>) => void {
  let timeoutId: ReturnType<typeof setTimeout>;
  return (...args: Parameters<T>) => {
    clearTimeout(timeoutId);
    timeoutId = setTimeout(() => fn(...args), delay);
  };
}

export type BadgeVariant = 'default' | 'success' | 'warning' | 'error' | 'info' | 'primary';

/**
 * Maps a response/user status to a single Badge variant so the same semantic
 * state renders one consistent color across the responses table, response detail,
 * and members list (the mapping was previously hand-rolled per screen and had
 * drifted into three different greens).
 */
export function statusBadgeVariant(status: string | undefined | null): BadgeVariant {
  switch ((status || '').toLowerCase()) {
    case 'approved':
    case 'active':
    case 'completed':
      return 'success';
    case 'rejected':
    case 'disabled':
    case 'suspended':
      return 'error';
    case 'submitted':
    case 'reviewed':
      return 'info';
    case 'pending':
    case 'invited':
      return 'warning';
    default:
      return 'default'; // archived, unknown, etc.
  }
}

/** Capitalized, human-friendly label for a status string. */
export function formatStatusLabel(status: string | undefined | null): string {
  const s = (status || '').trim();
  return s ? s.charAt(0).toUpperCase() + s.slice(1) : 'Unknown';
}

export function sanitizeFilename(name: string): string {
  return name.replace(/[<>:"/\\|?*]+/g, '').replace(/\s+/g, '-').trim() || 'export';
}

export function slugify(text: string): string {
  return text
    .toLowerCase()
    .replace(/[^\w\s-]/g, '')
    .replace(/[\s_-]+/g, '-')
    .replace(/^-+|-+$/g, '');
}

/**
 * Convert a field label to a camelCase variable name
 * "Your Email Address" → "yourEmailAddress"
 * "First Name" → "firstName"
 */
export function labelToVariableName(label: string): string {
  if (!label) return '';

  // Remove special characters and split into words
  const words = label
    .replace(/[^\w\s]/g, '')
    .trim()
    .split(/\s+/)
    .filter(Boolean);

  if (words.length === 0) return '';

  // Convert to camelCase
  let result = words
    .map((word, index) => {
      const lower = word.toLowerCase();
      if (index === 0) return lower;
      return lower.charAt(0).toUpperCase() + lower.slice(1);
    })
    .join('');

  // Ensure the name doesn't start with a digit (invalid JS identifier)
  if (/^\d/.test(result)) {
    result = '_' + result;
  }

  return result;
}

/**
 * Words an answer cannot be named in a show-if rule or a calculation. Those are JavaScript
 * expressions, run by the ZIPP engine with each answer as a global named after its field. A word
 * of the language does not parse as a name there (`class == "5A"` is an error, and a rule that
 * errors shows its field); `true`, `false`, `null`, `this` and `undefined` parse, and read the
 * language's value instead of the answer; and an answer named `eval` replaces the function the
 * engine runs every expression on the form with. Checked against the engine itself, which reads
 * the strict-mode-only words (`let`, `package`, `public`, …) as ordinary names.
 */
export const EXPRESSION_RESERVED_WORDS: ReadonlySet<string> = new Set([
  'break', 'case', 'catch', 'class', 'const', 'continue', 'debugger', 'default', 'delete', 'do',
  'else', 'enum', 'export', 'extends', 'finally', 'for', 'function', 'if', 'import', 'in',
  'instanceof', 'new', 'return', 'super', 'switch', 'throw', 'try', 'typeof', 'var', 'void',
  'while', 'with',
  'true', 'false', 'null', 'this', 'undefined',
  'eval',
]);

/**
 * Names that are taken where expressions run: the globals the expression prelude defines
 * (lib/formlogic/prelude.js), `value`, which a validation expression is given, and the JavaScript
 * globals. An answer of the same name would hide the helper from every expression on the form.
 * This is the server's FormService::RESERVED_FIELD_IDS, which refuses to save a form holding
 * such a field id (a test reads that list and holds this one to it).
 */
export const EXPRESSION_GLOBAL_NAMES: ReadonlySet<string> = new Set([
  '__isArr', 'validators', 'format', 'compliance', 'finance', 'safety',
  'isEmpty', 'isNotEmpty', 'contains', 'sum', 'avg', 'count', 'value',
  'globalThis', 'undefined', 'NaN', 'Infinity', 'eval', 'Object', 'Array',
  'Function', 'String', 'Number', 'Boolean', 'Symbol', 'BigInt', 'JSON',
  'Math', 'Date', 'RegExp', 'Error', 'Promise', 'Map', 'Set', 'WeakMap',
  'WeakSet', 'Reflect', 'Proxy', 'parseInt', 'parseFloat', 'isNaN',
  'isFinite', 'print', 'console', 'ctx',
]);

/** Can this not be the name of an answer in an expression (a field id, or the name the editors show)? */
export function isReservedExpressionName(name: string): boolean {
  return EXPRESSION_RESERVED_WORDS.has(name) || EXPRESSION_GLOBAL_NAMES.has(name);
}

/**
 * Create a mapping of variable names to field IDs
 * Handles duplicates by appending numbers
 */
export function createFieldVariableMap(
  fields: Array<{ id: string; label: string }>
): { toId: Record<string, string>; toVar: Record<string, string> } {
  const toId: Record<string, string> = {};
  const toVar: Record<string, string> = {};
  const usedNames: Record<string, number> = {};

  for (const field of fields) {
    let varName = labelToVariableName(field.label);

    // Handle empty or invalid names
    if (!varName) {
      varName = 'field';
    }

    // The name is typed and shown in expressions, and turned back into the field's id by whole
    // word when the expression is saved. A word of the language cannot be typed as a name at all,
    // and a helper's name would turn every use of the helper into the field (`count(items)` was
    // saved as a call to the Count field).
    if (isReservedExpressionName(varName)) {
      varName = `${varName}Field`;
    }

    // Handle duplicates by appending a number. Keep incrementing until the
    // candidate collides with NEITHER a prior deduped name NOR another field's
    // natural name (e.g. 'Email'+'Email 2'+'Email' must not collapse 'email2'),
    // otherwise two fields would map to the same variable and one reference is lost.
    if (usedNames[varName] !== undefined || toId[varName] !== undefined) {
      const base = varName;
      let counter = usedNames[base] ?? 1;
      do {
        counter++;
        varName = `${base}${counter}`;
      } while (toId[varName] !== undefined);
      usedNames[base] = counter;
    }
    if (usedNames[varName] === undefined) {
      usedNames[varName] = 1;
    }

    toId[varName] = field.id;
    toVar[field.id] = varName;
  }

  return { toId, toVar };
}

function escapeRegExp(str: string): string {
  return str.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

// A `/` straight after one of these, or at the start, opens a regex, as it does after `return` or
// `typeof`. After anything else it divides. `+` and `-` stay out: `x++ / 2` divides.
const BEFORE_A_REGEX = new Set(['', '(', ',', '=', ':', '!', '&', '|', '?', '{', '}', ';', '>', '<', '[', '*', '%', '^', '~']);
const KEYWORD_BEFORE_A_REGEX = /(?:^|[^.$\w])(?:return|typeof)\s*$/;

/** Where the regex that opens at `start` ends, flags and all. Null when it never closes: then it was a division. */
function regexEnd(expression: string, start: number): number | null {
  let inClass = false;
  for (let at = start + 1; at < expression.length && expression[at] !== '\n'; at += 1) {
    const char = expression[at];
    if (char === '\\') {
      at += 1;
    } else if (char === '[') {
      inClass = true;
    } else if (char === ']') {
      inClass = false;
    } else if (char === '/' && !inClass) {
      at += 1;
      while (at < expression.length && /[a-z]/i.test(expression[at])) at += 1;
      return at;
    }
  }
  return null;
}

/**
 * Rewrite an expression's code and leave its quoted text as typed: the text "manager" an answer
 * is compared with is not the field labelled Manager, and saving it as that field's id made a rule
 * that could never match. What sits inside a template's ${ } is code again. A regex and a comment
 * are left as typed too, so a quote in one is not taken for the start of text.
 */
function rewriteOutsideQuotes(expression: string, rewrite: (code: string) => string): string {
  let out = '';
  let code = '';
  let at = 0;
  // The last thing read that isn't a space or a comment, which tells a regex from a division.
  let previous = '';
  // One entry per ${ } being read: how many of its own { are still open.
  const open: number[] = [];
  const takeCode = () => {
    out += rewrite(code);
    code = '';
  };
  /** Pass through up to `end` as typed. */
  const takeAsTyped = (end: number) => {
    takeCode();
    out += expression.slice(at, end);
    at = end;
  };
  const takeTemplateText = () => {
    const start = at;
    while (at < expression.length) {
      if (expression[at] === '\\') {
        at += 2;
      } else if (expression[at] === '`') {
        at += 1;
        break;
      } else if (expression.startsWith('${', at)) {
        at += 2;
        open.push(0);
        break;
      } else {
        at += 1;
      }
    }
    out += expression.slice(start, at);
    // Back in the code of a ${ }, where a regex may come first. Past the closing `, a `/` divides.
    previous = expression[at - 1] === '{' ? '{' : '`';
  };

  while (at < expression.length) {
    const char = expression[at];
    const regex = char === '/' && (BEFORE_A_REGEX.has(previous) || KEYWORD_BEFORE_A_REGEX.test(code)) ? regexEnd(expression, at) : null;
    if (char === '"' || char === "'") {
      let end = at + 1;
      while (end < expression.length && expression[end] !== char && expression[end] !== '\n') {
        end += expression[end] === '\\' ? 2 : 1;
      }
      takeAsTyped(end + 1);
      previous = char;
    } else if (char === '`' || (char === '}' && open.at(-1) === 0)) {
      takeCode();
      if (char === '}') open.pop();
      out += char;
      at += 1;
      takeTemplateText();
    } else if (expression.startsWith('//', at)) {
      const end = expression.indexOf('\n', at);
      takeAsTyped(end === -1 ? expression.length : end);
    } else if (expression.startsWith('/*', at)) {
      const end = expression.indexOf('*/', at + 2);
      takeAsTyped(end === -1 ? expression.length : end + 2);
    } else if (regex !== null) {
      takeAsTyped(regex);
      previous = '/';
    } else {
      if (open.length > 0 && char === '{') open[open.length - 1] += 1;
      if (open.length > 0 && char === '}') open[open.length - 1] -= 1;
      code += char;
      at += 1;
      if (char.trim() !== '') previous = char;
    }
  }
  takeCode();
  return out;
}

/**
 * Replace variable names with field IDs in an expression
 */
export function replaceVariablesWithIds(
  expression: string,
  varToId: Record<string, string>
): string {
  // Sort by length descending to replace longer names first
  // This prevents "email" from being replaced before "emailAddress"
  const sortedVars = Object.keys(varToId).sort((a, b) => b.length - a.length);

  return rewriteOutsideQuotes(expression, (code) => {
    let result = code;
    for (const varName of sortedVars) {
      // Match whole words only (not part of another word)
      const regex = new RegExp(`\\b${escapeRegExp(varName)}\\b`, 'g');
      result = result.replace(regex, varToId[varName]);
    }
    return result;
  });
}

/**
 * Replace field IDs with variable names in an expression (for display)
 */
export function replaceIdsWithVariables(
  expression: string,
  idToVar: Record<string, string>
): string {
  // Sort by length descending and match whole tokens only — mirrors
  // replaceVariablesWithIds. Field IDs are human-readable slugs, so without this
  // a shorter id ('first_name') would corrupt a longer one ('first_name_1') by
  // matching its prefix mid-token.
  const sortedIds = Object.keys(idToVar).sort((a, b) => b.length - a.length);

  return rewriteOutsideQuotes(expression, (code) => {
    let result = code;
    for (const id of sortedIds) {
      const regex = new RegExp(`\\b${escapeRegExp(id)}\\b`, 'g');
      result = result.replace(regex, idToVar[id]);
    }
    return result;
  });
}
