import { useEffect, useRef, useState } from 'react';
import { Check, ChevronDown, Copy, MessageSquareText, Utensils } from 'lucide-react';
import { automaticWalkBrief, validateWalkBrief, walkDestination } from './autoWalkBrief';
import { api } from '../../lib/api';
import { copyToClipboard } from '../../lib/utils';
import type { App } from '../../types/app';
import { Button } from '../ui/Button';
import { Input } from '../ui/Input';
import { Textarea } from '../ui/Textarea';
import { getMenu, hasCopiedMenu, menuInfo, removeCopiedMenu } from './foodMenu';
import { reviewMarker, suggestedBrief, type ReceptionistProfile } from './receptionistProfile';
import { readSettings, type Saved } from './receptionistSettings';

export function AokieBrief({ recheck, walkDeskId, profile, slug, settings, app, orders, foodOrders, connected, busy, setBusy }: {
  recheck: () => Promise<boolean>; app: App; walkDeskId?: string; orders?: string; foodOrders: boolean;
  profile: ReceptionistProfile; slug: string; settings: string; connected: boolean; busy: boolean; setBusy: (value: boolean) => void;
}) {
  const [brief, setBrief] = useState(() => suggestedBrief(profile));
  const [greeting, setGreeting] = useState('Thanks for calling. How can I help you today?');
  const [original, setOriginal] = useState<Saved | null>();
  const [error, setError] = useState('');
  const [status, setStatus] = useState('');
  const [info, setInfo] = useState('');
  const [menuNotice, setMenuNotice] = useState('');
  const preview = useRef<HTMLTextAreaElement>(null);
  useEffect(() => {
    if (menuNotice) preview.current?.scrollIntoView?.({ block: 'nearest' });
  }, [menuNotice]);
  const [pending, setPending] = useState<'menu' | 'settings'>();
  const [disableRouting, setDisableRouting] = useState(false);
  const target = orders && !disableRouting ? app.id : '';
  const changed = brief.trim() !== original?.instructions || greeting.trim() !== original?.greeting ||
    (orders && target !== original?.target) || (foodOrders && info !== original?.info);

  function clearNotice() {
    setMenuNotice('');
    setStatus('');
    setError('');
  }

  function removeMenu() {
    clearNotice();
    try {
      setInfo(removeCopiedMenu(info));
      setMenuNotice('Menu removed from this draft. Save to update Aokie.');
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Check the copied menu.');
    }
  }

  async function previewMenu() {
    setBusy(true);
    setPending('menu');
    clearNotice();
    try {
      const next = menuInfo(info, await getMenu(app.slug));
      setInfo(next);
      setMenuNotice('Check the menu and prices below before saving.');
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Cannot load menu.');
    } finally { setPending(undefined); setBusy(false); }
  }

  async function reviewOrSave() {
    if (busy || !connected) return;
    setBusy(true);
    setPending('settings');
    clearNotice();
    try {
      const current = await readSettings(slug, settings, app.id, orders);
      if (original === undefined) {
        setOriginal(current);
        setInfo(current?.info ?? '');
        setDisableRouting(false);
        if (((orders && current?.target) || walkDeskId || current?.instructions.startsWith('[FormLogic Appointments v1:')) && current?.instructions && brief === suggestedBrief(profile)) setBrief(current.instructions);
        if (current?.greeting && greeting === 'Thanks for calling. How can I help you today?') setGreeting(current.greeting);
        return;
      }
      if (original?.id !== current?.id || original?.instructions !== current?.instructions || original?.greeting !== current?.greeting ||
          original?.target !== current?.target || original?.active !== current?.active || original?.route !== current?.route ||
          (foodOrders && original?.info !== current?.info)) {
        setOriginal(undefined);
        throw new Error('The receptionist settings changed. Review the latest version before saving.');
      }
      // Check copies from previous sessions and those surrounded by freshly edited hours too.
      if (foodOrders && hasCopiedMenu(info) && !disableRouting && menuInfo(info, await getMenu(app.slug)) !== info) {
        throw new Error('The menu changed. Use the current menu again and review prices, or remove the copied menu.');
      }
      if ((current?.instructions.startsWith('[FormLogic Appointments v1:') || brief.includes('[FormLogic Appointments v1:')) &&
          brief.trim() !== current?.instructions) throw new Error('Use Automatic appointments to change or turn off this schedule.');
      if ((profile.mode === 'enquiry' || profile.mode === 'support') &&
          (!brief.trim().startsWith(reviewMarker) || /\[FormLogic (?:Appointments|Dog Walking) v1:/.test(brief))) {
        throw new Error('Keep the first line of the review brief and remove automatic booking instructions.');
      }
      if (walkDeskId) await validateWalkBrief(brief, walkDeskId, app.id, app.slug, current?.route);
      if (!await recheck()) return;
      const answers = { greeting: greeting.trim(), instructions: brief.trim(),
        ...(orders ? { order_app_id: target } : {}), ...(foodOrders ? { business_info: info } : {}) };
      const result = current
        ? await api.updateAppResponse(slug, settings, current.id, { answers })
        : await api.createAppResponse(slug, settings, { answers: {
          ...answers, call_route: 'oaiy', reply_mode: 'agent', active: 'yes', sms_enabled: 'no',
        }, idempotencyKey: 'receptionist-initial-' + settings });
      if (result.error || !result.data) throw new Error(result.error || 'Could not save this brief.');
      const check = await readSettings(slug, settings, app.id, orders);
      setOriginal(check);
      if (!check || check.instructions !== answers.instructions || check.greeting !== answers.greeting ||
          (orders && check.target !== target) || (foodOrders && check.info !== info)) {
        throw new Error('Could not verify these changes. Check Receptionist Settings before trying again.');
      }
      setStatus(check.active ? 'Saved in Aokie. To apply now, open Receptionist Settings and choose Save & apply now.'
        : 'Saved in Aokie. This record is still inactive.');
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Could not check Aokie. Try again.');
    } finally { setPending(undefined); setBusy(false); }
  }

  return <details className="group/brief rounded-xl border border-slate-200 dark:border-slate-700">
    <summary className="flex min-h-12 cursor-pointer list-none items-center gap-2 rounded-xl px-3 py-3 font-semibold text-slate-900 hover:bg-slate-50 focus-visible:outline-primary-500 dark:text-white dark:hover:bg-slate-800 [&::-webkit-details-marker]:hidden">
      <MessageSquareText className="size-4 shrink-0 text-primary-600 dark:text-primary-300" aria-hidden="true" />
      <span className="flex-1">{connected ? 'Configure greeting and brief' : 'Suggested receptionist brief'}</span>
      <ChevronDown className="size-4 shrink-0 transition-transform group-open/brief:rotate-180" aria-hidden="true" />
    </summary>
    <div className="space-y-4 px-3 pb-4 sm:px-4">
      <p className="text-slate-600 dark:text-slate-400">{connected
        ? 'Edit the draft, then check the existing Aokie settings before saving.'
        : 'Preview the suggested questions and copy them now, or share the forms to save them in Aokie.'}</p>
      <Input label="Spoken greeting" className="max-sm:text-base" maxLength={220} value={greeting} disabled={busy}
        hint={greeting.length > 220 ? 'Shorten the greeting to 220 characters.' : undefined}
        onChange={event => { setGreeting(event.target.value); clearNotice(); }} />
      {walkDeskId && original !== undefined && <section className="space-y-2 rounded-xl border border-slate-200 p-3 dark:border-slate-700">
        <h4 className="font-semibold text-slate-900 dark:text-white">Phone bookings</h4>
        <p>Set hours and enable phone bookings in Dog Walking first. Use the same time zone on the OAIY computer. Keep the owner’s Aokie desk open and paired. Aokie checks the schedule and books only after the caller confirms.</p>
        <div className="flex flex-wrap gap-2">
          <Button size="sm" variant="outline" disabled={busy} onClick={() => { clearNotice(); setBrief(automaticWalkBrief(walkDeskId, app.id)); }}>Use automatic bookings</Button>
          <Button size="sm" variant="outline" disabled={busy} onClick={() => { clearNotice(); setBrief(suggestedBrief(profile)); }}>Use requests only</Button>
        </div>
        <p className="text-xs text-slate-600 dark:text-slate-400">Requires Dog Walking 1.2, Receptionist 1.3.2 or later, and live walk support in both Aokie and OAIY.</p>
        <p className="text-xs text-slate-600 dark:text-slate-400">{walkDestination(brief, walkDeskId) === app.id
          ? 'Automatic booking draft. Keep the first two lines intact. Save and apply the brief to start.'
          : 'Choose a template to replace the draft below. Review it before saving.'}</p>
      </section>}
      <Textarea label="Instructions" className="max-sm:text-base" aria-label="Suggested receptionist brief" rows={6} value={brief} disabled={busy}
        hint={brief.length > 4000 ? 'Shorten these instructions to 4000 characters.' : undefined}
        maxLength={4000} onChange={event => { setBrief(event.target.value); clearNotice(); }} />

      {connected && original !== undefined && <>
        {original && <details className="rounded-lg bg-slate-50 px-3 dark:bg-slate-800">
          <summary className="cursor-pointer py-3 font-medium">Current greeting and brief in /{slug}</summary>
          <div className="max-h-48 overflow-y-auto whitespace-pre-wrap break-words pb-3">
            {original.greeting || 'Default greeting'}{'\n'}{original.instructions || 'Default instructions'}
          </div>
        </details>}

        {orders && <>
          <div className="space-y-2 border-t border-slate-200 pt-3 dark:border-slate-700">
            <h4 className="font-semibold text-slate-900 dark:text-white">Order requests</h4>
            <p>{disableRouting
              ? 'This restores appointment handling. Update the brief and remove any menu before reusing this receptionist.'
              : 'Saving routes orders to ' + app.name + ' (/' + app.slug + ') and stops appointment capture. Staff must approve each request.'}</p>
            {(original?.target || disableRouting) && <label className="flex min-h-10 cursor-pointer items-center gap-2">
              <input type="checkbox" className="size-4 shrink-0 accent-primary-600" disabled={busy} checked={disableRouting}
                onChange={e => { setDisableRouting(e.target.checked); clearNotice(); }} />
              Turn off order routing on save
            </label>}
          </div>
          {foodOrders && <div className="space-y-2 border-t border-slate-200 pt-3 dark:border-slate-700">
            <h4 className="flex items-center gap-2 font-semibold text-slate-900 dark:text-white">
              <Utensils className="size-4" aria-hidden="true" /> Pickup menu
            </h4>
            <p>Copy available dishes and prices into the details callers can hear. Update this copy after menu changes.</p>
            <div className="flex flex-wrap gap-2">
              <Button size="sm" variant="outline" disabled={busy} isLoading={pending === 'menu'} onClick={() => void previewMenu()}>Use current menu</Button>
              {hasCopiedMenu(info) && <Button size="sm" variant="ghost" disabled={busy} onClick={removeMenu}>Remove copied menu</Button>}
            </div>
            {menuNotice && <p role="status" className="font-medium text-primary-700 dark:text-primary-300">{menuNotice}</p>}
            <Textarea ref={preview} label="Business information" className="scroll-my-10 max-sm:text-base" rows={6} maxLength={4000} disabled={busy} value={info}
              hint={info.length + ' / 4000 characters'}
              onChange={e => { setInfo(e.target.value); clearNotice(); }} />
          </div>}
        </>}

        {original?.active === false && <p className="rounded-lg bg-amber-50 p-3 text-amber-900 dark:bg-amber-400/10 dark:text-amber-200">
          This settings record is inactive. Review it in Receptionist Settings before taking calls.
        </p>}
        {original?.route && original.route !== 'oaiy' && <p>Saving preserves your existing call route. To use OAIY, select it in Receptionist Settings.</p>}
        <p className="text-slate-600 dark:text-slate-400">{!original
          ? 'This creates the first settings in /' + slug + ' using OAIY. Outbound SMS starts off.'
          : changed ? 'This will replace the reviewed fields for everyone using this receptionist.' : 'The saved settings already match.'}
          {changed && original?.active !== false && ' Active settings can apply on the next incoming call.'}
        </p>
      </>}

      <div className="flex flex-wrap items-center gap-2">
        {connected && <Button size="sm" isLoading={pending === 'settings'} disabled={busy || !brief.trim() || greeting.length > 220 || brief.length > 4000 || (foodOrders && info.length > 4000) || !changed}
          onClick={() => void reviewOrSave()}>
          {original === undefined ? 'Review Aokie settings' : original ? orders ? 'Save reviewed settings' : 'Replace greeting and brief' : 'Save to Aokie'}
        </Button>}
        <Button size="sm" variant="secondary" disabled={busy || !brief.trim()} leftIcon={<Copy className="size-4" aria-hidden="true" />}
          onClick={async () => {
            clearNotice();
            if (await copyToClipboard(brief)) setStatus('Copied');
            else setError('Select the text and copy it manually.');
          }}>Copy brief</Button>
      </div>
      {status && <p role="status" className="flex gap-2 text-emerald-800 dark:text-emerald-300"><Check className="mt-0.5 size-4 shrink-0" aria-hidden="true" />{status}</p>}
      {error && <p role="alert" className="rounded-lg bg-red-50 p-3 text-red-800 dark:bg-red-500/10 dark:text-red-300">{error}</p>}
    </div>
  </details>;
}
