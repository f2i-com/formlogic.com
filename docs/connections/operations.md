# Operational proposals and membership checks

The ten mappings in [operations.json](operations.json) use [OperationsReader](../../formlogic/backend/src/Services/Workspace/OperationsReader.php) and the official inventory. They support review in an authenticated host service. None of these routes is enabled by default. No HTTP endpoint accepts a grant context, a database expression or a source payload from a caller.

## Scope and evidence

The host must obtain fresh site, business, actor, installation, project generation, grant, mapping, record and revision evidence on **every** proposal and review. This includes checking that the actor can see the specific source and destination records. The reader verifies the exact installation pair against the contract, backend content hashes, package versions, primary database IDs, SQLite user versions and completed setup. Each side uses its own read-only transaction. This is a review snapshot across two applications. No cross-database transaction or reservation is implied.

Only the policy projection's source fields may travel. Destination values carry local authority and revision evidence and must stay local. A review card alone confers no right to apply, publish or grant access. All ten reject apply. A production rollout needs a host queue, revalidation of link and record revisions, expiry and an independent approval for each supported action. The private routes also require specialist sign-off, purpose-limited individual release and receiver grants, short-lived pair aliases and restricted audit.

[Version pins](../../formlogic/backend/resources/workspace/operations.v1.json) are for the original v1.0.0 guests with database schema version 2. The [schema inventory](schemas/README.md) records package, source and runtime evidence. No pack changes are required for these review paths.

## Operational exceptions

- **C117** reads the latest frozen group snapshot written by FL-078 PreorderRepository. SQLite extracts only the approved dish count. The host supplies the exact offset for the sitting date and time and the approved site zone. FL-071 must already have the active mapped product, account and standing order on that weekday. An existing active exception blocks another proposal. This reports portions for review without creating a bakery order, inferring a portion conversion or sending guest details.
- **C120** follows a single cup through the FL-080 issue and good return at an active receiving station. Any later issue, washing or relocation blocks the previous return. The target FL-076 product must be returnable to store and measured in whole ea. Neither refund amounts nor patron details are read. No deposit or stock action runs.
- **C299** uses the issued decision revision reached from an FL-247 inspection through the same request, order and item. Require a completed request, serial verification, warranty, confirmed fault and an issued replacement decision. Only whole each quantities within the authorised request and the mapped FL-249 item are supported. Ledger review must separately verify duplicate handling, open period and units.
- **C300** requires a host-approved IT classification keyed by installation, branch, frozen version and item key. FL-248 must show an open equipment exception and a matching failed equipment check in a completed run. A free-text mention of a printer cannot qualify. The target FL-211 client must be active. There is no reliable device mapping or native draft ticket state. The projection supplies a branch and approved code for host draft review only. It creates no ticket.
- **C343** compares a reconciled baked, locked FL-071 batch with the approved FL-094 lot. The supplier lot reference must preserve the exact batch string. For the verified unit pair pack and packs, compare a whole pack count multiplied by 1,000 with the integer received quantity in milliunits. Different units or lineage block the proposal. A reviewer still controls any production run.

## Membership checks

FL-181 has no table named terms. Its ClubRepository uses season-specific renewal coverage. The reader requires one effective renewal and coverage, active plan and member, matching role, open season, and both inclusive periods covering today's date in the approved site zone. Household coverage must match the active household and family plan. Individual coverage is insufficient for C310.

| Route | Existing destination required | Permitted release |
|---|---|---|
| C232 | FL-171 player | Member alias, season alias, active flag |
| C310 | FL-008 household | Member alias and active flag |
| C410 | FL-179 angler | Member alias and active flag |
| C411 | FL-172 player | Member alias and active flag |
| C414 | FL-186 member | Member alias and active flag |

An absent, expired or ambiguous match produces no release. Names, addresses, household IDs, fees, payment state, emergency contacts and raw member numbers stay out of the projection. A positive check never grants entry, enrolment or account access.

## Reproduction

Run against the privately staged original packs from the repository root.

```powershell
$env:FORMLOGIC_SPECIALIST_PROJECTS = '1'
python scripts/test-workspace.py --projects .git/workspace/staged tests/Integration/OperationsReaderTest.php
```

The [fixture](../../formlogic/backend/tests/Integration/SpecialistFixture.php) checks the disposable database and staged package checksums. [OperationsReaderTest](../../formlogic/backend/tests/Integration/OperationsReaderTest.php) installs both guests in each case and executes their bootstrap routes. It seeds synthetic records using the installed schema and guest constraints. It simulates the host's approved grants and links, then verifies permitted proposals, receiver review and fail-closed cases. This suite does not exercise a browser or authorise a production link.
