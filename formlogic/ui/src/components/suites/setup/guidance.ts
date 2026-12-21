import type { Description } from './client';

interface Guide {
  source: string;
  target?: string;
  advice: string;
}

const time = (source: string, description: string): Guide => ({
  source, target: 'Draft weekly timesheet',
  advice: description + ' Choose a draft week with no entry on the day worked. Have the signed time approval ready.',
});
const custody = (source: string, advice: string): Guide => ({ source, target: 'Outstanding return item', advice });

// Names here reflect the eligible native rows, which can differ from the proposed business action.
const guides: Record<string, Guide> = {
  C026: time('Completed electrical visit', 'Check the electrician, licence and approved work interval.'),
  C356: time('Factory work log', 'Match the operation, order and time recorded for the batch.'),
  C388: time('Visit time entry', 'Check the worker, approved visit and local day.'),
  C389: time('Interpreter time entry', 'Check the interpreter and work duration against the signed record.'),
  C402: time('Signed apprentice entry', 'Check the approved work and the current supervisor sign-off.'),
  C036: { source: 'Completed cleaning visit', target: 'Recorded hours entry',
    advice: 'Match one cleaned section to the crew lead’s approved time. Exclude any waiting time.' },
  C127: { source: 'Reserved build option', target: 'Draft quote option',
    advice: 'Check the full approved specification, reserved stock, prices and quantities. Choose an unselected option on the current quote.' },
  C168: { source: 'Approved standby review', target: 'Dayworks docket',
    advice: 'Match one verified event to an unclaimed docket under the correct contract and hourly rate.' },
  C440: { source: 'Completed delivery', target: 'Recorded expense',
    advice: 'Check the supplier invoice line, furniture delivery and expense. Use a complete, undamaged delivery.' },
  C088: { source: 'Returned key', target: 'Recorded receipt',
    advice: 'Match the intact key and the returning staff member to one receipt on the same local day.' },
  C285: custody('Uniform issue', 'Check the employee and uniform variant. Subtract items already returned or exchanged.'),
  C434: custody('Issued accessory', 'Match the worker and device. Count only the accessories still outstanding.'),
  C444: custody('Hardware confirmation', 'Verify the physical asset tag on the completed assignment. Desk confirmations do not qualify.'),
  C218: { source: 'Signed work decision', target: 'Assessment evidence',
    advice: 'Check the latest apprentice sign-off and the corresponding reviewed workplace observation.' },
  C220: { source: 'Issued certificate', target: 'Assessment evidence',
    advice: 'Verify the original certificate and the time of issue against the current assessment.' },
  C282: { source: 'Open induction action', target: 'Assigned induction task',
    advice: 'Check the starter, responsible person and due date against the active mentoring arrangement.' },
  C442: { source: 'Open staffing request', target: 'Active role requirement',
    advice: 'Use an approved role and skill publication. A job title alone cannot establish the requirement.' },
  C447: { source: 'Published coverage minimum', target: 'Unfilled request',
    advice: 'Check the published roster, site, shift and role. Reconcile assignments, absences and any existing requests first.' },
  C145: { source: 'Horse departure', target: 'Arrival move',
    advice: 'Verify the keeper, animal, chip and both locations against the signed transfer.' },
  C165: { source: 'Dispatched sample', target: 'Courier handover',
    advice: 'Use the original seal record and a single-sample manifest. Verify the container and custody times.' },
  C075: { source: 'Reserved van load',
    advice: 'Use the route in the approved dispatch instruction. Verify the full pane quantity before recording it.' },
  C176: { source: 'Sample receipt',
    advice: 'Check the receipt, all containers, the exact plot and measured receipt time. Laboratory results stay private.' },
  C253: { source: 'Approved image selection',
    advice: 'Check the client’s approval, image usage rights, print size and number of prints.' },
  C260: { source: 'Delivered manuscript',
    advice: 'Review the final manuscript manifest, edition and proof against the signed print authorisation.' },
  C281: { source: 'Submitted tender requirement',
    advice: 'Have the signed award, submitted pack and binding delivery date for this requirement ready.' },
};

export function guideFor(route: string) {
  return Object.hasOwn(guides, route) ? guides[route] : undefined;
}

export function matchesRoute(info: Description, route: string) {
  const guide = guideFor(route);
  return !!guide && info.route === route &&
    info.kind === (!guide.target ? 'authority' : route === 'C442' ? 'lookup' : 'review') &&
    info.finance === ['C036', 'C127', 'C168', 'C440'].includes(route);
}
