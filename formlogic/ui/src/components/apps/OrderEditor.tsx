import { useState } from 'react';
import { ChefHat, CircleCheck, Clock3, Minus, Plus, ReceiptText, RefreshCw, Trash2 } from 'lucide-react';
import { Input } from '../ui/Input';
import { Button } from '../ui/Button';
import { Textarea } from '../ui/Textarea';
import { CallNotes, ReviewMessage } from './RequestReview';
import { requestTime } from './useReviewExit';
import { getMenu, money, type Dish } from './foodMenu';
import { blank, validQty, type priceLines, type FoodRequest, type Line, type SavedTicket } from './foodTicket';

const title = 'flex items-center gap-2 text-base font-semibold tracking-tight text-slate-900 dark:text-white';
const icon = 'size-4 text-primary-600 dark:text-primary-300';
const input = 'min-h-11 min-w-0 max-sm:text-base';
const subtle = 'text-sm text-slate-600 dark:text-slate-400';

function MenuLine({ line, index, menu, selected, change, remove }: {
  line: Line; index: number; menu: Dish[]; selected?: Dish; change: (patch: Partial<Line>) => void; remove: () => void;
}) {
  const q = Number(line.quantity);
  const position = index + 1;
  const step = 'inline-flex min-h-10 w-10 items-center justify-center hover:bg-slate-100 disabled:opacity-30 dark:hover:bg-slate-700';
  return <div className="grid min-w-0 gap-x-3 gap-y-1.5 py-2.5 sm:grid-cols-[minmax(0,1fr)_auto]">
    <div className="flex items-center justify-between gap-2 sm:col-span-2">
      <label className="min-w-0 flex-1 font-medium" htmlFor={'dish-' + index}>
        <span className="sr-only">Dish {position} </span>
        {line.requested ? <><span className="text-slate-500 dark:text-slate-400">Requested </span>{line.requested}</> : 'Menu item'}
      </label>
      {selected && validQty(line.quantity) && <strong className="shrink-0 tabular-nums text-slate-900 dark:text-slate-100">{money(selected.price_cents * q)}</strong>}
      <button type="button" className="inline-flex min-h-9 min-w-10 items-center justify-center rounded-lg text-slate-500 hover:bg-red-50 hover:text-red-700 dark:text-slate-400 dark:hover:bg-red-950 dark:hover:text-red-300"
        aria-label={'Remove dish ' + position} title="Remove dish" onClick={remove}><Trash2 className="size-4" /></button>
    </div>
    <select id={'dish-' + index} required className="block min-h-11 w-full min-w-0 rounded-lg border border-slate-300 bg-white px-2 text-base dark:border-slate-600 dark:bg-slate-900 sm:text-sm"
      value={line.item || ''} onChange={e => change({ item: Number(e.target.value) })}>
      <option value="">Choose a dish</option>
      {menu.map(d => <option key={d.id} value={d.id}>{d.name} · {money(d.price_cents)}</option>)}
    </select>
    <div className="flex flex-wrap items-center justify-between gap-2">
      <div className="flex items-center overflow-hidden rounded-lg border border-slate-300 bg-white text-slate-800 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100">
        <button className={step} type="button" disabled={q <= 1} aria-label={'Decrease quantity ' + position} onClick={() => change({ quantity: String(q - 1) })}><Minus className="size-4" /></button>
        <input type="text" required inputMode="numeric" maxLength={2} pattern="[1-9]|[1-4][0-9]|50" aria-label={'Quantity ' + position}
          className="h-10 w-11 min-w-0 border-x border-slate-200 bg-transparent text-center text-base font-semibold tabular-nums focus:outline-offset-[-2px] dark:border-slate-600"
          value={line.quantity} onChange={e => { if (/^\d{0,2}$/.test(e.target.value)) change({ quantity: e.target.value }); }} />
        <button className={step} type="button" disabled={q >= 50} aria-label={'Increase quantity ' + position} onClick={() => change({ quantity: String(q + 1) })}><Plus className="size-4" /></button>
      </div>
    </div>
    {(!selected || !validQty(line.quantity)) && <span className="text-sm text-amber-800 dark:text-amber-300 sm:col-span-2">
      {selected ? 'Enter a quantity from 1 to 50' : 'Match to the live menu'}
    </span>}
  </div>;
}

type EditorProps = {
  row: FoodRequest; related: SavedTicket | null; orders: string; slug: string; lines: Line[]; menu: Dish[]; prices: ReturnType<typeof priceLines>;
  update: (lines: Line[], menu?: Dish[]) => void; edit: () => void; busy: boolean;
  approved: boolean; approve: (next: boolean) => void; refreshing: boolean; setRefreshing: (next: boolean) => void;
};

export function OrderEditor({ row, related, orders, slug, lines, menu, prices, update, edit, busy, approved, approve, refreshing, setRefreshing }: EditorProps) {
  const [menuStatus, setMenuStatus] = useState('');
  const [menuError, setMenuError] = useState('');
  const a = row.answers;
  const { matched, valid, duplicate, total } = prices;

  async function refreshMenu() {
    if (busy || refreshing) return;
    setRefreshing(true);
    approve(false);
    setMenuError('');
    setMenuStatus('');
    try {
      const latest = await getMenu(slug);
      let changed = false;
      const next = lines.map((line, i) => {
        const dish = latest.find(item => item.id === line.item);
        const previous = matched[i];
        if (!previous) return line;
        if (!dish || dish.name !== previous.name) {
          changed = true;
          return { ...line, item: 0, requested: line.requested || previous.name };
        }
        if (previous.price_cents !== dish.price_cents) changed = true;
        return line;
      });
      update(next, latest);
      setMenuStatus(changed ? 'Menu changed. Review each dish and the new total.' : 'Menu refreshed. Your entries are still here.');
    } catch {
      setMenuError('Could not refresh the menu. Your edits are still here.');
    } finally { setRefreshing(false); }
  }

  return <div className="grid min-w-0 gap-5 md:grid-cols-[minmax(0,0.95fr)_minmax(0,1.05fr)] md:gap-7">
    <div className="min-w-0 space-y-4">
      {related && <section role="alert" className="space-y-1 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-amber-950 dark:border-amber-600/60 dark:bg-amber-400/10 dark:text-amber-100">
        <h3 className="font-semibold">Possible repeat order · Ticket #{related.id}</h3>
        <p>Same callback number · {requestTime(related.pickup_date, related.pickup_time)}.</p>
        <p className="font-medium">{related.lines.map(l => l.quantity + ' × ' + l.item_name).join(' · ')} · {money(related.total_cents)}</p>
        <p>Check with the caller before sending a separate order.</p>
      </section>}
      <CallNotes base={'/app/' + encodeURIComponent(slug)} form={orders} callId={a.call_id} notes={a.notes} />
      <fieldset className="min-w-0 space-y-3" disabled={busy || refreshing} onChange={edit}>
        <legend className={title}><Clock3 className={icon} aria-hidden />Pickup details</legend>
        <div className="grid gap-3 min-[380px]:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)]">
          <Input className={input} label="Pickup day" name="pickup_date" required type="date" defaultValue={a.pickup_date} />
          <Input className={input} label="Local time" name="pickup_time" required type="time" defaultValue={a.pickup_time.slice(0, 5)} />
        </div>
        <Input className={input} label="Customer name" name="client_name" required maxLength={100} defaultValue={a.caller_name} />
        <Input className={input} label="Callback number" name="phone" required type="tel" maxLength={32} defaultValue={a.phone}
          hint="Verify the callback number with the caller." />
      </fieldset>
    </div>
    <div className="min-w-0 space-y-4">
      <fieldset className="min-w-0" disabled={busy || refreshing}>
        <legend className="sr-only">Dishes and quantities</legend>
        <div className="flex flex-wrap items-center justify-between gap-1">
          <h3 className={title}><ChefHat className={icon} aria-hidden />Kitchen ticket</h3>
          <Button type="button" size="sm" variant="ghost" isLoading={refreshing} leftIcon={<RefreshCw className="size-4" aria-hidden />} onClick={() => void refreshMenu()}>Refresh menu</Button>
        </div>
        {menuError && <ReviewMessage error>{menuError}</ReviewMessage>}
        {menuStatus && <p role="status" className="mt-2 font-medium">{menuStatus}</p>}
        {!menu.length && <p className="mt-2">Make dishes available in Food Orders, then refresh the menu.</p>}
        <div className="divide-y divide-slate-200 dark:divide-slate-700">
          {lines.map((line, i) => <MenuLine key={i} line={line} index={i} menu={menu} selected={matched[i]}
            change={patch => update(lines.map((item, j) => i === j ? { ...item, ...patch } : item))}
            remove={() => update(lines.filter((_, j) => j !== i))} />)}
        </div>
        {duplicate && <p role="alert" className="mb-3 font-medium text-amber-800 dark:text-amber-300">Combine quantities for the same dish before continuing.</p>}
        <div className="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 pt-3 dark:border-slate-700">
          <Button type="button" size="sm" variant="secondary" leftIcon={<Plus className="size-4" aria-hidden />} disabled={lines.length >= 30 || !menu.length} onClick={() => update([...lines, blank])}>Add dish</Button>
          <strong aria-live="polite" className="text-base tabular-nums text-slate-900 dark:text-white">{valid ? 'Total ' + money(total) : 'Check dishes'}</strong>
        </div>
      </fieldset>
      <Textarea className="max-sm:text-base" label="Kitchen instructions" name="notes" rows={2} maxLength={600} disabled={busy || refreshing}
        onChange={edit} hint="Only your instructions go to the kitchen. The call notes stay in Aokie." placeholder="Enter confirmed changes and dietary requests" />
      <label className="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-3 has-checked:border-primary-400 has-checked:bg-primary-50 dark:border-slate-700 dark:has-checked:bg-primary-950/50">
        <input type="checkbox" className="mt-0.5 size-5 shrink-0 accent-primary-600" disabled={busy || refreshing || !valid} checked={approved} onChange={e => approve(e.target.checked)} />
        <span>{related && <strong>I verified this is separate from ticket #{related.id}. </strong>}
          I checked the dishes, changes, dietary requests, price and pickup time with the caller and kitchen.
        </span>
      </label>
    </div>
  </div>;
}

export function SavedTicketReview({ ticket }: { ticket: SavedTicket }) {
  return <div className="space-y-4">
    <div className="flex items-center justify-between gap-2">
      <h3 className={title}><ReceiptText className={icon} aria-hidden />Kitchen ticket #{ticket.id}</h3>
      <span className="rounded-full bg-slate-100 px-3 py-1 font-medium capitalize dark:bg-slate-800">{ticket.status}</span>
    </div>
    <p>{ticket.client_name} · {ticket.phone}<br />{requestTime(ticket.pickup_date, ticket.pickup_time)}</p>
    <ul className="divide-y divide-slate-200 border-y border-slate-200 dark:divide-slate-700 dark:border-slate-700">
      {ticket.lines.map((line, index) => <li key={index} className="flex justify-between gap-3 py-3">
        <span>{line.quantity} × {line.item_name}</span><span className="tabular-nums">{money(line.price_cents * line.quantity)}</span>
      </li>)}
    </ul>
    {ticket.notes && <p className="whitespace-pre-wrap">{ticket.notes}</p>}
    <p className="text-right text-lg font-semibold">Total {money(ticket.total_cents)}</p>
    {ticket.status === 'cancelled' ? <ReviewMessage error>This ticket was cancelled. Review the request in Orders before contacting the caller.</ReviewMessage> :
      <p className={'flex gap-2 ' + subtle}><CircleCheck className="mt-0.5 size-4 shrink-0 text-emerald-600" aria-hidden />
        This call already has a kitchen ticket. Update the pending Aokie request with this total and pickup time. The kitchen will receive no new ticket.</p>}
  </div>;
}
