import { renderToStaticMarkup } from 'react-dom/server';
import { expect, it } from 'vitest';
import { ServiceDue } from './ServiceDue';

it.each([
  [0,'Due today'], [1,'Due in 1 day'], [-1,'1 day overdue'], [8,'Due in 8 days'], [-14,'14 days overdue'],
] as const)('shows the server-computed local day offset %i without a send action',(days,label)=>{
  const html=renderToStaticMarkup(<ServiceDue due={{date:'2027-02-01',days}} agreement="AGR-1" zone="Australia/Sydney"/>);
  expect(html).toContain(label);
  expect(html).toContain('AGR-1');
  expect(html).toContain('No customer notice');
  expect(html).not.toContain('<button');
});
