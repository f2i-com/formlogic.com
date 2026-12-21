# Browser checks for suite reviews

The checks below ran locally on 21 December 2026. They used disposable accounts and synthetic records. The two installed workflows used the production web bundle, the local PHP host, MySQL, the suite worker and published application packages with their distributed PHP runtime. No production site, customer installation or external mail provider participated.

## Evidence from installed apps

| Workflow | Setup and permission boundary | Observed result |
| --- | --- | --- |
| [C029 independent quote review](finance-browser.json) | The Field service core installed five apps. The sender accepted a window cleaning quote in FL-015 and configured FL-242. The owner and reviewer used separate signed-in Chromium contexts. | The receiving member could see the quote price only after the owner sent the proposal and the reviewer explicitly approved it. The original and receiving quote lists matched their snapshots. |
| [C306 camera equipment review](asset-browser.json) | Studio gear installed three apps. Guest APIs created an available camera in FL-003 and a location in FL-243. This route uses an owner review. | The scoped preview preserved the leading zeros of the serial number and omitted the private gear name and replacement value. The owner sent and acknowledged a proposal. The camera list and register assets stayed unchanged. |

### What the independent reviewer could do

1. The test registered two users on the loopback host. The test created a dedicated role in both apps through the local API. In the phone layout the owner opened both real role editors, acknowledged the broad scope, selected each permission separately and saved. Reading back each role confirmed only `view_all_responses` and `edit_responses` at app-wide scope. The second account accepted local invitation tokens. The test supplied no SMTP configuration. Installation itself created no review role or permission grant.
2. In a 360-pixel viewport, the owner matched the approved quote and receiving desk. The reviewer picker was blank and offered one eligible member. The owner chose that member, set an evidence reference, accounting period and expiry, and approved the read-only connection. No grouped approval was offered.
3. The recipient opened the scoped link in a 1440-pixel viewport. Before the owner enabled commands and sent the proposal, the reviewer had no approval action or price. The inspection response omitted the evidence reference and accounting period. It contained an empty list of references and a null decision token.
4. The owner enabled commands and sent the request. The sender could not approve from the source app or by opening the reviewer's own address. In the receiving account, the proposal digest matched the one from the owner's preview. The evidence reference was present and the price was absent. The approval button remained disabled until the reviewer checked the attestation.
5. After approval, the price in minor units matched the original accepted quote exactly. The private customer and street labels stayed out of the review. Both quote lists were unchanged. The test did not create a new quote, post a cost or initiate payment.

The reviewer address identifies an app and a link. Copying it sends no message. Access depends on the signed-in member, current permissions and designated mapping. The separate review permission controls the fields in this workflow. It does not reduce the member's existing app-wide permissions.

## Checks using simulated API responses

The [Playwright suite](../../formlogic/ui/e2e/suites.spec.ts) uses controlled responses for broad desktop and phone coverage. It checks the initial absence of consent, matching and filtering, additional evidence and time inputs, payloads, hidden batch or attachment controls and confirmation after edits. It checks the owner role editor’s permission warning, independent toggles and scoped form grant preservation at both widths. It also verifies a different link cannot be substituted, premature or incomplete evidence cannot be used, a changed decision token clears the approval checkbox, and a reviewer can decline with a reason without approving.

These checks validate the browser and the expected host contract. Only C029 and C306 above exercised newly added controls against installed applications in this round. See [the UI report](ui.md) for earlier installed workflows and the distinction between published and experimental runtimes. Production availability remains subject to host settings, installation identity and explicit approval.

## Repeat locally

Run from `formlogic/ui`. Use an installed MySQL distribution, a staged catalogue of public packages, the repository's Composer and Node dependencies, and Chromium for Playwright. Use a separate output directory for each run.

```sh
node node_modules/vite/bin/vite.js build
python -B scripts/suite-browser.py --mysql /path/to/mysql --staged /path/to/staged/catalogue --dist dist --screenshots /path/to/temporary/finance --finance-only
python -B scripts/suite-browser.py --mysql /path/to/mysql --staged /path/to/staged/catalogue --dist dist --screenshots /path/to/temporary/asset --asset-only
```

The [host harness](../../formlogic/ui/scripts/suite-browser.py) constructs its own loopback database, server and host settings. The [browser scenarios](../../formlogic/ui/scripts/suite-browser.cjs) check the disposable host identity, block external navigation and run the worker locally. The JSON summaries omit credentials, invitation tokens, review URLs and record values. Keep installation screenshots in the temporary output directory.
