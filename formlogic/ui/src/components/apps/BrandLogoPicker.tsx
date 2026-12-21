import { useCallback, useEffect, useId, useRef, useState } from 'react';
import {
  Armchair, BriefcaseBusiness, Building2, Camera, Check, ChefHat, Clock, Coffee, Flower2, Hammer, HeartPulse,
  ImagePlus, Landmark, Leaf, LoaderCircle, Music, PawPrint, Scissors, ShoppingBag, Store, Truck, Upload, X,
} from 'lucide-react';
import { fileLogo, iconLogo, isLogoPng, logoColors } from './brandLogo';

type BrandLogoPickerProps = {
  value: string | undefined;
  onChange: (png: string | undefined) => void;
  accent: string;
  disabled?: boolean;
  onBusyChange?: (busy: boolean) => void;
};

const icons = [
  ['Store', Store], ['Scissors', Scissors], ['Paw print', PawPrint], ['Armchair', Armchair],
  ['Coffee', Coffee], ['Flower', Flower2], ['Heart', HeartPulse], ['Hammer', Hammer],
  ['Delivery', Truck], ['Shopping bag', ShoppingBag], ['Briefcase', BriefcaseBusiness], ['Building', Building2],
  ['Camera', Camera], ['Music', Music], ['Leaf', Leaf], ['Clock', Clock], ['Landmark', Landmark],
  ['Chef hat', ChefHat],
] as const;

type Choice = { label: string; svg: SVGSVGElement };
const control = 'inline-flex min-h-10 cursor-pointer items-center justify-center gap-1.5 rounded-lg px-3 py-2 text-sm font-semibold focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600 disabled:cursor-not-allowed disabled:opacity-50';

export function BrandLogoPicker({ value, onChange, accent, disabled, onBusyChange }: BrandLogoPickerProps) {
  const fileInput = useRef<HTMLInputElement>(null);
  const details = useId();
  const job = useRef<{ notify?: (state: boolean) => void } | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [choice, setChoice] = useState<Choice & { png: string; color: string }>();
  const selected = choice?.png === value ? choice : undefined;
  const colors = logoColors(accent);

  useEffect(() => () => {
    const current = job.current;
    job.current = null;
    current?.notify?.(false);
  }, []);

  const prepare = useCallback(async (source: File | Choice) => {
    if (job.current || disabled) return;
    const current = { notify: onBusyChange };
    job.current = current;
    setError('');
    setBusy(true);
    current.notify?.(true);
    try {
      const png = 'svg' in source ? await iconLogo(source.svg, accent) : await fileLogo(source);
      if (job.current !== current) return;
      setChoice('svg' in source ? { ...source, png, color: accent } : undefined);
      onChange(png);
    } catch (e) {
      if (job.current === current) {
        setChoice(undefined);
        setError(e instanceof Error ? e.message : 'Please choose a different image.');
      }
    } finally {
      if (job.current === current) {
        job.current = null;
        setBusy(false);
        current.notify?.(false);
      }
    }
  }, [accent, disabled, onBusyChange, onChange]);

  // Follow the colour swatch only for icons picked in this editor. Never recolour uploaded art.
  useEffect(() => {
    if (!selected || selected.color === accent || disabled || busy) return;
    let cancelled = false;
    queueMicrotask(() => { if (!cancelled) void prepare(selected); });
    return () => { cancelled = true; };
  }, [accent, busy, disabled, prepare, selected]);

  return (
    <fieldset aria-busy={busy} disabled={disabled || busy} className="min-w-0 space-y-3">
      <legend className="text-sm font-semibold text-slate-900 dark:text-slate-100">App logo</legend>
      <div className="flex flex-wrap items-center gap-3">
        <div className="grid size-16 shrink-0 place-items-center overflow-hidden rounded-xl border border-slate-200 bg-slate-50 text-slate-500 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-300">
          {busy ? <LoaderCircle className="size-6 motion-safe:animate-spin" aria-hidden="true" />
            : isLogoPng(value) ? <img className="size-full object-contain" src={value} alt="App logo preview" />
              : <ImagePlus className="size-6" aria-hidden="true" />}
        </div>
        <div className="flex min-w-0 flex-1 basis-44 flex-wrap items-center gap-1.5">
          <input ref={fileInput} hidden type="file" accept="image/*,.svg" aria-label="Logo image file"
            onChange={event => {
              const file = event.currentTarget.files?.[0];
              event.currentTarget.value = '';
              if (file) void prepare(file);
            }} />
          <button type="button" className={control + ' border border-slate-300 bg-white text-slate-800 shadow-sm hover:bg-slate-50 dark:border-slate-600 dark:bg-slate-800 dark:text-white dark:hover:bg-slate-700'}
            onClick={() => fileInput.current?.click()} aria-describedby={details}>
            <Upload className="size-4" aria-hidden="true" /> {value ? 'Replace logo' : 'Upload logo'}
          </button>
          {value && <button type="button" aria-label="Remove logo"
            className={control + ' text-slate-600 hover:bg-rose-50 hover:text-rose-700 dark:text-slate-300 dark:hover:bg-rose-950 dark:hover:text-rose-300'}
            onClick={() => { setChoice(undefined); setError(''); onChange(undefined); }}>
            <X className="size-4" aria-hidden="true" /> Remove
          </button>}
        </div>
      </div>
      <p id={details} className="text-xs leading-5 text-slate-600 dark:text-slate-400">
        Images up to 8 MB or simple SVGs up to 512 KB. Each image is fitted to a 128 × 128 PNG.
      </p>
      {busy && <div className="sr-only" role="status">Preparing logo</div>}
      {error && <p role="alert" className="rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-800 dark:bg-rose-950 dark:text-rose-200">{error}</p>}
      <div>
        <p className="mb-2 text-xs font-medium text-slate-600 dark:text-slate-300">Or choose an icon</p>
        <div className="grid grid-cols-[repeat(auto-fit,minmax(44px,1fr))] gap-1.5" role="group" aria-label="Logo icons">
          {icons.map(([label, Icon]) => (
            <button key={label} type="button" title={label} aria-label={label} aria-pressed={selected?.label === label}
              className="relative grid min-h-11 min-w-11 cursor-pointer place-items-center rounded-xl border border-transparent hover:border-slate-300 hover:bg-slate-50 focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-primary-600 disabled:cursor-not-allowed disabled:opacity-60 aria-pressed:border-slate-500 dark:hover:border-slate-600 dark:hover:bg-slate-800 dark:aria-pressed:border-slate-300"
              onClick={event => {
                const svg = event.currentTarget.querySelector('svg');
                if (svg) void prepare({ label, svg: svg.cloneNode(true) as SVGSVGElement });
              }}>
              <span className="grid size-9 place-items-center rounded-[9px] shadow-sm"
                style={{ backgroundColor: colors.accent, color: colors.ink, backgroundImage: 'linear-gradient(135deg,#ffffff1f,#00000012)' }}>
                <Icon size={20} strokeWidth={2} aria-hidden="true" />
              </span>
              {selected?.label === label && <span className="absolute -right-0.5 -top-0.5 rounded-full bg-white p-0.5 text-slate-900 shadow ring-1 ring-slate-300">
                <Check size={12} strokeWidth={3} aria-hidden="true" />
              </span>}
            </button>
          ))}
        </div>
      </div>
    </fieldset>
  );
}
