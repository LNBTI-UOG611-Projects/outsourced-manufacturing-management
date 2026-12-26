# Driver Company return and independent Supervisor receipt

## Scope and preservation

This phase adds Driver-origin Company-return offers, independent receipt by the currently authorized Zone Supervisor and explicit Finish Journey after custody responsibilities are discharged. It reuses the existing stock, handover/item, discrepancy, route, visit and audit tables. Every original previous-week stock has a separate return header. No manufacturing-quality verification, earnings or payments are performed.

The Driver's existing approved journey, real start time and Worker visits remain intact. Company arrival is a separate audit event, never a fabricated Worker stop visit. All offer, arrival, confirmation and finish timestamps use real current time; the private business clock supplies operational date eligibility only.

## Essential forward migration

`2026_12_26_000001_protect_receiver_verified_company_returns.php` introduces protocol **3** for new Driver-to-Company handovers. It extends the existing immutable header/item and discrepancy-provenance triggers, preserving the earlier protocol-0/1 histories and protocol-2 Worker collections. It adds checks without adding tables or columns and is transactionally forward-only. Unexpected trigger definitions stop the migration. Fresh initialization includes it through the explicit migration manifest.

New returns start pending, retain immutable sender/receiver/stock/assignment identities, have no Worker visit ID, and require exactly one authenticated receiver result per offered item. Aggregate full/partial/failed status is derived from those results. Finalized records and item results cannot be edited or deleted. The pending-item unique index continues to prevent competing offers for a NET.

The migration is tested only on verified local `127.0.0.1:5432/iomdms_test`. It has **not** been applied to the browser demo, manual, ordinary development or shared Neon databases. The feature fails closed while `ck_company_return_receiver` is absent.

After separate explicit approval, verify the actual Laravel connection is loopback `iomdms_avishka_journey_demo`, review inherited DB variables/configuration cache, create and validate a recoverable local backup, and execute only:

```powershell
php artisan migrate --env=journey-demo.local --path=database/migrations/2026_12_26_000001_protect_receiver_verified_company_returns.php
```

Do not run unrestricted migrations or apply the unrelated pending sequential-stage migration as part of this command. Preserve the original SQL bootstrap and prior versioned migrations. The historical schema reference is not an upgrade mechanism.

## Warehouse arrival

The existing `SupervisorRoutePlanning::COMPANY` warehouse point is shared by the map, road directions and server-side arrival validation. After all Worker visits are completed, the assigned active Driver explicitly confirms Company arrival. GPS must be within 100 m, report accuracy at most 50 m and be no older than 60 seconds; future, stale, missing and inaccurate readings are rejected. These are operational checks on browser-reported coordinates, not spoof-proof evidence of physical presence.

The separate Simulate Company Arrival action requires the existing local-only simulation gate and verified allowlisted loopback database. Its audit records `local_simulation` with no GPS accuracy/capture time and creates no location telemetry. No arrival is recorded automatically by viewing the map or pressing a return-offer button.

## Return and shortage policy

Only independently collected NETs still held by the assigned Driver in this journey are eligible. The service locks the journey, original stock/items and authorized receiver under the existing shared custody advisory transaction lock. A unique, active, onboarded Supervisor must have effective authority over the route zone; that authority is checked again under locks at receipt, including duplicate replay.

The compact green-tick selection modal reuses the Worker collection offer component with an explicit Company-return purpose. Selected IDs alone are submitted. Pending offers transfer no custody. Supervisor receipt uses the shared checkbox verification component, supports Select All and exact full/partial/zero outcomes, and requires acknowledgment and an explanation for all unreceived NETs.

Unreceived NETs remain Driver-held. A linked open `missing_item` discrepancy identifies the actual receiving Supervisor and handover without assigning fault or changing manufacturing status. Duplicate confirmations do not create duplicate transfers, discrepancies or audit events.

**Strict closure policy:** partial/failed Company receipt does not discharge remaining Driver custody. The Supervisor must investigate and resolve the missing-item report before the Driver can make a separate corrective offer. Only subsequent physical Company receipt releases that custody. Earlier finalized partial/failed records remain unchanged and visible in history. No automatic cancellation or undocumented exception releases the Driver. If a different disposition/exception policy is needed later, it requires a separately reviewed workflow.

Finish Journey requires all Worker stops complete, all applicable delivery/collection outcomes accounted for, no pending return and independently verified Company receipt of every collected NET. Delivery-only journeys without previous stock retain their existing finish path. Finish is always an explicit Driver action; `started_at` is preserved, `finished_at` uses real time and route approval remains approved.

## UI and manual acceptance

- Driver map shows completed stop count and collected/Driver-held, offered, pending, Company-received and unreceived quantities. After the final stop, directions can return to the existing Company point. No GPS arrival is implied by displaying that leg.
- Company-return cards retain original Worker, NET type and stock week. History shows exact NET numbers, sender, receiver and real confirmation times.
- Supervisor Stock Custody exposes Pending Company Returns within existing week/route filters. Verify Return belongs only to the intended, currently authorized receiver. Physical receipt is explicitly distinguished from quality inspection.
- Finish Journey appears from server-derived readiness. Completed maps and return histories are read-only. Navigation remains unchanged.

After the separately approved demo migration:

1. Sign in as Kasun; open the existing January journey map. Confirm 3/3 completed Worker stops and actual collected quantities.
2. At Company, confirm GPS arrival or explicitly use the allowlisted demo simulation. Verify this creates no Company receipt by itself.
3. Select one original stock, choose actual NETs, review and Confirm Return Offer. Confirm pending custody remains Driver-held.
4. Sign in as the Veyangoda Supervisor; open Stock Custody, select the January route and inspect Pending Company Returns.
5. Verify physically received NETs. For any unchecked NET, review its exact number, provide an explanation and acknowledge non-receipt.
6. Confirm full/partial/failed outcomes, accurate custody, immutable history and linked missing reports. Manufacturing progress/completion/defects must remain unchanged.
7. For a shortage, confirm Finish remains blocked. Investigate/resolve it, then use a separate corrective physical offer/receipt; preserve the earlier partial record.
8. After all collected NETs are physically Company-held, return as Driver and explicitly Finish Journey. Confirm real finish time, preserved start time, approved route and read-only return history.

Automated browser previews use synthetic props and intercept every application write. They are UI checks and do not constitute developer acceptance of the live demo workflow. Automated backend fixtures run only on the isolated local test database; no browser-demo returns, receipts or journey completion are performed by the implementation task.

## Verified results — 26 December 2026

- Focused compatibility run: **174 tests, 2,744 assertions**, no failures. The final Company-return subset was rerun after adding completed-map warehouse geometry checks: **14 tests, 428 assertions**, no failures. These are overlapping runs, not additive totals.
- Frontend unit checks: **69 passed**. Synthetic browser checks passed for Worker collection and Driver Company-return selection on desktop/phone, and Supervisor partial Company receipt on desktop/tablet. Checks cover green ticks, whole-row interaction, exact submitted IDs, one scroll area and explicit shortage acknowledgment. Supervisor phone-width access remains blocked by the pre-existing workspace policy.
- TypeScript, Pint, targeted PHPStan, formatting, lint, production build and Git whitespace checks passed. Existing non-blocking font-optimization/chunk-size warnings remain.
- Only local `iomdms_test` received the new migration and transactional fixtures; its verified migration count is 22. No schema reset was performed. Browser demo remains at 20 migrations; the separate pending sequential-stage migration was not applied.
- Read-only local demo checks confirm `127.0.0.1:5432/iomdms_avishka_journey_demo`, private business time **4 January 2027, 08:00 Asia/Colombo**, January journey still `in_progress`, and Finish Journey blocked. Original-stock quantities are Kusum 25, Onethra 25 and Rupawathi 24: **74 collected NETs remain Driver-held**, with no Company arrival, return offer or Company receipt created by this task.
- Fingerprints of accounts, stocks, NETs, sections, discrepancies, handovers/items, assignments, visits, audit logs and monthly earnings match the preserved task checkpoint. The login page returns HTTP 200 at `http://127.0.0.1:8019/login`.

The new code centers on `CompanyStockReturn`, `CompanyReturnController`, the protocol-3 forward migration, `company-return-panel.tsx`, the reused collection-offer/receipt/history components, Driver map/Handovers read models and Supervisor Stock Custody. Focused backend fixtures/tests and the existing synthetic browser harness cover the integration. Existing uncommitted manufacturing and Give & Take changes were retained. No commit, push or branch change was performed.

## Final integration verification — 26 December 2026

The preceding results describe earlier checkpoints. The separately approved browser-demo migration has now been applied only to verified loopback `iomdms_avishka_journey_demo`, after a custom-format backup passed archive listing and full decoding. Its ledger contains **21 migrations**; the unrelated sequential-stage constraint remains pending there. All **36 domain-table fingerprints** matched before and after the migration. The **74 collected NETs remain Driver-held**, with no Company arrival, return offer or Company receipt submitted by the migration task. Both authorized return read models load, and the login endpoint returns HTTP 200. These read-only checks are not manual acceptance of the physical return workflow.

Final focused regression passed **189 tests and 2,992 assertions** on verified local `127.0.0.1:5432/iomdms_test`, using its existing 22-migration schema and transactional fixtures without a reset. After full PHPStan identified dynamic-DDL type errors, both new migrations were hardened to validate PostgreSQL function-definition results and execute the trusted dynamic DDL through PDO. The generated guard SQL is unchanged. A transactional predecessor-to-collection-to-return upgrade rehearsal was added; the final Company-return subset passed **15 tests and 468 assertions**. The subset overlaps the larger run and must not be added to it as a separate regression total.

All **69 frontend unit tests**, TypeScript, full PHPStan, changed-file Pint and formatting, application/changed-frontend-test lint, production build and Git whitespace checks passed. Repository-wide lint additionally reports pre-existing unawaited Node test promises in unrelated frontend tests; those files were left unchanged. Existing non-blocking font-optimization and chunk-size build warnings remain.

### Shared Neon synchronization: pending

The configured target is the existing pooled Neon endpoint for `iomdms_shared` on port 5432 with `verify-full` TLS and credentials present. DNS and TCP connectivity succeed, but the endpoint does not answer the PostgreSQL SSL negotiation request within eight seconds. A separate authenticated read-only probe was terminated after twelve seconds without a PostgreSQL result. No credential rejection or certificate validation error was received; neither credentials nor compute suspension can be confirmed from this failure.

No shared migration ledger or populated-data compatibility baseline could therefore be obtained. No Neon migrations, fixtures or business-data writes were performed. Before shared deployment, restore authenticated connectivity, identify the actual pending migrations, validate existing rows and trigger definitions, and obtain a verified backup/recovery path. Apply only reviewed forward migrations after those conditions pass. The feature deliberately fails closed where its prerequisite constraints are absent. Git integration does not certify shared-database readiness or complete live end-to-end acceptance.
