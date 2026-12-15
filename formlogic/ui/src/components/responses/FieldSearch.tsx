import { useRef } from 'react';
import { Search, X } from 'lucide-react';
import { Input } from '../ui/Input';

export function FieldSearch({ label, value, onChange }: {
  label: string;
  value: string;
  onChange: (value: string) => void;
}) {
  const input = useRef<HTMLInputElement>(null);
  return (
    <Input ref={input} value={value} onChange={e => onChange(e.target.value)}
      aria-label={label} placeholder={label} autoComplete="off"
      className="h-11 text-base placeholder:text-slate-500 sm:text-sm dark:placeholder:text-slate-400"
      leftIcon={<Search className="size-4 text-slate-500 dark:text-slate-400" aria-hidden="true" />}
      onKeyDown={e => {
        if (value && e.key === 'Escape' && !e.nativeEvent.isComposing) {
          e.stopPropagation();
          onChange('');
        }
      }}
      rightElement={value && (
        <button type="button" aria-label="Clear field search" className="-mr-2 grid size-11 cursor-pointer place-items-center rounded-lg text-slate-600 hover:text-primary-700 dark:text-slate-400 dark:hover:text-primary-300"
          onClick={() => { onChange(''); input.current?.focus(); }}>
          <X className="size-4" aria-hidden="true" />
        </button>
      )}
    />
  );
}
