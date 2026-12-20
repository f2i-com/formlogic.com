import { useEffect, useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { ArrowUpRight, ChevronLeft, ChefHat, ReceiptText } from 'lucide-react';
import { api } from '../../lib/api';
import type { App } from '../../types/app';
import { Button } from '../ui/Button';
import { Modal } from '../ui/Modal';
import { getMenu, kitchen, money, type Dish } from './foodMenu';
import {
  findTicket, foodRequest, priceLines, relatedTicket, suggestedLines, unchangedOrder,
  type FoodRequest, type Line, type SavedTicket,
} from './foodTicket';
import { supportsSourceLookup } from './receptionistForms';
import { OrderEditor, SavedTicketReview } from './OrderEditor';
import { RequestList, RequestRow, ReviewMessage } from './RequestReview';
import { requestTime, useReviewExit } from './useReviewExit';

const pageSize = 20;
type Props = {
  app: Pick<App, 'id' | 'slug' | 'name'>;
  orders: string;
  manifest?: string;
  onClose: () => void;
  inKitchen?: boolean;
  pendingKey?: string;
  onConfirmed?: () => void;
};

export function FoodOrderRequests({ app, orders, manifest, onClose, inKitchen, pendingKey, onConfirmed }: Props) {
  const [rows, setRows] = useState<FoodRequest[]>([]);
  const [selected, setSelected] = useState<FoodRequest>();
  const [menu, setMenu] = useState<Dish[]>([]);
  const [lines, setLines] = useState<Line[]>([]);
  const [page, setPage] = useState({ offset: 0 });
  const [more, setMore] = useState(false);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [refreshing, setRefreshing] = useState(false);
  const [approved, setApproved] = useState(false);
  const [notice, setNotice] = useState('');
  // A failed inbox refresh must not hide the fact a kitchen ticket was saved.
  const [unconfirmed, setUnconfirmed] = useState<Record<string, number>>({});
  const [error, setError] = useState('');
  const [ticket, setTicket] = useState<SavedTicket | null>(null);
  const [related, setRelated] = useState<SavedTicket | null>(null);
  const [pendingCheck, setPendingCheck] = useState(false);
  const base = '/app/' + encodeURIComponent(app.slug);
  const canRecover = supportsSourceLookup(manifest, 'food-orders');
  const prices = priceLines(lines, menu);
  const { valid, total, matched } = prices;
  const exit = useReviewExit(onClose, () => refresh(page.offset), busy || refreshing);

  // Refresh an open inbox on arrivals but never replace the menu under a staff edit.
  const inspecting = !!selected;
  useEffect(() => {
    if (inspecting) return;
    let active = true;
    const query = { answersEq: { status: 'new', source: 'call', order_app_id: app.id }, limit: pageSize + 1, offset: page.offset };
    void Promise.all([api.getAppResponses(app.slug, orders, query), getMenu(app.slug)])
      .then(([{ data, error }, dishes]) => {
        if (!active) return;
        if (!data || error) throw new Error(error || 'Could not read pending orders.');
        setRows(data.responses.slice(0, pageSize).map(row => foodRequest(row, app.id)).filter((r): r is FoodRequest => !!r));
        setMore(data.responses.length > pageSize);
        setMenu(dishes);
      }).catch(err => { if (active) setError(err.message || 'Could not load requests and menu.'); })
      .finally(() => { if (active) setLoading(false); });
    return () => { active = false; };
  }, [app.id, app.slug, orders, page, pendingKey, inspecting]);

  function refresh(offset: number) {
    setSelected(undefined);
    setTicket(null);
    setRelated(null);
    setRows([]);
    setMore(false);
    setError('');
    setLoading(true);
    setPage({ offset });
  }

  async function review(row: FoodRequest) {
    if (busy) return;
    setSelected(row);
    setApproved(false);
    setError('');
    setNotice('');
    setLines(suggestedLines(row.answers.order_items, menu));
    if (!canRecover) return;
    setBusy(true);
    setPendingCheck(true);
    try {
      const a = row.answers;
      const existing = await findTicket(app.slug, a.call_id);
      setTicket(existing);
      if (!existing) setRelated(await relatedTicket(app, orders, a.call_id, a.phone, a.pickup_date, a.pickup_time.slice(0, 5)));
      setPendingCheck(false);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Could not check for a kitchen ticket.');
    } finally { setBusy(false); }
  }

  async function confirm(row: FoodRequest, id: number, cents: number, day: string, time: string) {
    if (!await unchangedOrder(app, orders, row)) throw new Error();
    const saved = await api.updateAppResponse(app.slug, orders, row.id, {
      answers: { status: 'confirmed', total: cents / 100, pickup_date: day, pickup_time: time },
    });
    if (!saved.data || saved.error) throw new Error();
    setUnconfirmed(current => {
      const next = { ...current };
      delete next[row.id];
      return next;
    });
    onConfirmed?.();
    exit.reset();
    setNotice('Kitchen ticket #' + id + ' confirmed for ' + money(cents) + '. Let the caller know. No payment or message was sent.');
    refresh(0);
  }

  async function reconcile() {
    if (!ticket || !selected || busy || ticket.status === 'cancelled') return;
    setBusy(true);
    setError('');
    try {
      const current = await findTicket(app.slug, selected.answers.call_id);
      if (!current || current.id !== ticket.id || current.version !== ticket.version || current.status !== ticket.status) {
        if (current) setTicket(current);
        setError('The kitchen ticket changed. Check the latest details before updating Aokie.');
        return;
      }
      await confirm(selected, current.id, current.total_cents, current.pickup_date, current.pickup_time);
    } catch {
      setError('Could not update Aokie. Refresh and check both records. No new ticket was sent.');
    } finally { setBusy(false); }
  }

  function edit() {
    setApproved(false);
    setError('');
    exit.edit();
  }

  async function accept(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!selected || busy || refreshing || ticket || pendingCheck || !approved || !valid || exit.prompt) return;
    const values = Object.fromEntries(new FormData(event.currentTarget));
    const body = { ...values, source_id: selected.answers.call_id,
      lines: lines.map((line, i) => ({ item_id: line.item, quantity: Number(line.quantity),
        item_name: matched[i]!.name, price_cents: matched[i]!.price_cents })) };
    setBusy(true);
    setError('');
    let stored = 0;
    try {
      if (!await unchangedOrder(app, orders, selected)) throw new Error('This request may have changed. Go back and review it again.');
      if (canRecover) {
        const other = await relatedTicket(app, orders, selected.answers.call_id, String(values.phone),
          String(values.pickup_date), String(values.pickup_time));
        if (other && (other.id !== related?.id || other.version !== related.version)) {
          setRelated(other);
          setError('Another ticket matches this pickup. Check ticket #' + other.id + ' before confirming a separate order.');
          return;
        }
      }
      const result = await kitchen(app.slug, body);
      if (result?.ok !== true || !result.id || result.total_cents !== total) throw new Error('Check the kitchen ticket before retrying.');
      stored = result.id;
      await confirm(selected, stored, total, String(values.pickup_date), String(values.pickup_time));
    } catch (err) {
      if (stored) {
        exit.reset();
        setSelected(undefined);
        const id = stored;
        setUnconfirmed(current => ({ ...current, [selected.id]: id }));
      } else setError(err instanceof Error && !(err instanceof SyntaxError) ? err.message : 'Check the kitchen before retrying.');
    } finally { setBusy(false); setApproved(false); }
  }

  const editing = !!selected && !pendingCheck && !ticket;
  return <Modal isOpen title={selected ? ticket ? 'Existing kitchen ticket' : 'Review pickup order' : 'Review food orders'}
    description={editing && valid ? app.name + ' · ' + money(total) : app.name} onClose={exit.close} size={editing ? 'full' : 'xl'} showCloseButton={!busy && !refreshing}
    footer={exit.prompt || <div className="flex flex-wrap items-center justify-between gap-2">
      {selected && error && <div className="max-h-[20dvh] w-full overflow-auto [overflow-wrap:anywhere]"><ReviewMessage error>{error}</ReviewMessage></div>}
      {!selected && !inKitchen && <Link className="inline-flex min-h-10 items-center gap-1 text-sm font-medium text-primary-700 hover:underline dark:text-primary-300"
        to={base} target="_blank" rel="noopener noreferrer">Open kitchen <ArrowUpRight className="size-4" aria-hidden /></Link>}
      <Button variant="outline" leftIcon={selected ? <ChevronLeft className="size-4" /> : undefined} disabled={busy || refreshing}
        onClick={selected ? exit.back : exit.close}>{selected ? 'Back' : 'Close'}</Button>
      {ticket && ticket.status !== 'cancelled' && <Button isLoading={busy} onClick={() => void reconcile()}
        leftIcon={<ReceiptText className="size-4" aria-hidden />}>Update Aokie only</Button>}
      {editing && <Button form="food-ticket" type="submit" disabled={!valid || !approved || refreshing} isLoading={busy}
        leftIcon={<ChefHat className="size-4" aria-hidden />}>Send to kitchen</Button>}
    </div>}>
    <div className="space-y-4 p-4 text-sm leading-5 text-slate-700 [overflow-wrap:anywhere] dark:text-slate-300 sm:p-6">
      {notice && <ReviewMessage>{notice}</ReviewMessage>}
      {!selected && Object.entries(unconfirmed).map(([row, id]) => <ReviewMessage key={row} error>
        Ticket #{id} saved in Food Orders. {canRecover
          ? 'Review the order again to reconcile Aokie without sending a second ticket.'
          : 'Check the Aokie order and reconcile its status before contacting the caller.'}
      </ReviewMessage>)}
      {loading ? <p role="status">Checking orders and menu…</p> : selected ? pendingCheck ?
        busy ? <p role="status">Checking the kitchen for an existing ticket…</p> :
          <Button variant="outline" onClick={() => void review(selected)}>Retry check</Button>
        : ticket ? <>
          <SavedTicketReview ticket={ticket} />
          <details className="rounded-lg bg-slate-100 px-3 dark:bg-slate-800">
            <summary className="cursor-pointer py-3 font-medium">Compare with the original request</summary>
            <p>{selected.answers.caller_name} · {requestTime(selected.answers.pickup_date, selected.answers.pickup_time)}</p>
            <p className="whitespace-pre-wrap py-3">{selected.answers.notes || 'No notes recorded.'}</p>
          </details>
          <div className="flex flex-wrap gap-x-4 text-primary-700 dark:text-primary-300">
            <Link className="inline-flex min-h-10 items-center gap-1 font-medium hover:underline"
              to={base} target="_blank" rel="noopener noreferrer">Open kitchen <ArrowUpRight className="size-4" aria-hidden /></Link>
            <Link className="inline-flex min-h-10 items-center gap-1 font-medium hover:underline"
              to={base + '/form/' + encodeURIComponent(orders) + '/responses/' + encodeURIComponent(selected.id)}
              target="_blank" rel="noopener noreferrer">Order record <ArrowUpRight className="size-4" aria-hidden /></Link>
          </div>
        </> :
          <form id="food-ticket" onSubmit={accept}>
            <OrderEditor row={selected} related={related} orders={orders} slug={app.slug} lines={lines} menu={menu} prices={prices}
              busy={busy} approved={approved} approve={setApproved} refreshing={refreshing} setRefreshing={setRefreshing} edit={edit}
              update={(next, latest) => {
                setLines(next);
                if (latest) setMenu(latest);
                edit();
              }} />
          </form>
        : <>
          {!menu.length && !error && <p>Make dishes available in Food Orders to accept new requests.</p>}
          <RequestList heading="Pending pickups" more={more} pageSize={pageSize} offset={page.offset} refresh={refresh}
            empty={!rows.length && !error ? 'No pending phone orders on this page.' : ''}>
            {rows.map(row => {
              if (!canRecover && unconfirmed[row.id]) return null;
              const a = row.answers;
              const requested = suggestedLines(a.order_items, menu);
              const estimate = priceLines(requested, menu);
              const summary = requested.filter(line => line.requested)
                .map(line => (line.quantity || '?') + ' × ' + line.requested).join(' · ');
              return <RequestRow key={row.id} name={a.caller_name || a.phone} schedule={requestTime(a.pickup_date, a.pickup_time)}
                summary={summary || 'Verify items with the caller'}>
                <div className="flex flex-wrap items-center gap-2 sm:flex-col sm:items-end">
                  <span className={'rounded-md px-2 py-1 text-xs font-semibold tabular-nums ' + (estimate.valid
                    ? 'bg-emerald-50 text-emerald-800 dark:bg-emerald-400/10 dark:text-emerald-200'
                    : 'bg-amber-50 text-amber-900 dark:bg-amber-400/10 dark:text-amber-200')}>
                    {estimate.valid ? 'Menu estimate ' + money(estimate.total) : 'Check menu match'}
                  </span>
                  <Button variant="secondary" disabled={!canRecover && !menu.length} onClick={() => void review(row)}>Review order</Button>
                </div>
              </RequestRow>;
            })}
          </RequestList>
        </>}
      {!selected && error && <ReviewMessage error>{error}</ReviewMessage>}
    </div>
  </Modal>;
}
