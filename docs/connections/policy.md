# Connection field and release checks

The [baseline](design/connections.json) describes proposals. Only a reviewed host adapter can bind its fields. This library has no discovery, activation, storage or destination write path. The test examples use invented values.

## Calling from a trusted adapter

```php
$entry = RouteCatalogue::entry('C153');
$bindings = ['asset_ref'=>['origin'=>'source','class'=>'asset']];
$route = FieldContract::fromDesign($entry, RouteCatalogue::types(), $bindings, ['asset_ref']);
$selected = ['asset_ref']; // explicit saved consent
$context = [
    'source_business'=>'B','destination_business'=>'B',
    'source_site'=>'Site A','destination_site'=>'Site A',
    'source_install'=>'A','destination_install'=>'B','actor'=>'operator',
    'read'=>true,'active'=>true,'owners_approved'=>true,'grants_current'=>true,
    'versions_current'=>true,'mapping_verified'=>true,'authority_verified'=>true,
    'grants'=>['lookup'],'permitted_fields'=>['asset_ref'],
];
RoutePolicy::authorizeRead($route, 'lookup', $context, $selected);
$view = RoutePolicy::project($route, 'lookup', $context, $selected, ['asset_ref'=>'00007']);
```

In operation the host must supply **fresh** decisions and exact IDs from both installation grants, membership, package revision, selected site, single authority, feature controls and committed source state. Never accept this context, the definitions, scope, timestamps or alias bindings from an HTTP body or guest. Check before reading any records. Rebuild context and recheck at each subsequent release, export, approval and retry. A positive result permits only the returned source projection. Destination-local mappings stay on the receiving side. The host separately handles consent digest, concurrency, history, idempotency and the actual destination action.

The maximum fields come from the design. Each binding narrows these with origin, semantic class and constraints. The user starts with an empty selection. The adapter supplies mandatory keys and must reject missing inputs. Exact selected keys must be supplied on the correct side. A local entry takes the shape `['value'=>'0400','authority'=>'B','revision'=>9]`, with the corresponding `local_revisions` value from the host. Classes and modes are closed allowlists in [RoutePolicy](../../formlogic/backend/src/Services/Workspace/RoutePolicy.php).

- Codes, currencies and units need a reviewed list of `values`. Quantities use plain decimal strings and a separate exact unit. Set the binding's `scale` and `unit`. Minor amounts are safe integers carrying an explicitly selected currency with the binding's approved `currency` and `scale`. Supported currencies follow the existing quarry and timesheet projects. No conversion is assumed.
- Integers require both `min` and `max`. Identifiers remain strings. Booleans require true or false. The only text fields accepted from this design are serial, ISBN and year identifiers. A private reference may be narrowed to a scoped alias using `as_alias` and an independently verified host binding.
- Instants use `['value'=>'2026-04-05T02:15:00+11:00','zone'=>'Australia/Sydney']`. The offset must match the local clock at that instant. Results retain the zone and UTC timestamp. Date and instant ranges require increasing endpoints. Standard start and end pairs are recognised. Pass other pairs as the fifth argument to `fromDesign`.

Lookup accepts only lookup. Other modes require explicit scoped propose, review, reject, accept, apply or export grants. The policies intersect even when a mode already implies one of them. A proposal cannot confer application rights. Finance requires distinct reviewers. Finance with ledger permits evidence only. Other posting corrections require the original receipt. Handoff permits a route, consignment and time window. Vacancy requires current free capacity, expiry and an atomic action owned by the source calendar for a reservation. Workforce sharing is limited to published scheduling or eligibility. Private checks include a named reviewer, separate release actor role, purpose, expiry, preview, restricted audit and alias status. See [focused guard tests](../../formlogic/backend/tests/Unit/RoutePolicyTest.php).

## Reproduce the policy report

From `formlogic/backend` in PowerShell, set the report flag for the test process only.

```powershell
$oldEvidence = $env:FORMLOGIC_ROUTE_EVIDENCE
try {
    $env:FORMLOGIC_ROUTE_EVIDENCE = '1'
    php -d xdebug.mode=off vendor/bin/phpunit tests/Unit/FieldContractTest.php tests/Unit/RoutePolicyTest.php tests/Unit/RouteInventoryTest.php
} finally {
    $env:FORMLOGIC_ROUTE_EVIDENCE = $oldEvidence
}
```

[Generated cases](../../formlogic/backend/tests/Unit/RouteInventoryTest.php) pin both endpoint regression rules and use a synthetic selection, purpose and permission context for each route. They exercise payload shape, grant revocation, site, business, stale versions, disconnected and disabled state, denied command, unselected data and repeatable projection. [Evidence](policy-evidence.json) records 450 guard passes and 438 allowed synthetic projections. Twelve workforce fixtures remain blocked. Their candidate fields do not demonstrate a permitted time window, availability or eligibility in these tests. Seek a published availability or eligibility operation before exposing anything.

These tests do not run either endpoint's business rule or prove installation, delivery, crash replay or real data access. Those checks need independent adapter evidence.
