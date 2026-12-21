import { useState, type ReactNode } from 'react';
import { Plus, Search, X } from 'lucide-react';
import type { Choice, Field } from './client';
import type { Draft } from './model';

export function Picker({ label, name, choices, selected, onChange, hint }: {
  label: string; name: string; choices: Choice[]; selected: string; onChange: (value: string) => void; hint?: string;
}) {
  const [search, setSearch] = useState('');
  const visible = choices.filter(item => item.label.toLocaleLowerCase().includes(search.trim().toLocaleLowerCase()));
  const chosen = choices.find(option => selected === option.id);
  return <div className="su-setup-picker">
    <label className="font-semibold" htmlFor={name}>{label}</label>
    {hint && <p className="su-sub">{hint}</p>}
    {choices.length > 12 && <label className="su-search mt-2">
      <Search size={16} aria-hidden="true"/>
      <input type="search" aria-label={'Filter ' + label} placeholder="Search the list" value={search}
        onChange={event => { onChange(''); setSearch(event.target.value); }}/>
    </label>}
    <select className="su-field" id={name} data-testid={name} required value={selected} disabled={!choices.length}
      onChange={event => onChange(event.target.value)}>
      <option value="">{!choices.length ? 'No available records' : !visible.length ? 'No matches' : 'Choose a record'}</option>
      {visible.map(choice => <option key={choice.id} value={choice.id}>{choice.label}</option>)}
    </select>
    {chosen && chosen.label.length > 32 && <p className="su-sub mt-1">{chosen.label}</p>}
  </div>;
}

export function Check({ name, value, onChange, children }: {
  name: string; value: boolean; onChange: (value: boolean) => void; children: ReactNode;
}) {
  return <label className="su-check">
    <input data-testid={name} type="checkbox" required checked={value} onChange={event => onChange(event.target.checked)}/>
    <span>{children}</span>
  </label>;
}

interface EntryProps {
  field: Field;
  name: string;
  value: Draft[string];
  onChange: (value: Draft[string]) => void;
}

function Repeated({ field, name, value, onChange }: EntryProps) {
  const minimum = field.min ?? 1;
  const maximum = field.max ?? 64;
  const nested = !!field.children?.length;
  const empty = () => nested ? {} : '';
  const items = Array.isArray(value) ? value : Array.from({ length: minimum }, empty);
  const selected = Array.isArray(value) ? value : [];
  const none = minimum === 0 && !selected.length && !items.length;
  const picker = !nested && field.options != null;
  const update = (next: (string | Draft)[]) => onChange(next.length ? next : undefined);
  return <fieldset className="su-stack min-w-0" data-testid={name}>
    <legend className="font-semibold">{field.label}</legend>
    {field.help && <p className="su-sub">{field.help}</p>}
    {picker ? <div className="grid max-h-64 overflow-y-auto p-1">
      {field.options!.map(item => <label className="su-check" key={item.id}>
        <input type="checkbox" checked={selected.includes(item.id)}
          disabled={selected.length >= maximum && !selected.includes(item.id)}
          onChange={event => update(event.target.checked ? [...selected, item.id] : selected.filter(v => v !== item.id))}/>
        {item.label}
      </label>)}
      {minimum > 0 && selected.length < minimum && <p className="su-sub">Choose at least {minimum}.</p>}
    </div> : <>
      {items.map((item, index) => <div className="su-stack rounded-xl border border-[var(--su-edge)] p-3" key={index}>
        <div className="su-row su-spread">
          <strong>{field.label} · {index + 1}</strong>
          {items.length > minimum && <button className="su-link" type="button"
            onClick={() => update(items.filter((_, i) => i !== index))}>
            <X aria-hidden="true" size={16}/>Remove
          </button>}
        </div>
        {typeof item === 'string'
          ? <input aria-label={field.label + ' ' + (index + 1)} required className="su-field" value={item} maxLength={64}
            onChange={event => onChange(items.map((entry, i) => i === index ? event.target.value : entry))}/>
          : <Fields fields={field.children!} draft={item} prefix={name + '-' + index + '-'}
            onChange={next => onChange(items.map((entry, i) => i === index ? next : entry))}/>}
      </div>)}
      {items.length < maximum && <button className="su-link" type="button"
        onClick={() => onChange([...items, empty()])}><Plus size={16} aria-hidden="true"/>Add another</button>}
    </>}
    {none && <Check name={name + '-none'} value={Array.isArray(value)}
      onChange={checked => onChange(checked ? [] : undefined)}>I confirm there are no entries for this list.</Check>}
  </fieldset>;
}

function Entry({ field, name, value, onChange }: EntryProps) {
  const current = typeof value === 'string' ? value : '';
  if (field.type === 'list') return <Repeated field={field} name={name} value={value} onChange={onChange}/>;
  if (field.type === 'check') return <Check name={name} value={value === true} onChange={onChange}>
    {field.label}{field.help && <span className="su-sub">{field.help}</span>}
  </Check>;
  if (field.type === 'select') return <Picker name={name} label={field.label} hint={field.help}
    choices={field.options ?? []} selected={current} onChange={onChange}/>;
  const numeric = field.type === 'integer';
  const instant = field.type === 'instant';
  return <label>
    <span className="font-semibold">{field.label}{instant && !field.label.includes('UTC') && ' (UTC)'}</span>
    <input className="su-field" required data-testid={name}
      type={numeric ? 'number' : instant ? 'datetime-local' : field.type}
      step={numeric || instant ? 1 : undefined} min={numeric ? field.min : undefined}
      max={numeric ? field.max : undefined} maxLength={field.type === 'text' ? 128 : undefined}
      autoComplete="off" spellCheck={false} value={current} onChange={event => onChange(event.target.value)}/>
    {field.help && <span className="su-sub">{field.help}</span>}
  </label>;
}

export function Fields({ fields, draft, onChange, prefix = 'setup-answer-' }: {
  fields: Field[]; draft: Draft; onChange: (next: Draft) => void; prefix?: string;
}) {
  return <div className="su-setup-grid">
    {fields.map(field => <div className={['list','check'].includes(field.type) ? 'col-span-full' : ''} key={field.key}>
      <Entry field={field} name={prefix + field.key} value={draft[field.key]}
        onChange={value => onChange({ ...draft, [field.key]: value })}/>
    </div>)}
  </div>;
}
