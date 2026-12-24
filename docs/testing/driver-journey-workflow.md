# Driver journey start and arrival

This change uses the existing 16-migration schema. No migrations are required.

## Workflow

Driver navigation is Home / Routes / Handovers. Routes uses delivery-week buttons and a mandatory approved-route selection. The selection is stored per authenticated user in session storage and is revalidated on every request. Handovers retains its route-scoped receipts, Worker/NET search and immutable partial-receipt history. Its fixed action now opens Routes, where the functional journey controls live.

The swipe control requires a deliberate drag of at least 90% of the track and release. Clicking and short drags do not start a journey. Keyboard users can move the handle with Right Arrow and confirm at the end with Enter. A successful start redirects to Map. The server locks the Driver, route and assignment, checks the business date, vehicle, stop order, leave/conflicts and all required receipt stages, and records a single journey.started audit. Retrying an already active valid journey preserves started_at and creates no second start audit. Route approval and manufacturing progress remain unchanged.

Full and explicitly finalized partial receipts complete the Company receipt stage. Not-received NETs remain Company shortages and cannot be re-offered. Pending or unresolved receipts, or another stock needing its initial receipt, block start.

Map uses the server-approved warehouse and ordered Worker coordinates through the existing backend ORS directions service. No optimization occurs and no ORS key is sent to the browser. Map errors can be retried; no straight-line route is presented as road directions. Back returns to Routes without cancelling. Active Routes shows Open Route Map instead of Start.

## Arrival policy

Approved limits: at most 100 m from the saved manufacturing point, reported GPS accuracy at most 50 m, and reading age at most 60 seconds. Future, missing, stale, inaccurate and distant readings are rejected by the backend. Browser GPS is operational evidence and is not spoof-proof.

The existing legacy arrival endpoint also enforces this policy. Arrival checks the authenticated assigned Driver, current active journey and exact next stop, and reuses the transactional visit service and its duplicate prevention. It records arrived / arrived_at only, plus an audit describing the GPS check. It does not create GPS telemetry, transfer NET custody, complete a stop or advance the route. It redirects to the current route and Worker's stock in New Stock Delivery. Worker receiver verification is unchanged.

## Local-only simulation

Simulation is OFF by default. It requires DRIVER_SIMULATED_ARRIVAL_ENABLED=true in the server process, application environment local or testing, and an actual verified loopback PostgreSQL connection on 127.0.0.1:5432 to iomdms_avishka_journey_demo in local browser mode, or iomdms_test only in testing mode. Other databases, Neon, production and the normal neon.local environment are denied even if a frontend flag or request parameter is forged. Existing environment files are unchanged.

For manual browser testing, use the separate ignored journey-demo profile and TEMP/Start-IomdmsJourneyDemo.ps1 after verifying its dedicated database. Never enable simulated writes on the preserved manual database. Do not opt in on shared Neon. The UI says Simulate Arrival - Test Mode. The audit explicitly records local_simulation, and no location_updates rows or fabricated GPS coordinates are created. Authorization, active journey checks, next-stop order and idempotency still apply.

## Supervisor progress and limits

Routes shows journey state separately from route approval. Completion percentage counts completed visits only; an arrived visit contributes zero completed stops. Current stop and Worker are included. Circular progress animates only when values change, respects reduced motion, and uses visible-page polling while scheduled/active journeys exist. Progress is loaded in batches, without a query per route.

Stop completion requires an explicit Driver action; Worker verification alone never completes a stop. Previous Stock Collection, return custody, finishing routes, earnings and payments remain outside this phase. Map tiles and browser GPS require suitable network/browser permissions. Actual mobile GPS and physical arrival remain manual acceptance tasks.

## Focused checks

Use only verified local iomdms_test with the existing-schema guard. Never run fixture tests on Neon or initialize/reset databases for this change. Relevant checks cover full/partial receipt readiness, idempotent start, pending/future/conflicting starts, own-route authorization, approved stop order, GPS limits, simulated-arrival isolation, immutable custody history and completion-only Supervisor progress. Browser smoke uses mocked mutation responses and GPS; it performs no actual shared journey or arrival writes.

## Explicit stop completion and progression

POST /driver/routes/{assignment}/stops/{stop}/complete validates the authenticated assigned Driver and serializes against receiver/transfer operations using advisory lock 81219001 and existing journey, stop, visit, Worker, stock, item and handover row locks. The UI and write path share StopDeliveryReadiness. All relevant stocks at the stop must be accounted for, including those outside the active stock filter or page. Independent Worker confirmations establish delivery; finalized Company shortages remain at Company and do not block completion. Pending or unresolved Driver-held NETs block it.

The action preserves arrived_at, records a real departed_at and the existing route_stop_completed audit, and safely replays identical completed requests without another timestamp or audit. The legacy depart endpoint enforces the same rule for pre-journey issuance contexts; older collection/return operations retain their existing rules. No custody or manufacturing records are changed by completion.

Success redirects to the journey map and uses the first incomplete approved stop. Road directions cover the leg from the preceding stop (or Company initially) to the current destination. Requests are deduplicated per assignment/destination. Completed stops use green checkmarks. Successful GPS or local simulated arrival creates a one-time browser navigation intent for the exact arrived Worker and stock; no NETs are selected or offered automatically.

Supervisor progress still counts completed visits only. At 3/3, the map shows All Stops Completed; the assignment remains in_progress with no finished_at. No demo stop is completed by development checks. Mutating integration tests use only verified loopback iomdms_test, with its existing schema and rollback fixtures. The browser progression smoke mocks every mutation.

Verification for this increment: 49 focused backend tests / 1,102 assertions passed (completion, journey, receiver custody and existing collection/return), together with 29 frontend tests and a fully mocked mobile progression check. Simultaneous multi-process completion was not exercised; advisory/row locking and duplicate-safe replay are implemented and repeated submissions are tested. The live local demo was inspected read-only: Kusum has 25 Worker-verified NETs, zero Driver-held NETs, an arrived visit with no departure and zero completion audits. No demo progression was executed.

The separately inspected legacy Distribution/RouteDeliveryTest.php remains at 26 passed / 11 failed. Nine cases omit the GPS inputs required by the earlier arrival change; one expects re-offering a finalized Company shortage; one expects HTTP 404 for a filtered unavailable assignment where the existing read model now returns an unselected HTTP 200 workspace. These older expectations were not rewritten as part of stop completion. The complete repository regression is not claimed green.


## Explicit Finish Journey

After all stops complete, the map shows the completed count and a green Finish Journey action with a separate Cancel / Confirm Finish dialog. Stop completion never automatically finishes the assignment. The finish POST requires the authenticated assigned Driver, a valid active new-stock journey, complete ordered visits, no conflicting active journey, no pending Company or Worker offers, and independently verified delivery custody for every relevant stock. It uses the shared advisory lock, Driver/route/assignment/visit locks and the existing Worker allocation/custody locks. Finalized Company shortages do not block finishing; unresolved Driver-held NETs do.

Only assignment status and a real finished_at are updated, with a journey.finished audit. started_at, route approval, stop timestamps, NET custody/manufacturing, distance and payment records remain unchanged. An identical retry verifies the recorded completion and preserves its timestamp and single audit. Completed assignments cannot restart, arrive or offer NETs. Driver Home/Routes show Completed and View Completed Route; the map is read-only and displays actual start/finish times in Asia/Colombo. Completed route geometry uses current saved Worker coordinates, not a historical GPS trace. Completed selections stop Driver polling; the existing Supervisor completed state shows 100% / 3 of 3 and does not keep an individual completed journey polling. Other active assignments may still require the shared Supervisor poll.

Focused verification: 55 backend tests / 1,251 assertions passed on actual local PostgreSQL 127.0.0.1:5432, iomdms_test, 16 existing migrations, transaction-only fixtures without migrations or schema resets. This includes full delivery, 3-stop completion with a 24/25 Company partial receipt, pending/arrived/skipped rejection, pending Worker confirmation and retained Driver custody rejection, ownership, conflicts, duplicate finish replay, preserved timestamps/history and Supervisor completed progress. Simulated finish timestamps remain real and completed custody evidence survives advancing the simulated business date. Twenty-nine frontend tests, TypeScript, changed-file formatting/lint, Pint, PHPStan and production build passed. A mocked Edge mobile/desktop smoke verified Cancel sends no finish, double click sends one finish, and the completed map has no mutation controls. It performed zero real business writes; actual simultaneous multi-process finishes were not exercised.

The isolated browser demo was inspected read-only for this increment: 6 users, 3 stocks, 75 NETs, 6 finalized receipts, 3 completed stops, assignment still in_progress, finished_at NULL. The developer must perform the final browser confirmation. No demo finish or custody mutation was performed. No collection, warehouse return or earnings functionality was added. The legacy test expectations documented above remain outside this focused check.

## Supervisor completion and custody history

Completed route cards put the existing circular progress indicator in the upper-right card body, while retaining the Journey: Completed and completed-stop summary below. View Route uses green completed home markers and a green road line. Stop rows expand to show recorded arrival/completion times, separate Company and Worker receipt stages, current verified custody counts and exact not-received NETs. These details are read-only and scoped to the authorized Supervisor zone and assignment. Road preview requests skip the history enrichment to avoid redundant custody queries.

Stock cards retain canonical custody counts and display a concise current-state badge. Pending or reviewed evidence takes priority over ownership labels. A History action loads the existing authorized stock-details endpoint on demand and displays Company-to-Driver and Driver-to-Worker offers and independent confirmations, actors, Asia/Colombo timestamps, verified counts and expandable NET numbers. Finalized missing NETs are shown as historical not-received outcomes, with responsibility retained by the sender. No custody, schema or historical receipt records are rewritten by this presentation.

## Integration verification ? 24 December 2026

The final targeted verification passed 130 backend tests / 1,628 assertions and 44 frontend tests. Backend fixtures used the actual isolated local PostgreSQL database iomdms_test on 127.0.0.1:5432 with 16 existing migrations, transaction rollback mode and no schema initialization, reset or migration. Coverage includes full and partial receiver confirmations, immutable handover records, permanent Company-shortage exclusion, own-route/own-Worker authorization, Worker custody/week filtering, journey start/GPS/simulation, sequential stop completion, explicit finish and completed Supervisor progress/history. No shared Neon, manual-demo or journey-demo records were changed by these checks.

TypeScript, Pint on reviewed PHP files, PHPStan using the repository's configured production paths, formatting/lint on the reviewed frontend files, production build and Git whitespace validation passed. The build retains the existing optional fontaine and chunk-size notices. PHPStan does not configure Pest test files as analysis targets; tests are verified by Pest and Pint.

The mocked Edge presentation smoke passed for the top-right 100% widget, retained summary, three green completed home markers and road line, default-collapsed stop details with expand/collapse, full/partial custody badges, full/partial history with exact missing NETs and actor/time labels, and mobile overflow. All application requests were intercepted; it performed zero real business writes. Prior journey/mobile smoke evidence above is retained. This is focused verification, not a claim that the entire legacy test suite passes; the previously recorded RouteDeliveryTest expectations remain outstanding. No simultaneous multi-process finish test or production-scale performance claim is made.
