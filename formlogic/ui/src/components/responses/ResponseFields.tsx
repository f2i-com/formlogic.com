import { useState } from 'react';
import { Columns3 } from 'lucide-react';
import { Button } from '../ui/Button';
import { Modal } from '../ui/Modal';
import { FieldSearch } from './FieldSearch';

type Field = { id: string; label: string };

export function ResponseFields({ fields, visible, capacity, onChange }: {
  fields: Field[];
  visible: Field[];
  capacity: number;
  onChange: (ids: string[]) => void;
}) {
  const [draft, setDraft] = useState<string[] | null>(null);
  const selected = draft ?? [];
  const [query, setQuery] = useState('');
  const matches = fields.filter(field => (field.label || 'Untitled field').toLowerCase().includes(query.trim().toLowerCase()));
  const close = () => { setDraft(null); setQuery(''); };
  return (
    <>
      <Button variant="outline" aria-haspopup="dialog" className="min-h-11 px-3" leftIcon={<Columns3 className="size-4" />}
        onClick={() => setDraft(visible.map(field => field.id))}>
        Fields
      </Button>
      <Modal isOpen={draft !== null} title="Choose preview fields" onClose={close}
        description={`Select up to ${capacity} fields in the order you want to see them. Search and exports still include all fields.`}
        footer={
          <div className="flex flex-wrap items-center justify-between gap-2">
            <Button variant="ghost" onClick={() => { onChange([]); close(); }}>Reset</Button>
            <Button disabled={!selected.length || selected.length > capacity} onClick={() => { onChange(selected); close(); }}>Apply fields</Button>
          </div>
        }>
        <div className="sticky top-0 z-10 border-b border-slate-200 bg-white px-4 py-2 text-sm text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300">
          {fields.length > 6 && <FieldSearch label="Find a field" value={query} onChange={setQuery} />}
          <div className="flex flex-wrap items-center justify-between gap-1 pt-1">
            <span role="status">{selected.length} of {capacity} selected</span>
            <Button size="sm" variant="ghost" onClick={() => setDraft([])}>Clear selection</Button>
          </div>
        </div>
        <div className="space-y-1 px-4 pb-4">
          {!matches.length && <p role="status" className="p-4 text-center text-sm text-slate-600 dark:text-slate-400">No fields match this search.</p>}
          {matches.map(field => {
            const order = selected.indexOf(field.id);
            return (
              <label key={field.id} className="flex min-h-11 cursor-pointer items-center gap-3 rounded-lg px-3 py-1 text-sm text-slate-900 hover:bg-slate-50 has-checked:bg-primary-50 has-disabled:cursor-default has-disabled:opacity-60 dark:text-white dark:hover:bg-white/5 dark:has-checked:bg-primary-400/10">
                <input type="checkbox" className="size-4 shrink-0 accent-primary-600" checked={order >= 0}
                  disabled={order < 0 && selected.length >= capacity}
                  onChange={e => setDraft(e.target.checked ? [...selected, field.id] : selected.filter(id => id !== field.id))} />
                <span className="flex-1 [overflow-wrap:anywhere]">{field.label || 'Untitled field'}</span>
                {order >= 0 && <span className="text-xs font-semibold text-primary-700 dark:text-primary-300"><span className="sr-only">Position </span>{order + 1}</span>}
              </label>
            );
          })}
        </div>
      </Modal>
    </>
  );
}
