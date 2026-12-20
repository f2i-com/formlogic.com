import { api } from '../../lib/api';

export type Saved = {
  id: string; instructions: string; greeting: string; info: string; target: string;
  active: boolean; route: string;
};

async function checkOrderForms(slug: string, settings: string, orders: string) {
  const checks = [[settings, 'order_app_id'], [orders, 'order_items']];
  await Promise.all(checks.map(async ([id, required]) => {
    const { data } = await api.getAppForm(slug, id);
    const form = data?.form as { fields?: { id: string }[] } | undefined;
    if (!form?.fields?.some(field => field.id === required)) {
      throw new Error('Order routing needs the Aokie Receptionist 1.3 forms and flows. Check access or upgrade the starter first.');
    }
  }));
}

export async function readSettings(slug: string, form: string, target: string, orders?: string): Promise<Saved | null> {
  if (orders) await checkOrderForms(slug, form, orders);
  const { data, error } = await api.getAppResponses(slug, form, { limit: 2 });
  if (error || !data || data.scope !== 'all') throw new Error(error || 'Could not check all settings. Open Receptionist Settings to review them.');
  if (data.responses.length > 1) throw new Error('There are multiple settings records. Review them in Aokie first.');
  if (!data.responses.length) return null;
  const row = data.responses[0] as { id?: string; answers?: Record<string, unknown> };
  if (!row?.id || !row.answers) throw new Error('Could not read the saved brief.');
  const linked = String(row.answers.order_app_id ?? '').trim();
  if (linked && (!orders || linked !== target)) {
    throw new Error('This receptionist takes orders for another app. Choose a dedicated receptionist for this business.');
  }
  const appointmentTarget = /^\[(?:Appointment app|Dog Walking app): ([a-f0-9-]{36})\]$/m.exec(String(row.answers.instructions ?? ''))?.[1];
  if (appointmentTarget && target && (appointmentTarget !== target || !!orders)) {
    throw new Error('This receptionist takes appointments for another business. Use its own dedicated receptionist.');
  }
  return { id: row.id, instructions: String(row.answers.instructions ?? ''), greeting: String(row.answers.greeting ?? ''),
    info: String(row.answers.business_info ?? ''), target: linked,
    active: row.answers.active !== 'no', route: String(row.answers.call_route ?? '').trim() };
}
