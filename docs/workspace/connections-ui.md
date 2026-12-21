# Workspace connection UI checks

On 21 December 2026 the wizard and reconciliation checks used the actual `WorkspaceConnections.tsx`, `workspaceModel.ts`, production stylesheet and report renderer with fictional Granite Ridge records. The loopback browser harness substitutes the API and metrics modules, rejects external requests and uses its own Vite server. No business was enrolled, commands executed against real data or metrics sent. These checks cover the component in isolation. Authentication, business authority, persistent delivery and site integration need their separate backend or full-stack tests.

## Reproduce

From `formlogic/ui` with the locked dependencies and Playwright Chromium available, run these commands.

```sh
node node_modules/vitest/vitest.mjs run src/components/apps/WorkspaceConnections.test.tsx
node node_modules/eslint/bin/eslint.js scripts/workspace-ui src/components/apps/WorkspaceConnections.test.tsx
node node_modules/typescript/bin/tsc -p tsconfig.test.json --pretty false
node scripts/workspace-ui/check.mjs
```

Add `--capture` to the last command to refresh the four local PNGs. Fixtures, entry point and browser checks are in `formlogic/ui/scripts/workspace-ui/`. This test harness stays outside the production app and needs no database.

## Results

- Fifteen component and model cases cover unavailable or disabled deployments, stale responses, paused links, cross-site and cross-business exclusions, consent reset, member changes, pagination retry, rejected previews, read-only permissions, approval separate from delivery, permission withdrawal, reversals, integer kilograms and CSV escaping.
- Chromium passed at 360, 390, 768 and 1440 CSS pixels. The wizard, review and reconciliation sections caused no document overflow. The run checks named controls, Tab, Enter, arrow selection, preview focus, Space to consent, Escape and focus return. Reduced motion is on throughout. The 360 px run uses dark mode. The two larger sizes also check 200% CSS zoom on the wizard.
- For an 18.000 t request, actual stock remained 100.000 t with a projection of 82.000 t. A separate delivered 7.251 t movement plus 3.150 t and its reversal netted 7.251 t. The pending request was excluded. The downloaded CSV, visible table and print table agreed on the net and signed reversal.
- The initial print test exposed a blank report because the stylesheet hides everything outside `#fl-print-root`. After the fix, clicking Print report mounted that root, all visible report rows matched the printed rows, and the table fit every width. Chromium also generated an A4 PDF in memory at 768 px. The fixture suppresses the OS print dialog.

## Evidence

[360 px transfer review](evidence/connections-transfer-360.png) · [390 px mapping preview](evidence/connections-preview-390.png) · [768 px print content](evidence/connections-print-768.png) · [1440 px mapping preview](evidence/connections-preview-1440.png)

The review found two problems. The closed selector could truncate long identifiers and an outstanding request still showed the proposal button. The full receiving ID is now repeated under the selector and existing proposals suppress the duplicate action. A posted receipt awaiting acknowledgement is shown as already posted. A partial report explicitly limits its totals to the latest 100 permitted entries. Reconcile larger histories separately before wider rollout.

The [signed-in owner](evidence/connected-owner.png) and [installed shift](evidence/connected-shift.png) screenshots use a local PHP server, MySQL, SQLite, disposable accounts and compiled guests. The owner posted 18.000 t, reloaded at 82.000 t and disconnected. The shift check read the selected site and verified that its reviewed task appeared in the installed app. See the [walkthrough](walkthrough.md).
