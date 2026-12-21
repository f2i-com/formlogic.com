# Site-specific connections in the owner wizard

These three links use the current connection wizard, owner grants, business membership, exact site checks and pinned local guest packages. No installation is enrolled automatically. Each side must belong to the same owner and be an independent primary installation with completed setup. New connections default to read access. An owner must explicitly confirm the site and fields, then review and approve the mapping. A changed guest version, record, site, grant or mapping can invalidate the link. Pause it and preview the corrected mapping again.

See [cards.json](cards.json) for the per-route evidence, permissions, data paths and tests. [RouteCards](../../formlogic/backend/src/Services/Workspace/RouteCards.php) verifies the official route, source and destination hints, policy intersection, required fields and installation identities. It uses fixed, parameterised read-only queries and computes an opaque evidence digest at mapping time. It rereads the source before returning a projection. The host keeps the approved mapping keys, revisions and digest. It stores no read-only lookup payload.

## Room AV check · C089

1. In FL-055 choose a confirmed future meeting or boardroom booking. Match the operational FL-219 AV room with the same text code. The coworking site address and AV building site must agree. The original AV pack has a slug-only manifest. The host verifies its generated installation ID and reviewed backend.
2. Enter the site's IANA time zone. Reject clock changes that would make either time ambiguous, a nonexistent time, changed duration, conflicting AV calendar entry, insufficient capacity or cancelled meeting. Confirm the required room, opaque booking reference and time window.
3. After activation, review and enable requests separately. The sender submits one request for this booking. The receiver can acknowledge it or decline it with a coded reason. The review uses the current mapping on both sides. Repeated sends resolve to the same event. Pausing holds an unreviewed request.
4. This is a host review workflow. Neither calendar, payment state nor AV equipment changes. The AV operator schedules work independently. See [RoomReview](../../formlogic/backend/src/Services/Workspace/RoomReview.php).

## Delivery proof · C321

Pair the FL-033 delivery with the FL-035 consignment. The dispatcher depot and freight origin depot must agree. The unique courier external reference must exactly match the receiving consignment number including leading zeroes. Every piece must have reached delivered status and there must be one final receipt tied to a successful attempt. Ambiguous, partial or unresolved deliveries are excluded.

Only the receiver can request the current result. It contains link-specific consignment and receipt aliases and the verified UTC delivery time. Receipt photos, signatures, people, contact details, addresses, fees and payment status are excluded. The lookup cannot authorise collection, delivery or entry.

## Calibration status · C362

Pair a unique FL-100 gauge tag with a single active FL-243 unit at its enrolled site. An active location must match the default site, and internal or demonstration records are excluded. Choose an expiry within the current check period and confirm the period yourself. The host checks expiry and mapping freshness on every inspection.

The receiver sees a scoped gauge reference and the latest unambiguous calibration or repair recheck result. An active hold takes precedence over a recorded pass. The guest records a calendar date without a time, so the lookup omits `checked_at`. Only the as-of time describes when FormLogic fetched the result. There is no certificate, equipment release or inventory entry.

## Reproduction

Use the original privately staged packs. Run from the repository root.

```powershell
$env:FORMLOGIC_SPECIALIST_PROJECTS = '1'
python scripts/test-workspace.py --projects .git/workspace/staged tests/Integration/RouteCardsTest.php
Push-Location formlogic/ui
node node_modules/vitest/vitest.mjs run src/components/apps/RoomReview.test.tsx src/components/apps/WorkspaceConnections.test.tsx
Pop-Location
```

The installed tests invoke the real workspace service with a temporary owner, standalone installations, bootstrapped guests and synthetic records. The UI tests exercise the React controls with fixtures. These tests require no production account, deployment, live customer record or external message.
