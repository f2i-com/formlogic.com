# Handover: FormLogic audit, December 2026

This document covers everything that was added or changed in the December 2026 audit of FormLogic: the public site, the signed-in workspace, the admin panel, the backend, the form packs and the bundled business apps. It also lists what is unfinished and what to do next.

**Contents**

1. [Where things stand](#1-where-things-stand)
2. [What to do next](#2-what-to-do-next)
3. [Before you deploy](#3-before-you-deploy)
4. [Backend changes](#4-backend-changes)
5. [Admin panel changes](#5-admin-panel-changes)
6. [Workspace, app and public page changes](#6-workspace-app-and-public-page-changes)
7. [Form pack changes](#7-form-pack-changes)
8. [Business apps 1.0.1 (not on `main`)](#8-business-apps-101-not-on-main)
9. [New routes, columns and files](#9-new-routes-columns-and-files)
10. [Tests and checks](#10-tests-and-checks)
11. [Known limits and follow-ups](#11-known-limits-and-follow-ups)

Some terms used throughout:

- **App table**: a form can keep its records in the SQLite database of a hosted app instead of its own database. This document calls that "records kept in an app's table".
- **Cloud flow**: an automation that the FormLogic server runs itself, instead of a browser or a linked OAIY computer.
- **Companion forms**: the FormLogic forms that ship with a business app and write to the same tables.

## 1. Where things stand

**Follow-up verification, 22 December 2026.** The owner chose to keep the existing business apps. Leave the 29 rebuilds on their separate local branch and leave the softn-Examples patch unapplied. Commit `4f5706c7` also fixes three form-saving regressions found during verification. The corrected UI passed 6,857 tests with 227 skipped, plus 30 focused desktop and phone checks.

The release record and operational matrix were regenerated with the existing 281 packages. The suite catalogue CI checks passed locally. All 37 upgraded workflows passed the isolated upgrade and recovery trials and browser checks at 390 and 1,440 pixels. This leaves production permissions unchanged. Check the deployment manifest for the running revision.

### Original audit snapshot

| Work | Where it is | State |
|---|---|---|
| Audit fixes and improvements | `main`, five commits from `60e52a1d` to `62a09417` | Committed locally. Not pushed or deployed. |
| The 29 business apps, version 1.0.1 | Local branch `business-apps-1.0.1`, commit `d2d61364` | Finished, with the checks listed in section 10. Waiting for the owner's approval. |
| The same app fixes for the separate softn-Examples repository | `.git/workspace/business-apps-1.0.1/softn-examples-business.patch`, on the computer where the work was done | Not applied. |
| Suite release record `docs/suites/release-37.json` | `main` | Out of date since before the audit. One CI step fails because of it. |

The audit started from commit `14e5a107`. Its five commits, not counting the one that adds this file, change 400 files (13,051 lines added, 2,413 removed), 35 of them new:

| Commit | Contents |
|---|---|
| `60e52a1d` | Most of the work: security, records, forms, reports, flows, admin panel, workspace and accessibility |
| `da282ff0` | Corrections to 25 form packs |
| `19d7570f` | Five suite test records, repeated on the changed code |
| `be659127` | Marketplace previews that open together, and safe error messages |
| `62a09417` | Two test fixes |

For the complete file list, run `git diff --name-status 14e5a107 62a09417`.

## 2. What to do next

For the current release, keep the existing application versions and follow section 3. The finance packs still need independent review of the risk scale, US suitability thresholds and US fee tiers.

Only if the owner approves the separate 1.0.1 apps in a future release, repeat the following steps.

1. **Update the business apps and reviewed pins.** The suite checks currently pin the reviewed 1.0.0 apps.
   1. Merge `business-apps-1.0.1` into `main`. It merges without conflicts.
   2. Run `php scripts/suites/pin-packs.php --projects=<folder with all 281 staged packs> --write`.
   3. Update `SuitePackage::DIGEST`, `REVIEWED_PINS` in `scripts/suites/release/build.py`, and any suite adapter that names a 1.0.0 business app. The two digests differ: the first is of `pack-pins.json`, and the second is of the pins in the site release, which include its upgraded apps. A server that lists owners in `SUITES_ROLLOUT` also needs the new pins digest in each rule.
   4. Repeat the suite trials.
2. **Apply the source patch to softn-Examples.** `scripts/build-softn-business-packs.php` builds the apps from that repository, so without the patch the next rebuild brings the old faults back. Run `git apply --check` first; it passed when the patch was made.
3. **Requalify `docs/suites/release-37.json` and regenerate the operational matrix.** The pack pins are a release input. Run `python -B scripts/suites/progress.py --check` and `python -B scripts/suites/operations/matrix.py --check` before pushing.

## 3. Before you deploy

### Database

The MySQL schema changes automatically on the first request after an update. Take a backup first, because there is no reverse migration.

- `pack_installations` gains `adopted`. Existing rows are marked by comparing the age of their forms with the installation.
- `marketplace_licenses` gains `catalog_slug` and `catalog_name`. `catalog_id` and `seller_user_id` may now be null, and their foreign keys change from `ON DELETE CASCADE` to `ON DELETE SET NULL`.

### Scheduled job

`bin/native-record-dispatch.php` must run every minute, as `DEPLOYMENT.md` already advises. It now does more:

- It runs waiting cloud flows as well as queueing them. This uses the account's cloud flow credits.
- The first run after the update picks up flows that have been waiting for up to one day. Older ones stay queued.
- It removes marketplace previews that have ended.

### Behaviour that people or API clients may notice

**Deleting and uninstalling**

- An app cannot be deleted while other apps use its database (409).
- An app cannot be deleted if its forms' records cannot be copied back to them first (409).
- Uninstalling a pack keeps forms that another app uses, and keeps forms and apps that existed before the pack was adopted.
- Erasing a deleted field's data is refused with 409 when the values are in an app's table, because FormLogic does not clear that column.

**Records and reports**

- "Is not" filters in reports now include records with no answer.
- "Last N days" filters no longer include future dates. A `to` date covers the whole day.
- Reports on calculated fields and on records kept in an app's table may show different, corrected figures.
- Slider answers outside the slider's range are refused.
- Someone submitting a record inside an app can no longer set its status.
- Editing a record keeps its hidden values.

**Flows**

- Cloud flows started by app records now follow their binding. A flow that used to run for every record may be cancelled by its condition, and one with an output action the cloud does not support waits for a browser or a linked computer.

**API**

- Repeating a flow run with the same `idempotencyKey` returns the first run. For a cloud run, the same key with different inputs returns 409. For a queued run the inputs are not compared, and the first run is returned.
- Unreadable `from` and `to` dates return 400.
- Ticked boxes, files, locations and lists of linked records kept in an app's table are returned as lists or objects, not as JSON text. The id of a linked record is always text, even where the table holds a number.
- `response.updated` and `response.deleted` webhooks are now sent for records kept in an app's table.
- `catalogId` and `sellerUserId` on a marketplace licence can be null.
- The admin switches for administrator access, complimentary cloud access, plan allowances and maintenance mode accept only `true` or `false`, and return 400 for anything else.

**Marketplace**

- Only people who have a pack can rate it.
- A download counts once a day for each member or address, and never for the publisher.
- Setting a price on a free listing makes it a paid one.
- One network address can hold 20 previews at a time.

**Hosted apps**

- Invited members who were wrongly given owner rights in a business app now have only the rights of their role.

### Roles that can now see more

Some pack roles could not open the records their own forms ask them to choose from. They now have read access to those forms. Check that this suits each business, because it covers the whole record:

| Pack | Role | Can now read |
|---|---|---|
| CaterCraft | Kitchen Lead, Delivery Driver | Clients, including billing address and notes |
| Clinic Appointment & Intake | Provider | Providers |
| CounterFlow | Sales Assistant | Suppliers and staff |
| FleetFlow | Driver, Workshop | Drivers, including licence details |
| HR & People Management | Manager | Every job application, including salary expectations |
| Inventory & Purchase Orders | Warehouse Staff | Suppliers |
| OHS & Quality Management | Safety Officer, Manager | Audit reports |
| OHS & Quality Management | Quality Manager, Auditor | Incident reports, including witnesses and photos, and hazards |
| PawRoute | Walker | Team members |
| Hair Salon & Beauty Studio | Stylist | Stylists |
| StayReady | Cleaning Crew | Bookings, including guest names and notes, and cleaners |
| TutorTrack | Tutor | Tutors, including hourly rates |

In Finance OS (United States), the Power of Attorney form is newly part of the Client Onboarding Navigator app. Clients and Advisors can submit it and see their own. Compliance Officers can see and edit all of them. Operations can also delete and export them.

These pack changes apply to new installs. Of the packs already installed, only Aokie Receptionist has an upgrade path.

## 4. Backend changes

Paths in this section are under `formlogic/backend/src` unless stated.

### 4.1 Hosted apps

- **Caller identity.** The server now tells an app's own backend who is calling, using only the verified session, and drops any such claim sent by the caller. An invited member is no longer taken for the owner. Someone who is not signed in is `visitor`, and a member with an unknown role is `member`.
- **Publishing.** If an app's actions cannot be checked in time, publishing now says so and asks the owner to try again (422). It used to say the code was invalid.
- **Shared database whose owner is gone.** An app that uses the database of a deleted app can still open its database page. The server returns `databaseOwnerMissing`, and actions that need the database return 409 with an explanation.
- **Custom domains.** Checking a live domain again no longer takes it offline because of a missing DNS record or one failed HTTPS check.

Main files: `Services/NativeAppService.php`, `Services/HostedAppService.php`, `Services/AppDomainService.php`, `Services/FormSqliteDatabaseService.php`.

### 4.2 Records kept in an app's table

- **New class `NativeTableRecords`.** It copies a form's records out of an app's table for deletion, backup, export and restore, and removes a form's table when the form is deleted for good.
- **Field values.** Ticked boxes, files, locations and lists of linked records are read back as lists or objects. The id of a linked record is read back as text.
- **Whole-number ids.** Records in tables keyed by whole numbers can be opened, linked and saved.
- **Files.** Uploaded files named by a record in an app's table count as in use. Replaced or removed files are collected later.
- **Webhooks.** Changes and deletions made through FormLogic's forms and API now send webhooks. Before, only new records did. Clearing all records at once, and changes made by the app's own code, send none.
- **Column names.** Two fields whose ids reduce to the same column name, such as `Email` and `email`, each get their own column. Before, one overwrote the other.
- **Moving records into a table.** An unreadable form database now stops the move with 409 instead of being treated as empty. Records submitted during the move are carried over.
- **Retention.** Syncing an app's forms no longer marks the app's own tables as made for the form. Before, a form's retention period could delete rows from them.

Main files: `Services/NativeTableRecords.php`, `Services/NativeTableFormBridge.php`, `Services/FormSqliteDatabaseService.php`.

### 4.3 Deleting, recycle bin, backup and export

- **Deleting an app** copies its records back to their forms first. If a copy fails, nothing is deleted and the message names the form.
- **Links between records** stay when a form leaves its last app or the app is deleted.
- **Restoring an app** puts its forms' records back in its database, with changes made in the meantime. If a form on one of the app's own tables has changed, it keeps its records and a warning says so.
- **Backups, recycle bin copies and data exports** now hold the current records from an app's table. In a backup or export, anything that could not be read is listed as a warning. If the table cannot be read for a recycle bin copy, nothing is deleted or uninstalled.
- **Restoring from a backup** reconnects a form to an app's table only where that is safe. Record ids no longer clash.
- **Deleting a form for good** also removes the table made for it, unless something else uses it. The answer then has `recordsKept: true`.
- **Administrator actions** in an owner's recycle bin are recorded under the administrator, not the owner.

Main files: `Services/AppService.php`, `Services/TrashService.php`, `Services/AccountBackupService.php`, `Services/AppDataExportService.php`, `Controllers/TrashController.php`.

### 4.4 Saving records, imports, lists and analytics

- **Edits** in an app or through the API are refused for problems in the answers sent and for problems they cause in other fields, not for problems the other fields already had.
- **Hidden fields** keep the values they were submitted with when a record is edited.
- **Sliders** accept a range stored as `scaleStart` and `scaleEnd` or as `min` and `max`, and answers must be inside it.
- **Phone numbers** sent as a number return a clear validation error instead of a server error.
- **Retries** work after a server fault, because the idempotency key is released at once. One faulty item no longer blocks the rest of a batch.
- **Imports** now fill in calculated and hidden fields, and record links to other records, including other rows of the same file.
- **`from` and `to`** accept a date, a date and time, or ISO 8601, read as UTC.
- **"At least" and "at most" filters** (`answersGte` and `answersLte`) search the whole form, not only the page already read. In an app's table, a limit that does not fit the column's type, such as a number on a text column, is still checked only on the page read.
- **Analytics** use the dates asked for and work for records kept in an app's table.
- **Two link fields to the same form** each show their own chosen details in lists and CSV exports.
- **Record lookups** return 400 when a list is sent where one value is expected.
- **Counting a field's stored values**, used in the warning before a field is deleted, works for app tables.

Main files: `Services/ResponseService.php`, `Controllers/ResponseController.php`, `Controllers/AppPublicController.php`, `Controllers/ExternalApiController.php`, `Database/SQLiteConnection.php`.

### 4.5 Forms

- Saving a form with an empty question list through the create call no longer deletes its questions.
- A duplicated form no longer shares its records with the original. It now keeps the original's custom screen and app logic.
- Duplicating a form whose fields swap ids keeps each rule on the right field.
- A title or description that is not text is refused.

Main file: `Services/FormService.php`.

### 4.6 Reports

- A report gives the same result whether records are in the form's own database or in a table made for the form. In a table of the app's own, records of every status are counted, including drafts and archived ones. The separate, shorter routine for app tables has been removed.
- Calculated fields can be summed, averaged and compared as numbers.
- "Is not" includes records with no answer. "Is not" with nothing typed after it means "is not blank".
- "Last N days" and the 7, 30 and 90 day and year-to-date presets end today. "This month" ends on its last day.

Main file: `Services/ReportService.php`.

### 4.7 Flows

- **The binding's rules apply in the cloud.** Its condition, input map, timeout and three output actions (`formlogic.submitResponse`, `formlogic.updateResponse` and `formlogic.store`) are now applied. A flow with any other output action waits for a browser or a linked computer.
- **Chains end.** A flow that writes to the table it follows is stopped after 16 levels, whether it runs in the cloud or in a browser.
- **The scheduled job runs waiting cloud flows** started by app records. It starts no new flow after 50 seconds.
- **Disabled or deleted bindings** no longer start queued runs in the cloud.
- **Idempotency keys** on `POST /flows/{flowId}/run` now work for cloud runs. If the key store cannot be reached, the answer is 503 and nothing runs.
- Flow names and sort orders are checked before they are stored.

Main files: `Services/CloudFlowRunner.php`, `Services/FlowService.php`, `Services/NativeRecordEventRouter.php`, `Controllers/ExternalAppApiController.php`, `formlogic/backend/bin/native-record-dispatch.php`.

### 4.8 Marketplace and packs

**Listings**

- Only a pack that would install can be published.
- Text, tags and version are checked against fixed limits, and a refusal names the field. The description limit on updates rose from 2,000 to 5,000 characters, and the icon limit fell from 64 to 50.
- A listing's address is always valid and never matches a bundled pack or a built-in page.
- Price and billing model always agree, and the trust level follows the visibility.
- Publishing a SoftN app without a visibility or billing model uses "public" and "free".

**Licences and installs**

- A buyer's licence survives the removal of the listing or the seller's account. The buyer can still install or download a listing that was archived or made private.
- Installing a plugin for an app that is not yours stops before anything is licensed.
- A pack with a wrong value is refused by name before anything is created.
- A pack can be installed again after its app or forms were deleted.
- A pack cannot be uninstalled while another app keeps records in one of its databases (409, `uninstall_blocked`).
- The audit log names pack imports and adoptions by installation id.

**Error messages**

- Database errors in the marketplace return 500 with a general message. The reason goes to the log.

Main files: `Services/PackService.php`, `Services/PackCatalogService.php`, `Services/PackRatingService.php`, `Services/MarketplaceCommerceService.php`, and the marketplace and pack controllers.

### 4.9 Marketplace previews

- Two visitors opening previews together no longer cause a failure. Both were clearing the same ended preview. Account data snapshots had the same fault and the same fix.
- Each prepared preview is opened once as its owner before visitors get a copy. Before, a business app's first requests could collide.
- When an address already has 20 previews, a new one replaces the one it used longest ago. The address is stored only as a keyed hash. IPv6 addresses are counted by their /64 network.
- Ended previews are removed every minute by the scheduled job.
- A preview that fails tells the visitor only that it failed. The reason goes to the log.

Main files: `Services/MarketplaceSandboxService.php`, `Services/DataSnapshotService.php`, `Controllers/MarketplaceController.php`.

### 4.10 Accounts, audit log and connected clients

- Closing an account also deletes its businesses, app connections and installed suites. What the person did in someone else's business stays in that business's history without their name.
- When an account cannot be closed, the answer also says how many encryption records are left.
- An audit entry is kept even when its details are too long or are not valid text.
- Profile fields and app names that are not text are refused.
- A connected client that asks for too much access is refused without losing its sign-in.
- Webhooks are checked for a known event, an address of at most 2,000 characters and a description of at most 255.
- Suite install previews that nobody confirmed are deleted a day after they expire.

Main files: `Services/AccountErasureService.php`, `Services/AuditService.php`, `Services/AuthService.php`, `Services/McpOAuthService.php`, `Services/WebhookService.php`, `formlogic/backend/bin/suite-worker.php`.

### 4.11 Aokie Receptionist upgrade

Upgrading to 1.4.2 corrects the "Order revenue" report, which counted cancelled orders. A report the owner has edited is left as it is.

Main file: `Services/AokieReceptionistUpgradeService.php`.

## 5. Admin panel changes

### New

- **Activity page** (`/admin/activity`). It shows the audit log in plain words, with a search and a filter by kind of activity. "Check the log" verifies that no entry was altered.
- **"Needs attention" on the overview.** It runs the health checks and names up to four problems, with a link to the rest.
- **"Sign out everywhere"** on a user's page. It ends that account's browser sessions. Passwords and API keys stay as they are.
- **User list filters and sorting**: administrators, online now, joined this week and cloud access. The search also accepts an account id. The page address keeps the search, filter, order and page.

### Safer actions

- Stopping an app's AI, correcting a wallet, removing a plugin and removing a runtime extension each have a proper confirmation. Before, pressing Cancel while stopping an app's AI still stopped it.
- Database export, restore and code rollback run one at a time and leave their result on the page.
- App payment settings keep what is typed and say which value is wrong. Before, clearing a box and typing 200 could give 1200.
- The new email address is checked before it can be confirmed. Account dialogs stay open while a request is running.
- Plugin settings being typed are kept when something else on the page changes.
- The switches for administrator access, complimentary cloud access, plan allowances and maintenance mode change nothing unless they are sent a clear `true` or `false`. Before, a missing value counted as "off".
- Administrators cannot remove their own access, and the built-in Plugins account stays protected, however the account id is typed.
- An app cannot be left without a name.
- Database restore and export during an upgrade return 409. Discarding an upgrade package is logged.

### Owners and notices

- Owners are told at most once in 24 hours about each administrator who opens their account. Their activity list shows more of what was done.
- Notices no longer include the id of the administrator who wrote them.

Main files: `formlogic/ui/src/pages/admin/`, `Controllers/AdminController.php`, `Services/AdminService.php`, `Services/AdminSupportActivity.php`, `Middleware/AdminActAsMiddleware.php`, `Middleware/PluginAccountGuardMiddleware.php`.

When a new audit action is added, give it a wording in `adminActivityText.ts`. When a new health check is added, name it in `adminHealth.ts`.

## 6. Workspace, app and public page changes

Paths in this section are under `formlogic/ui/src`.

### 6.1 Saving forms

- Saving a form's title, status, settings, theme or script sends only what changed in this browser. Before, an old copy could undo a publish or a script made in another tab.
- Removing an icon, script or prompt now reaches the server.
- The browser will not send a form's questions when it does not hold them. Before, a retry from the forms list could empty a form.
- Refreshing the forms list keeps edits that are not on the server yet.
- Adding a form to an app no longer empties the form's questions.
- The builder says "saved" only after the server has accepted the change.

Main files: `stores/formStore.ts`, `stores/appStore.ts`. A new form property that is edited through `updateForm` must be added to `META_KEYS` in `formStore.ts`, or it will never be sent.

### 6.2 Home and Forms

- Both pages read the forms list again each time they are opened, so response counts are current.
- On the Forms page, archived forms appear only in the Archived tab. Home's quick find still lists them under "All".
- A form with no fields cannot be published from the list.
- Pressing Duplicate twice makes one copy.
- The actions menu works fully from the keyboard.

### 6.3 Form builder

- A published form can be taken offline from the More options menu.
- A form that cannot be opened now says so, with "Try again".
- A field selected in one form no longer stays selected in the next.
- The question before deleting a field now says that Undo brings it back.
- Scale settings show the real range of scales from packs and imports. The public form and analytics do too.

### 6.4 Responses

- Unsaved edits are protected. Cancel, Back, links in the sidebar and closing the tab ask first. The browser's own Back button within the site does not.
- Decimal numbers such as 1.05 can be typed when editing. Before, they could be saved as 15.
- A record that failed to load is no longer reported as missing.
- A failed refresh says so and keeps the rows on screen.

### 6.5 Recycle bin and settings

- The recycle bin can be emptied in one step, with a confirmation and progress.
- A restore updates the Forms and Apps lists and offers to open what came back.
- Deleting a form forever says when its records were kept.
- Restoring an account backup refreshes the Forms and Apps lists.

### 6.6 Apps

- The member, role, relation and settings pages say when a list could not be loaded. Before, a failure looked like an empty app.
- Saving the install name and colour no longer undoes settings changed in another tab.
- Links ask before leaving unsaved changes on the settings, role and publishing pages.
- An app whose shared database belonged to a deleted app explains this and offers to disconnect it.
- The report builder can total, group and filter by calculated fields.
- Text in an app's accent colour is adjusted just enough to stay readable in light and dark themes.
- Timezone choices say what leaving them empty means.

### 6.7 Other pages and components

- The pack page shows the rating form only to people who can rate the pack.
- Dialogs that begin with a text field start with the cursor in it on computers.
- Record widget heights can be typed normally in the Custom Screen Studio.
- Several settings layouts line up in columns again. Tailwind 4 needs underscores, not commas, in classes such as `grid-cols-[auto_1fr]`.
- Panel buttons move under the title on narrow screens.
- Times from the server that include fractions of a second are read as UTC.

### 6.8 Accessibility

- Secondary text is darker in the light theme and lighter in the dark theme across the site. Use `text-gray-500 dark:text-slate-400` for new secondary text.
- App, admin, editor and public pages have one main region and a sensible heading order.
- Inputs used to edit a record are tied to their question's label.
- Buttons are announced by the text they show.
- Danger buttons and toast messages have stronger contrast.
- Visitors who prefer reduced motion get no transitions on the landing pages, so a menu that has just opened can take the focus.

## 7. Form pack changes

Twenty-five of the 29 form packs changed. Twenty-four are now 1.0.1 and Aokie Receptionist is 1.4.2. Their copies in `marketplace-packs` are signed again. Of the live copies in `resources/packs`, only Aokie Receptionist's carries a signature, as before. Customer Service, Event Management, PassMaster and RepairBench did not change. The read access added to roles is listed in [section 3](#roles-that-can-now-see-more).

| Pack | What changed |
|---|---|
| AgriLog | The description no longer promises a "compliant" register or "live" withholding periods. |
| Aokie Receptionist | Order revenue leaves out cancelled orders. |
| BrewDesk | Revenue leaves out cancelled orders. |
| CaterCraft | Role access. |
| CleanShift | Revenue counts completed jobs only. |
| Clinic Appointment & Intake | Role access. |
| CounterFlow | Role access. The listing no longer promises low-stock alerts. |
| Finance OS (Australia) | See below. |
| Finance OS (United States) | See below. |
| FitStudio | Total revenue counts paid payments only. |
| FleetFlow | Role access. The text no longer promises expiry warnings, and says that drivers see every vehicle, trip and incident. |
| GrillStack | Revenue leaves out cancelled orders. |
| Hair Salon & Beauty Studio | Service revenue counts completed appointments only. Role access. |
| HR & People Management | Role access. Leave and expense forms no longer promise automatic totals. |
| Inventory & Purchase Orders | Purchasing totals leave out drafts and cancelled orders. Role access. The text no longer promises low-stock alerts. |
| Job & Invoice Management | Invoiced totals leave out drafts. |
| Mechanic Workshop Manager | Invoiced totals leave out drafts. |
| OHS & Quality Management | Role access to linked audits, incidents and hazards, which stay out of the menu. ABNs may contain spaces. |
| PawRoute | Revenue counts completed visits only. Role access. |
| Plumbing & Trades Field Service | Invoiced totals leave out drafts. |
| Property Maintenance & Handyman | The Landlord role now says that landlords see every property. Permissions did not change. |
| SitePulse | The Subcontractor role now says that subcontractors see every project. Permissions did not change. |
| StayReady | Role access. |
| TutorTrack | Lesson fees count completed lessons only. Role access. |
| VenueOps | Revenue counts paid payments only. |

**Finance OS (Australia)**

- Both risk scores now stay between 1 and 100. They could reach 161. The same answers give a lower score than before, so do not compare scores from the two versions.
- The fee follows the chosen fee type. A new "Fixed Annual Fee (AUD)" field is used for fixed and combination fees. Earlier agreements of those types hold a percentage-only amount and should be checked.
- The TFN Declaration asks for a tax file number only when the client is providing one. New Client Onboarding still requires one from every client, exempt or not.
- Tax file numbers and ABNs may contain spaces.

**Finance OS (United States)**

- The risk scores have the same correction. Two other fields read them with unchanged thresholds: "Suggested Portfolio Allocation" and "Reg BI Suitability Check". Their results will shift, so someone qualified should confirm the thresholds.
- The fee calculation did not change, but the form now states the rates. "Fee Tier" says that it is for your records only.
- The Power of Attorney form is now in the Client Onboarding Navigator app. Before, it was in neither app.

Each pack exists in several copies that must change together: `formlogic/ui/src/data/packs/<id>/`, `formlogic/backend/resources/packs/<id>/` and `formlogic/backend/resources/marketplace-packs/<id>.json`. The live catalogue reads `resources/packs`; the others serve tests and the shared demo. After changing `pack.ts`, run `node scripts/emit-marketplace.mjs --folder-pack <id>` from `formlogic/ui` to rebuild the backend copies. It needs the vendor signing key. See `docs/PACK_PROJECTS.md`. The bundled starter catalogue lists the new versions.

## 8. Business apps 1.0.1 (not on `main`)

Everything in this section is only on the branch `business-apps-1.0.1`. No app's database schema changed.

### All 29 apps

- The app recognises the person FormLogic says is calling. Only the owner role is the owner, and an empty or unknown role is a member who needs approval. The corrected server on `main` also protects the 1.0.0 apps.
- An owner recorded under the old placeholder name is moved to their real account on their first request.
- Several requests arriving at once no longer fail when they add the owner to the team.
- People must sign in before they ask to join. Owners and managers see a notice when someone is waiting, and can check or change the requested role before approving.
- Sample data buttons are shown only to the owner, managers and admins.
- Setup stores a tax rate that fits the currency: 10 for AUD and 0 for others, unless the owner types one. Nine apps ask for it.
- Text typed on the setup and join forms is kept when the screen redraws.
- Card headings and tables fit narrow screens better.

### Single apps

| App | What changed |
|---|---|
| CaterCraft | Editing an event keeps the agreed price unless the package or guest count changes. Prep tasks, delivery runs and dietary lists follow the event. A retired menu package stays on its event. |
| Clinic Front Desk | Double-booking checks ignore cancelled and no-show appointments, and apply when one is brought back. |
| CounterFlow, Inventory & POs | Stock moves in the direction its type says, so a sale takes stock out. |
| Job & Invoice Desk | Sample records use the stored tax rate even when it is 0. Real quotes and invoices already did. |
| Mechanic Workshop | A job card can be billed once. Invoices can be voided and billed again. Invoices list part lines only when they add up to the amount billed. |
| People Hub | Members see their own leave, expenses, reviews and training. Exit interviews are for managers. Bank and emergency contact details are for managers and the employee they belong to. Only managers decide on requests. |
| Plumbing Trades | A job can be billed once, and invoices can be voided. Parts that are only requested are not billed. |
| StayReady | A property cannot be booked twice for the same nights. Cleaning turnovers follow their booking. |
| VenueOps | Bookings can run past midnight. Editing keeps the agreed hire fee unless the space or times change, or today's rate is asked for. Setup sheets, payments and incidents follow their booking. |
| AgriLog, CleanShift, FitStudio, FleetFlow | Cards wrap properly on narrow screens. CaterCraft, CounterFlow and VenueOps have this too. |

For API clients of these apps:

- Saving a CaterCraft event or VenueOps booking no longer refreshes its price unless `reprice` is sent.
- A VenueOps booking that ends the next day needs `ends_next_day` on every save, except when it ends at midnight.
- New refusals are 409 `already_invoiced` and `booking_conflict`, 422 `wrong_sign`, and 403 `manager_only`.

### Companion forms and build script

- Dropdowns offer only the choices the app uses for that table. Before, every "status" field offered the statuses of all the others. In all, 1,010 wrong choices were removed and 8 missing ones added.
- 166 fields that the app works out itself are now hidden on the forms.
- Record pickers show columns that tell records apart, and hourly rates are number fields.
- `scripts/build-softn-business-packs.php` now reads choices and worked-out columns from the app's code, table by table. It uses regular expressions, so compare `install.json` after changing an app.

## 9. New routes, columns and files

**API routes**

| Route | Purpose |
|---|---|
| `GET /api/admin/audit` | Audit log, newest first, 50 at a time. Takes `area`, `who` and `before`. |
| `POST /api/admin/users/{id}/sign-out` | Ends every browser session of one account. |

`GET /api/admin/users` also accepts `filter` and `sort`.

**Database columns**: `pack_installations.adopted`, `marketplace_licenses.catalog_slug` and `marketplace_licenses.catalog_name`.

**New source files**

| File | Purpose |
|---|---|
| `formlogic/backend/src/Services/NativeTableRecords.php` | Copies, restores and removes records kept in an app's table |
| `formlogic/ui/src/pages/admin/AdminActivity.tsx` | Activity page |
| `formlogic/ui/src/pages/admin/adminActivityText.ts` | Plain wording for audit actions |
| `formlogic/ui/src/pages/admin/adminHealth.ts` | Health check names and severities |
| `formlogic/ui/src/hooks/useFreshForms.ts` | Reads the forms list again on each visit |
| `formlogic/ui/src/hooks/useLinkGuard.ts` | Holds links while there are unsaved changes |
| `formlogic/ui/src/lib/scaleRange.ts` | One rule for the range of a scale |
| `formlogic/ui/src/components/responses/answerChanges.ts` | Decides whether an edited record has changes to lose |

The other 27 new files are tests: seven for the backend and 20 for the interface. The branch adds `formlogic/backend/tests/Unit/BundledBusinessAppsTest.php`.

**Documentation updated**: `DEPLOYMENT.md`, `docs/API.md`, `docs/HOSTED_APPS.md`, `docs/FORMLOGIC_FLOWS.md` and `docs/AOKIE_OPERATIONS.md`.

## 10. Tests and checks

| Check | Result |
|---|---|
| Backend tests, whole suite with MySQL | 7,610 tests. Two failed because of faults in the tests, which `62a09417` fixes. About 1,060 were skipped because they need private files or a special setup. |
| Rerun of the two affected parts | One part passed. In the other, one test (`WebhookWorkerTest`) failed because the computer ran out of memory. It passed twice on its own. |
| Interface tests | 6,851 passed and 227 were skipped. Two timed out while the computer was busy and passed on their own. |
| Browser tests | 197 checks passed. |
| Lint, type checks, build, bundle size, static analysis, security and pack checks | Passed. |
| Pages opened in a browser | 166 public, owner and admin pages without errors. |
| Business apps opened in a browser (1.0.1) | 23 of the 29, on desktop and phone sizes, without errors. The demo list does not offer the other six. |
| Suite trials | Authority, handoff and browser trials passed, and all 186 app workload groups passed. |
| `scripts/suites/progress.py --check` | **Fails.** See section 2, step 3. |

There was no single clean run of the whole backend suite after the last test fixes. The computer was overloaded, so the affected parts were run again separately.

The rules of single business apps, such as billing once or double bookings, have no automated tests. `BundledBusinessAppsTest` covers access, team membership and the companion forms.

## 11. Known limits and follow-ups

### Old data that is not repaired

The fixes stop these faults but do not correct what already happened:

- Forms duplicated from a form connected to an app's table still share its records. Unlink them before clearing or deleting anything.
- Forms that an earlier sync marked as owning an app's table are not corrected. Check any form that has a retention period and is linked to an app's own table.
- Questions already removed from a form, decimals saved wrongly, and answers overwritten by a second field are not restored.
- Stock movements with the wrong sign and jobs billed twice in the business apps stay as they are.
- Backups made earlier may lack records that were kept in an app's table.
- Items already in the recycle bin lack the new details. A restored app comes back without its forms' connection to its database, and deleting such a form for good leaves its table behind.
- A pack adopted within an hour of making its forms is not recognised as adopted. Uninstalling it still removes its forms and apps.
- Data left by accounts closed before the update is not removed, and marketplace licences already deleted are not restored.

### Business apps

- Installed business apps are not updated automatically. Owners must import the new `.softn` file. That updates the app only: companion forms already installed keep their old choices.
- Business apps that are already set up keep their stored tax rate. Version 1.0.0 stored 10 percent in most apps whatever the currency, so owners who do not use AUD should check it in the app's settings.
- Marketplace previews that already exist stay on the old app after the new packs are merged, because a bundled pack's preview id does not depend on its archive.
- A record made through a companion form does not get the app's worked-out values, such as invoice totals, and skips its rules, such as double-booking checks.
- People Hub matches records to people by display name. Two active members with the same name see none of these records. Candidates and interview scorecards are still open to every approved member.
- The VenueOps timeline shows a booking that runs past midnight on the day it starts. It does not draw the remaining part on the next day.

### Leftover wording and totals

- Old claims about low-stock alerts, expiry warnings and withholding periods remain in the `README.md` of CounterFlow, FleetFlow and Inventory & Purchase Orders, and in `main.logic` of AgriLog and Inventory & Purchase Orders.
- CounterFlow and Inventory & Purchase Orders still mention a stock value that no field or report works out.
- Some totals still include cancelled or draft records: "Fees billed" in FitStudio, "Hire value" in VenueOps and "Labour billed" in Plumbing & Trades. So do some averages and counts, such as "Avg order" in Aokie Receptionist and "Average invoice" in Mechanic Workshop.
- TutorTrack's "Total invoiced" still includes draft invoices.

### Code

- Deleting a field's data does not clear the column in an app's table. The owner has to do that in the app's database.
- Accounts waiting on a suite install cannot be closed, but the 503 answer does not say that this is the reason.
- An app's settings are saved as one map, so a change made elsewhere in the same moment can still be overwritten.
- A flow binding's `retryPolicy` and `fallbackPolicy` are applied in a browser, but not when the cloud runs the flow.
- The admin switch that stops one app's AI still reads a missing value as "allow". The admin page always sends a value.
- An imported file with very slow calculations may have gaps, because values not worked out within 60 seconds are left empty without a message.
- An administrator cannot suspend an account. This was considered and not built.

### A small suite fix that was not applied

Confirming a suite plan is refused with `plan_changed` if the number of forms in the account changed after the plan was shown. The fix below was left out because `SuitePlanner.php` is a pinned input of several suite records, including `authority-trials.json`, `handoffs.json`, `inbox.json` and `unavailable.json`. Apply it when those trials are next repeated:

```diff
--- a/formlogic/backend/src/Services/Suites/SuitePlanner.php
+++ b/formlogic/backend/src/Services/Suites/SuitePlanner.php
         [$request,$installation] = SuiteStore::decode($row['request_json']);
         $next = $this->resolve($row['owner_id'],$request,$installation,(int)$row['expires_at']);
+        // What the account uses can move after the plan is shown, and is only shown. A plan that
+        // no longer fits has a blocker the confirmed one had not.
+        $confirmed = SuiteStore::decode($row['plan_json'])['limits'];
+        $next['limits'] = array_intersect_key($confirmed, ['formsUsed'=>1,'storageUsedBytes'=>1]) + $next['limits'];
         SuiteFailure::check(hash_equals($row['digest'], SuiteStore::digest([$row['id'],$next])), 'plan_changed',409);
```
