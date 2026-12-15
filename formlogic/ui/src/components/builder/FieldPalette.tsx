import { useId, useRef, useState, type RefObject } from 'react';
import { ArrowDown, ArrowUp, CornerDownLeft, HelpCircle, Lock, Search, X } from 'lucide-react';
import { FIELD_TYPE_INFO, type FieldType } from '../../types/form';
import { cn } from '../../lib/utils';
import { ICON_MAP } from './fieldIcons';

const FIELD_CATEGORIES = {
  text: 'Text inputs',
  datetime: 'Date & time',
  choice: 'Choices',
  rating: 'Rating & scale',
  advanced: 'Advanced',
  layout: 'Layout',
};

interface PaletteField {
  type: FieldType;
  label: string;
  icon: string;
  category: string;
  preset?: string;
  description?: string;
  keywords?: string[];
}

const fields: PaletteField[] = [
  ...Object.entries(FIELD_TYPE_INFO).map(([type, info]) => ({ type: type as FieldType, ...info })),
  // Camera is a preset of File Upload. The stored field type stays the same.
  { preset: 'camera', type: 'file_upload', label: 'Camera', icon: 'Camera', category: 'advanced', description: 'Take a photo with the device camera.', keywords: ['photo', 'picture', 'image', 'scan', 'snap'] },
];

const categories = Object.entries(FIELD_CATEGORIES).map(([category, title]) => ({
  title, items: fields.filter(field => field.category === category),
}));

function normalize(text: string) {
  return text.toLowerCase().replace(/[_&/\s-]+/g, ' ').trim();
}

// A search for “number” should offer Number ahead of Phone, Rating, and Scale,
// which happen to mention a number. Keep broader matches available after it.
function rank(field: PaletteField, query: string) {
  const name = normalize(field.label);
  const type = normalize(field.preset ?? field.type);
  if (name === query || type === query) return 0;
  if (name.startsWith(query) || type.startsWith(query)) return 1;
  if (name.includes(query) || type.includes(query)) return 2;
  const keywords = (field.keywords ?? []).map(normalize);
  if (keywords.includes(query)) return 3;
  if (keywords.some(word => word.includes(query))) return 4;
  // Also match word combinations like "date time" or "multiple options".
  const text = [name, type, ...keywords, normalize(field.description ?? '')].join(' ');
  return query.split(' ').every(word => text.includes(word)) ? 5 : -1;
}

export function FieldPalette({ onAddField, isPrivate = false, inputRef }: {
  onAddField: (type: FieldType, preset?: string) => void;
  isPrivate?: boolean;
  inputRef?: RefObject<HTMLInputElement | null>;
}) {
  const [query, setQuery] = useState('');
  const [index, setIndex] = useState(0);
  const searchId = useId();
  const localSearch = useRef<HTMLInputElement>(null);
  const searchInput = inputRef ?? localSearch;
  const term = normalize(query);
  const results = term ? fields
    .map(field => ({ field, score: rank(field, term) }))
    .filter(match => match.score >= 0)
    .sort((a, b) => a.score - b.score)
    .map(match => match.field) : [];
  const active = results[index];
  const groups = term ? [{ title: 'Results', items: results }] : categories;
  const blocked = (field: PaletteField) => isPrivate && (field.type === 'file_upload' || field.type === 'linked_record');

  const updateQuery = (value: string) => {
    setQuery(value);
    setIndex(0);
  };

  const add = (field: PaletteField) => {
    if (blocked(field)) return;
    if (query) updateQuery('');
    onAddField(field.type, field.preset);
  };

  return (
    <div className="@container/palette flex h-full min-h-0 flex-col">
      <div className="shrink-0 px-3 pt-3 pb-2">
        <div className="relative">
          <Search aria-hidden="true" className="pointer-events-none absolute left-2.5 top-1/2 size-4 -translate-y-1/2 text-gray-500 dark:text-slate-400" />
          <input
            ref={searchInput}
            value={query}
            onChange={e => updateQuery(e.target.value)}
            onKeyDown={event => {
              if (event.nativeEvent.isComposing) return;
              if (event.key === 'Escape' && query) {
                event.preventDefault();
                event.stopPropagation();
                updateQuery('');
              }
              if (!active) return;
              if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                const next = (index + (event.key === 'ArrowDown' ? 1 : -1) + results.length) % results.length;
                setIndex(next);
                document.getElementById(searchId + '-' + next)?.scrollIntoView?.({ block: 'nearest' });
              }
              if (event.key === 'Enter') {
                event.preventDefault();
                if (!event.repeat) add(active);
              }
            }}
            placeholder="Search field types"
            aria-label="Search field types"
            aria-describedby={term ? searchId : undefined}
            autoComplete="off"
            className="min-h-9 w-full rounded-lg border border-gray-300 bg-white py-1.5 pl-9 pr-9 text-sm text-gray-900 focus:outline-none focus:ring-2 focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800 dark:text-white max-md:min-h-11 max-md:text-base"
          />
          {query && <button type="button" aria-label="Clear field search" onClick={() => { updateQuery(''); searchInput.current?.focus(); }}
            className="absolute inset-y-0 right-0 grid w-9 place-items-center rounded-r-lg text-gray-500 hover:text-gray-900 focus-visible:outline-2 focus-visible:outline-primary-500 dark:text-slate-400 dark:hover:text-white">
            <X aria-hidden="true" className="size-4" />
          </button>}
        </div>
        {term && (
          <div id={searchId} role="status" className="mt-3 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-gray-600 dark:text-slate-300">
            {active ? <>
              <span className="tabular-nums">{index + 1} of {results.length}</span>
              {results.length > 1 && <span aria-hidden="true" className="inline-flex"><ArrowUp className="size-3" /><ArrowDown className="size-3" /></span>}
              <span className="sr-only">Use up and down arrows to choose a field.</span>
              <span className="ml-auto">{blocked(active) ? 'Unavailable on private forms' : 'Enter to add ' + active.label}</span>
            </> : <span className="[overflow-wrap:anywhere]">No field types match “{query.trim()}”. Try “date” or “choice”.</span>}
          </div>
        )}
      </div>
      <div key={term} className="min-h-0 space-y-4 overflow-y-auto px-3 pt-1 pb-4">
        {groups.map(({ title, items }) => (
          <div key={title}>
            {!term && <h3 className="mb-1.5 text-xs font-medium text-gray-600 dark:text-slate-400">{title}</h3>}
            <div className={cn('grid gap-1.5', !term && 'grid-cols-2 @[30rem]/palette:grid-cols-3 @[55rem]/palette:grid-cols-6')}>
              {items.map((field, i) => {
                const Icon = ICON_MAP[field.icon] || HelpCircle;
                const unavailable = blocked(field);
                const highlighted = field === active;
                return (
                  <button
                    key={field.preset ?? field.type}
                    type="button"
                    id={term ? searchId + '-' + i : undefined}
                    onClick={() => add(field)}
                    disabled={unavailable}
                    title={unavailable ? 'Not yet supported on private forms' : field.description}
                    className={cn(
                      'flex min-h-11 min-w-0 cursor-pointer items-center gap-2 rounded-lg border p-1.5 text-left motion-safe:transition-colors focus-visible:outline-2 focus-visible:outline-primary-500',
                      highlighted
                        ? 'border-primary-500 bg-primary-50 dark:bg-primary-500/10'
                        : 'border-gray-200 dark:border-slate-700',
                      unavailable
                        ? 'cursor-not-allowed opacity-60'
                        : 'hover:border-primary-400 hover:bg-primary-50 dark:hover:bg-primary-500/10',
                    )}
                  >
                    <span aria-hidden="true" className="flex size-7 shrink-0 items-center justify-center rounded-md bg-primary-50 text-primary-600 dark:bg-primary-500/10 dark:text-primary-300">
                      <Icon className="size-4" />
                    </span>
                    <span className="min-w-0 flex-1">
                      <span className="block text-[13px] font-medium leading-4 text-gray-800 dark:text-slate-200 [overflow-wrap:anywhere]">{field.label}</span>
                      {term && field.description && (
                        <span className="mt-0.5 block text-xs leading-snug text-gray-600 dark:text-slate-400">{field.description}</span>
                      )}
                    </span>
                    {unavailable
                      ? <Lock aria-label="Unavailable on private forms" className="size-3.5 shrink-0" />
                      : highlighted && <CornerDownLeft aria-hidden="true" className="size-3.5 shrink-0 text-primary-600 dark:text-primary-300" />}
                  </button>
                );
              })}
            </div>
          </div>
        ))}
      </div>
    </div>
  );
}
