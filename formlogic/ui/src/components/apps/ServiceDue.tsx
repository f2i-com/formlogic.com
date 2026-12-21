type Props = { due: {date:string; days:number}; agreement:string; zone?:string };

export function ServiceDue({due,agreement,zone}:Props) {
  const amount=Math.abs(due.days);
  const days=amount+' '+(amount===1?'day':'days');
  const label=due.days===0?'Due today':due.days<0?days+' overdue':'Due in '+days;
  const tone=due.days<=0
    ? 'border-amber-300 bg-amber-50 text-amber-950 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100'
    : 'border-slate-200 bg-slate-50 dark:border-slate-600 dark:bg-slate-800';
  return <section className={'space-y-1 rounded-lg border p-3 '+tone}>
    <h5 className="font-semibold">Service reminder · {label}</h5>
    <p>Agreement {agreement} · <time dateTime={due.date}>{due.date}</time> {zone}</p>
    <p className="text-sm">Visible here while the link and service record are current. No customer notice has been scheduled or sent.</p>
  </section>;
}
