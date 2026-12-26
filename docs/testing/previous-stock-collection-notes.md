# Previous Stock Collection: local acceptance

The current journey delivers current-week stock and collects the immediately preceding delivery week's original stock. Original stock IDs/weeks, receipts, manufacturing sections and defects are retained. Stop order comes from the approved route.

## Essential migration

`2026_12_26_000000_protect_receiver_verified_worker_collections.php` extends immutable receiver verification to new Worker-origin collections using **protocol version 2**. Legacy version 0/1 collections are preserved without reclassification. Existing delivery protections remain intact. No tables or columns are added; no records are deleted. The forward-only migration transactionally extends receiver/provenance triggers and permits unfinished finalization only after independently confirmed collection.

After target-specific approval, backup and verification of actual connection identity, the isolated demo command is:

```powershell
php artisan migrate --env=journey-demo.local --path=database/migrations/2026_12_26_000000_protect_receiver_verified_worker_collections.php
```

Check inherited connection variables and verify `current_database()`, server address and port immediately before running. No unrestricted migrations or resets. The feature does not automatically migrate Neon, manual or browser-demo databases. Collection offers fail closed without the prerequisite constraint. Fresh installations include the migration through the existing manifest. The historical SQL bootstrap/reference is not a replacement for versioned migrations.

## Integrity contract

- Only the owning, active, onboarded Worker offers previous-week NETs at their currently arrived stop on the active journey.
- The assigned Driver independently confirms each NET. Pending offers leave custody unchanged. Unchecked NETs require acknowledgment and an explanation and remain Worker-held.
- Stock/item locks and the shared transaction lock protect offers, confirmation and stop progression. Duplicate pending offers and conflicting retries are rejected; identical receipt retries are harmless.
- Full, partial and failed collections finalize every offered outcome. An explicit non-transfer is accounted for for this journey and cannot be offered again in this collection context.
- Accepted completed NETs retain manufacturing status, progress and completion timestamps. Accepted unfinished NETs become `partially_completed` with actual progress preserved. Sections and defects remain intact. Pending offers block manufacturing writes.
- `not_manufactured` material can return for inspection. Cancelled material remains blocked until an explicitly authorized, traceable return policy is provided; it is never silently considered collected or ignored for readiness.
- No collection creates a Company return, quality verification, earnings or payment.

## Completion and manual acceptance

Both current-stock delivery and applicable previous-stock collection must be accounted for. Pending offers or unaccounted Worker-held previous NETs block Complete Stop. A finalized partial/failed collection is an auditable accounted outcome. No previous stock means no collection requirement.

The explicit Complete Stop action preserves real timestamps and returns to the map, highlighting the next approved stop without auto-arrival. Collected NETs cause the final map to show **Return Collected Stock to Company — Next Step**. Finish Journey is blocked in the backend until the separate Company-return responsibility exists.

Developer checklist:

1. Confirm local demo identity and the simulated 4 January 2027, 08:00 Asia/Colombo banner.
2. Select the existing approved January route, check final Company receipts and start manually.
3. Arrive at the first approved stop using valid GPS or allowlisted simulation.
4. Offer current-week NETs and independently verify them as the Worker.
5. As that Worker, select Previous Weeks and the original December stock. Prepare Previous Stock for Collection, select individual NETs/Select All, review and offer.
6. Confirm custody and manufacturing remain unchanged while pending.
7. As Driver, open Previous Stock Collection and Verify Collection. Confirm a full or acknowledged partial receipt and inspect exact accepted/unaccepted numbers.
8. Confirm accepted NET custody, preserved unfinished progress, open defects and immutable history.
9. Complete Stop after both responsibilities are accounted for; verify map advancement without auto-arrival.
10. Repeat in approved sequence. Verify collected quantities and the pending Company-return step, without a Finish Journey bypass.

Browser actions belong to the developer. Automated fixtures use only verified loopback `iomdms_test` with transactional rollback, never demo or shared data.

## Continuation verification — 26 December 2026

The resumed implementation fixes a delivery-readiness integration defect: previous-week stocks referenced by collection handovers must not enter the current-stock delivery readiness calculation. Both responsibilities are checked independently before Complete Stop. Finish Journey also rechecks unaccounted collection requirements. The collection view now exposes the same guarded Complete Stop action, and Worker next-step labels reflect arrival, preparation and finalized collection states.

Focused regression: **204 backend tests, 2,853 assertions**, zero failures; **69 frontend tests**, zero failures. TypeScript, targeted PHPStan, Pint, formatting, lint, production build and Git whitespace checks passed. The build retains non-blocking font-optimization and chunk-size warnings.

The combined HTTP/service regression starts an approved fixture journey, verifies arrival, delivers current-week NETs with independent Worker confirmation, rejects early stop completion, creates a separate previous-stock offer, verifies a partial collection, permits explicit stop completion and redirects to the map with the next approved Worker still pending. Historical and new stock weeks remain distinct. Additional cases cover immutable history, failed receipts, completed/unfinished/defective/not-manufactured material, cancelled-material rejection and Company-return completion blocking.

Read-only demo verification confirms `127.0.0.1:5432/iomdms_avishka_journey_demo`, private business time **4 January 2027, 08:00 Asia/Colombo**, collection safeguards available, and the existing January assignment still scheduled with no start/finish time. Actual approved sequence is **Rupawathi Perera → Onethra Thilindi → Kusum Renuka**. Driver and Supervisor each receive three previous-stock cards; Kusum's historical stock remains under its original week. Fingerprints of stocks, NETs, sections, discrepancies, handovers/items, route assignments/visits and audit logs match the preserved checkpoint. No demo journey, arrival, offer or receipt was executed by the continuation.

The browser login endpoint responds HTTP 200 on port 8019. End-to-end manual acceptance remains with the developer. Company return and subsequent Supervisor manufacturing verification are intentionally outside this phase; collected material blocks Finish Journey. Cancelled-material return still requires an explicitly authorized disposition policy.
