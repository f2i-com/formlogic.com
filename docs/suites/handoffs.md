# Private handoff reviews

These 24 local trials link an existing source record to a receiving host, collection slot or courier run. They use the public 1.0.0 packs, their reviewed backend fingerprints and the installed guest databases. An acknowledgement records a review in FormLogic. It does not register a visitor, create an order, sign out a parcel, dispatch a courier, take payment or contact anyone.

## Owner workflow

Enable `SUITES_PRIVATE_LOOKUPS`, `SUITES_EXTRA_LOOKUPS`, `SUITES_REVIEW_INBOX` and `SUITES_DELIVERY` together on the disposable host. Workspace read, write and events must be enabled to complete a review. All grants begin off. The same owner must control both installations at the same business and site and have current edit permissions.

1. Open the installed suite, select one route and choose the eligible source record and a receiving record. Verify the local host or recipient and check for duplicates before confirming. Set a purpose-specific evidence reference without names or contact information. This records the owner's decision. Verification of any external consent remains with the owner.
2. Confirm the site, private disclosure, handoff and review-only scope separately. Select the local time zone and a future expiry. Some routes also need a receiving time, collection authority or handling confirmation as listed below.
3. Preview the approved fields. Check the local codes and times, approve the exact preview and enable sending. A direct workspace grant, delegation or an old attached grant cannot replace suite approval.
4. Submit the request from the source app. Open the receiving inbox, verify the references, then acknowledge or decline. An owner of both installations can perform the separate actions. Finance releases are excluded.

The host rechecks both private and handoff grants, the exact current mapping, installation versions and source predicates for the review. Aliases are scoped to the business, site, installation pair, purpose, field and specific source subject. Repeated reviews within that scope and workspace epoch preserve the alias for duplicate detection. A changed scope produces a different alias. Each binding expires with its grant. The owner evidence reference, addresses, raw subject IDs, personal details and contact records stay out of the receiving facts.

## Visitor reviews in FL-237

Choose an active, non-internal local host. The visitor app has no pre-registration state. The desk must still verify identity, access and badges locally.

| Route | Selection | Source checks |
|---|---|---|
| C064 | S04-M04 | FL-038 scheduled yard visit, container at its current storage location, no move in progress, unambiguous visit interval. |
| C081 | S05-M07 | FL-049 settled, sold lot with collector authority, valid reserve decision and no pass issued. The owner verifies the collector and supplies the local visit date and interval. The pass reference is excluded. |
| C094 | S06-M06 | FL-059 confirmed visitor reservation in a visitor bay without a permit or conflicting booking. |
| C249 | S20-M02 | FL-198 approved contractor slot, induction, valid insurance, stand eligibility and no overlap. |
| C323 | S04-M07 | FL-036 confirmed dock appointment within bay hours, active carrier and no delay or conflict. |
| C417 | S20-M02 | FL-192 compliant allocation with all pitches in place and no completed arrival. |
| C425 | S21-M02 | FL-204 exact signed and confirmed appearance before recording. Supply the local visit interval on the episode date. The guest reference is an alias. |

## Collection reviews in FL-244

Choose an open, non-internal slot with available order capacity. The reader checks existing external order references, including archived orders. A source that records only a date uses the receiving slot locally without claiming a source-ready timestamp. Counter staff retain all payment and identity checks.

| Route | Selection | Source checks |
|---|---|---|
| C016 | S01-M09 | FL-008 ready hold within its validity period, active household, available box and no missing pieces. |
| C128 | S09-M06 | FL-086 completed repair with signed quality check, ready-counter custody and no outstanding transfer or prior release. |
| C198 | S15-M05 | FL-147 received optical shipment, matched order pair and successful checks, with no collection or outstanding shipment. |
| C219 | S17-M06 | FL-168 packed order, complete allocations and matching collection date. Bag count, label and family information are excluded. |
| C395 | S16-M03 | FL-155 current locked specification with matching and approved completed fitting. |
| C408 | S18-M06 | FL-176 assigned packet, open event and paid registration. The bib reference is an alias. |

## Courier reviews in FL-033

Choose a planned run on the permitted date and confirm local contact, handling and the specific dispatch time. The receiving reader checks for an existing consignment with any of the selected aliases. No parcel or pack count is inferred from product lines. The additional seven courier proposals require the same owner protections as the restricted handoffs. Chilled and fragile handling are confirmed locally when required.

| Route | Selection | Source checks |
|---|---|---|
| C104 | S07-M03 | FL-068 verified property claim and arranged postage handover. |
| C107 | S08 | FL-071 packed bakery delivery and its approved ready time. Omit pack count. |
| C112 | S08-M02 | FL-074 packed meal box for the exact dispatch date. Confirm chilling locally. |
| C124 | S09-M03 | FL-083 wrapped florist order inside the delivery window. Confirm fragile handling locally. |
| C347 | S08-M03 | FL-075 chilled order ready to collect with use-by checks. Omit pack count. |
| C377 | S13-M03 | FL-123 picked salvage item and its collection window. |
| C427 | S21-M03 | FL-206 paid original artwork. No parcel count or inferred fragility. |
| C449 | S25-M02 | FL-247 booked inbound return and confirmed pickup. Omit parcel count. |
| C194 | S15-M02 | FL-143 completed case and unique scheduled lab dispatch to the current active practice. No in-transit work. |
| C238 | S19-M03 | FL-187 active partner, approved donation lot and promised allocation on a ready manifest. |
| C240 | S19-M05 | FL-189 owed physical signage on a fully funded pledge with reconciled receipts. |

## Local verification

```powershell
$env:FORMLOGIC_SPECIALIST_PROJECTS = '1'
python -B scripts/test-workspace.py --projects .git/workspace/live7/catalogue tests/Integration/SuiteVisitorHandoffTest.php tests/Integration/SuiteCollectionHandoffTest.php tests/Integration/SuiteCourierHandoffTest.php -- --fail-on-skipped --fail-on-warning
```

The [common test](../../formlogic/backend/tests/Integration/SuiteHandoffFixture.php) runs the suite installer, guest bootstrap, host approval, explicit enablement, proposal and receiving acknowledgement with duplicate retries. The guest records are synthetic fixtures in isolated installed databases. Tests reject stale scope grants, missing decisions, changed evidence and inaccessible receiving records. They also check for the absence of native visits, orders and consignments. A separate local browser check covered C094 with guest API creation of the household, bay, parking reservation and host. The remaining tests do not verify every guest's data-entry UI.
