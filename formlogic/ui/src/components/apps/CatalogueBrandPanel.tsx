import { useState } from 'react';
import { Check, RotateCcw, Store } from 'lucide-react';
import type { CatalogueDesign } from '../../lib/nativeHosting';
import type { SoftnBrand } from '../../types/app';
import { luminance, parseHex } from '../../lib/color';
import { BrandLogoPicker } from './BrandLogoPicker';
import { Button } from '../ui/Button';
import { cn } from '../../lib/utils';

const hex = /^#[0-9a-f]{6}$/i;
const ink = (colour: string) => luminance(parseHex(colour)!) > .179 ? '#000' : '#fff';
const selected = 'border-primary-600 ring-1 ring-primary-600 dark:border-primary-400 dark:ring-primary-400';
const border = 'border-slate-200 dark:border-slate-700';
const hint = 'text-xs leading-5 text-slate-600 dark:text-slate-400';

function Swatch({ name, value, preview, onChange }: {
  name: string; value: string; preview: string; onChange: (value: string) => void;
}) {
  const invalid = !hex.test(value);
  return (
    <div className="min-w-0">
      <div className="mb-1.5 text-xs font-semibold text-slate-700 dark:text-slate-200">{name}</div>
      <div className={cn('flex min-h-11 items-center gap-2 rounded-xl border bg-white p-1.5 focus-within:ring-2 focus-within:ring-primary-500 dark:bg-slate-900',
        invalid ? 'border-red-500' : border)}>
        <input aria-label={name + ' picker'} type="color" value={preview} onChange={event => onChange(event.target.value)}
          className="h-9 w-10 shrink-0 cursor-pointer rounded-lg border-0 bg-transparent p-0" />
        <input aria-label={name + ' hex code'} aria-invalid={invalid} value={value} maxLength={7} spellCheck={false}
          autoComplete="off" placeholder="#245347" className="min-w-0 flex-1 bg-transparent font-mono text-base text-slate-900 outline-none sm:text-sm dark:text-slate-100"
          onChange={event => {
            const text = event.target.value.trim();
            onChange(/^[0-9a-f]{6}$/i.test(text) ? '#' + text : text);
          }} />
      </div>
      {invalid && <p role="alert" className="mt-1 text-xs text-red-700 dark:text-red-300">Enter six hex digits, like #245347.</p>}
    </div>
  );
}

export function CatalogueBrandPanel({ name, design, saved, disabled, onSave, preview = false }: {
  name: string; design: CatalogueDesign; saved?: SoftnBrand; disabled: boolean; preview?: boolean;
  onSave: (next: SoftnBrand) => Promise<boolean>;
}) {
  // Derive from the last read until the user edits. A background refresh must
  // not discard an unsaved colour or a logo that is still being processed.
  const [edit, setEdit] = useState<SoftnBrand | null>(null);
  const [processing, setProcessing] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState(false);
  const draft = edit ?? saved ?? {};
  const hasColours = draft.primary !== undefined || draft.secondary !== undefined;
  const a = draft.primary ?? design.primary;
  const b = draft.secondary ?? design.secondary;
  const valid = hex.test(a) && hex.test(b);
  const primary = hex.test(a) ? a.toLowerCase() : design.primary;
  const secondary = hex.test(b) ? b.toLowerCase() : design.secondary;
  const changed = draft.primary?.toLowerCase() !== saved?.primary || draft.secondary?.toLowerCase() !== saved?.secondary || draft.logo !== saved?.logo;
  const locked = disabled || saving;
  const update = (patch: SoftnBrand) => {
    setError(false);
    setEdit(current => ({ ...(current ?? saved), ...patch }));
  };
  const save = async () => {
    if (!valid || !changed || locked || processing) return;
    setSaving(true);
    setError(false);
    try {
      const value: SoftnBrand = hasColours ? { primary, secondary } : {};
      if (draft.logo) value.logo = draft.logo;
      if (await onSave(value)) setEdit(null);
      else setError(true);
    } catch {
      setError(true);
    } finally {
      setSaving(false);
    }
  };
  return (
    <fieldset disabled={locked} className={cn('@container min-w-0', preview ? 'space-y-3' : 'space-y-5')}>
      <legend className="sr-only">Customise this app</legend>
      <p className={hint}>{preview
        ? 'Try your colours and logo in this demo. Your design disappears when you close or reload the viewer.'
        : 'Choose a colour scheme or match your business colours. Changes apply to this app when you save.'}</p>
      <div className="overflow-hidden rounded-xl border border-black/10 bg-white text-slate-900" aria-label="Colour preview" role="group">
        <div className="flex items-center gap-3 px-4 py-4" style={{ backgroundColor: primary, color: ink(primary) }}>
          {draft.logo
            ? <img src={draft.logo} alt="Your app logo" className="size-12 shrink-0 rounded-xl bg-white object-contain" />
            : <Store className="size-9 shrink-0" aria-hidden="true" />}
          <div className="min-w-0">
            <div className="text-xs font-semibold">Colour preview</div>
            <div className="mt-0.5 text-lg leading-tight font-semibold break-words">{name}</div>
          </div>
        </div>
        <div className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-xs font-semibold" aria-hidden="true">
          <span className="rounded-full px-3 py-1.5" style={{ backgroundColor: secondary, color: ink(secondary) }}>Selected tab</span>
          <span className="rounded-lg px-3 py-2" style={{ backgroundColor: primary, color: ink(primary) }}>Main action</span>
        </div>
      </div>
      <div>
        <h4 className="mb-2 text-sm font-medium text-slate-900 dark:text-white">Colour schemes</h4>
        <div className="grid grid-cols-2 gap-2 @min-[32rem]:grid-cols-4">
          {[{ name: 'Original', primary: design.primary, secondary: design.secondary }, ...design.choices].map((choice, i) => {
            const active = i === 0 ? !hasColours : hasColours && valid && primary === choice.primary && secondary === choice.secondary;
            return (
              <button type="button" key={choice.name} aria-pressed={active} disabled={processing}
                className={cn('min-w-0 rounded-xl border p-2.5 text-left hover:bg-slate-50 focus-visible:outline-2 dark:hover:bg-slate-800', active ? selected : border)}
                onClick={() => update({ primary: i ? choice.primary : undefined, secondary: i ? choice.secondary : undefined })}>
                <span className="mb-2 flex h-7 overflow-hidden rounded-md border border-black/10" aria-hidden="true">
                  <span className="flex-1" style={{ backgroundColor: choice.primary }} />
                  <span className="w-1/3" style={{ backgroundColor: choice.secondary }} />
                </span>
                <span className="flex items-center justify-between gap-1 text-xs font-medium [overflow-wrap:anywhere] text-slate-800 dark:text-slate-100">
                  {choice.name}{active && <Check aria-hidden="true" className="size-4 shrink-0 text-primary-600 dark:text-primary-300" />}
                </span>
              </button>
            );
          })}
        </div>
      </div>
      <div className="grid gap-3 @min-[19rem]:grid-cols-2">
        <Swatch name="Main colour" value={a} preview={primary} onChange={primary => update({ primary, secondary: b })} />
        <Swatch name="Accent colour" value={b} preview={secondary} onChange={secondary => update({ primary: a, secondary })} />
      </div>
      <p className={hint}>Text adjusts for contrast. Warnings and status colours keep their meaning.</p>
      <BrandLogoPicker value={draft.logo} onChange={logo => update({ logo })} accent={primary}
        disabled={locked} onBusyChange={setProcessing} />
      {error && <p role="alert" className="text-sm text-red-700 dark:text-red-300">
        {preview ? 'Couldn’t apply this preview. Try again.' : 'Couldn’t save this design. Your changes are still here. Try again.'}
      </p>}
      <div className={cn('flex flex-wrap items-center gap-3', preview && 'sticky bottom-0 gap-2 border-t border-slate-200 bg-white py-2 dark:border-slate-700 dark:bg-slate-900')}>
        <Button size="sm" onClick={() => void save()} disabled={!valid || processing || !changed || locked} isLoading={saving}>
          {preview ? 'Apply preview' : 'Save app design'}
        </Button>
        {changed && <button type="button" className="min-h-11 text-sm font-medium text-primary-600 dark:text-primary-300"
          disabled={processing} onClick={() => { setEdit(null); setError(false); }}>Discard</button>}
        <button type="button" disabled={processing || (!hasColours && !draft.logo)} onClick={() => { setEdit({}); setError(false); }}
          title="Restore original design"
          className={cn('inline-flex min-h-11 min-w-11 items-center justify-center gap-1.5 text-xs font-medium text-slate-600 hover:underline disabled:opacity-50 dark:text-slate-300',
            preview && 'ml-auto')}>
          <RotateCcw className="size-4" aria-hidden="true" />
          <span className={preview ? 'sr-only @min-[18rem]:not-sr-only' : undefined}>Restore<span className={preview ? 'sr-only @min-[24rem]:not-sr-only' : undefined}> original design</span></span>
        </button>
      </div>
    </fieldset>
  );
}
