# Single-site lookups

[Route evidence](authority.json) lists each permitted field, its source, omitted fields and limitations. Each lookup requires a reviewed backend, a supported package and schema version, two separately installed managed primaries, and a business owned by the operator who controls both apps. They remain off by default.

## Connect a pair

1. Set up each app normally. Check both installations represent one site. For apps without a separate site setting, the owner must verify that the existing business, studio or practice label identifies the same single site in both apps. Mismatches and multi-site ambiguity require a better crosswalk. Do not rename existing business settings just to pass the check.
2. In the source app choose **Manage connections**, the business, the workflow and the exact receiving installation. Confirm the shared site, then select both records. Codes preserve leading zeros. The picker omits duplicate codes, demo records and non-eligible rows.
3. Select required fields. Review the effect and chosen local keys, add an expiry if needed, preview the mapping and approve read-only enrolment.
4. Request the current values from the receiving app. A lookup grants no write or forwarding capability. References are opaque per link and revision. The host rechecks the site, backend, owner, grants, selected fields and versions on inspection. Changed mappings require a fresh preview. Revocation invalidates the old revision.

## Reviewed mappings

| Route | Exact crosswalk | Site settings |
| --- | --- | --- |
| C035 | Cleaning site to solar site | business_name / company_name |
| C041 | Drawing project to construction project | practice_name / business_name |
| C071 | Pool code to tyre vehicle external reference | default_depot / business_name |
| C151 | Irrigation meter to utility water meter | property_name / site_name |
| C174 | Salvage tag to procurement product | yard_name / studio_name |
| C187 | Boarding horse to lesson horse | facility_name / school_name |
| C210 | Active sample code to garment code | showroom_name / studio_name |
| C259 | Voice take to logged studio take | studio_name / studio_name |
| C269 | Import code to local scenario for a current outcome | practice_name / workspace_name |
| C342 | Operator code to supplier code | centre_name / agency_name |
| C432 | Hosting client code to support client code | agency_name / provider_name |

C435 stays unavailable. FL-216 records build-level approval. Its decision manifest covers counts and exceptions. The criteria reference on a scenario is optional and editable, and the approval does not pin an approved schema revision. Wait for a verifiable schema approval before presenting one to FL-217.

## Tests

From the repository root with the reviewed staged packages in place, run

```powershell
$env:FORMLOGIC_SPECIALIST_PROJECTS='1'
python scripts/test-workspace.py --projects .git/workspace/staged tests/Integration/AuthorityLookupTest.php
```

All 11 installed-pair tests passed, with 441 assertions. The test installs real packages and seeds synthetic rows in isolated databases. It uses the actual host service from discovery through choices, exact matching, digest approval, receiving-side inspection, stale-version detection and revocation. Test data also exercises the exclusions recorded per route. No production deployment or real customer records are involved.

From `formlogic/ui`, run `node node_modules/vitest/vitest.mjs run src/components/apps/WorkspaceConnections.test.tsx`. The component tests exercise site confirmation and withdrawal for each picker. The PHP tests cover the matching service independently. No claim is made that every screen of every guest was browser-tested.
