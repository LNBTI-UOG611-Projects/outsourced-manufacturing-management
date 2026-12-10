# SCRUM-40 Mobile Driver Route Workspace Test Report

**Date** 10 December 2026 | **Branch** `work/vismal` | **Status** Accepted for independent module delivery. M01 through M23 passed.

## Implementation and business rules

| Rule | Result                                                                                                                                                                        |
| ---- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| BR01 | GET endpoints require authentication, verification, active session, Driver role and active staff with Delivery Staff subtype.                                                 |
| BR02 | All assignment queries use authenticated Driver identity. Foreign and missing details return 404.                                                                             |
| BR03 | Existing mobile shell retained. Home and Route highlight by URL, including details. More highlights while open. Existing placeholders and account actions remain.             |
| BR04 | Home shows real non-cancelled counts for today, future scheduled count, up to five of today's rows and the priority journey.                                                  |
| BR05 | My Routes uses cards, exact date and status filters and deterministic 12-row pagination.                                                                                      |
| BR06 | In progress, then today scheduled, then future scheduled. Ties break by date and assignment UUID. Multiple active records display a warning. Past scheduled rows are overdue. |
| BR07 | Details show route, zone, date, status, saved stop count, assigned vehicle and recorded journey times. Vehicle ownership or route approval inconsistency produces a warning.  |
| BR08 | Saved order is presented as stored with NULL last and UUID tie-break. Empty, missing, or nonconsecutive order warns.                                                          |
| BR09 | Scheduled and active details show registered Worker names, addresses and coordinate availability. Zero is valid.                                                              |
| BR10 | Completed and cancelled payloads omit address and coordinate keys in PostgreSQL. Registered locations are current values. Historical location snapshots are unavailable.      |
| BR11 | Visit status and timestamps join by assignment, route and stop. Missing live visits with a saved sequence display Pending. Missing historical visits display Not recorded.    |
| BR12 | Workspace has three GET routes, no execution controls and no domain mutation or mutation audit.                                                                               |
| BR13 | Fresh requests reflect committed reassignment and cancellation. Cancelled records stay scoped to the recorded Driver.                                                         |
| BR14 | Sticky header and safe-area bottom navigation retained. Forms and cards wrap on narrow displays. Device and keyboard checks remain in browser acceptance.                     |
| BR15 | Existing authentication and history protections remain in place. No service-worker or offline feature was added.                                                              |

Endpoints are GET `/driver/dashboard` (`driver.dashboard`), GET `/driver/routes` (`driver.routes.index`) and GET `/driver/routes/{assignment}` (`driver.routes.show`). Driver and staff checks scope the assignment query. The detail statement joins route, zone, vehicle and visits and projects allowed Worker information from one PostgreSQL snapshot, without read locks. A read already in progress may return an authorized pre-change snapshot. Separate Home statements may reflect slightly different committed moments under concurrent changes, but each remains Driver-scoped.

Scheduled dates and dashboard day boundaries use application UTC, matching SCRUM-39. Recorded timestamps display in UTC. Align this with D2's Sri Lanka business-day convention before integrated execution. The existing middleware applies private/no-store and Inertia history encryption on secure contexts and loopback. Protected Driver history restores force a fresh request, including persisted-page restoration. The existing cross-tab identity checks remain in place. No protected prefetch or service-worker storage was introduced. The isolated distribution-spike service worker does not cover these routes. Previously displayed information cannot be remotely erased.

SCRUM-40 introduces no operational writer. Authoritative Driver and Worker availability, journey start/finish, Google Maps, optimization, distance, GPS, individual stop execution and stock handovers remain separate. D2 takes Driver before route and assignment before vehicle. SCRUM-39 orders those locks differently and uses a lifecycle gate. Reconcile both before their execution writers operate together.

## Verification

| Check                                                                                                       | Actual result                                                                                                                                                                                                     |
| ----------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `php artisan test --compact tests/Feature/DriverRouteWorkspaceTest.php`                                     | PASS, 5 tests and 210 assertions.                                                                                                                                                                                 |
| `php artisan test --compact`                                                                                | PASS, 185 tests and 1,962 assertions. Initial full run exposed an existing role test whose Driver lacked the now-required staff/subtype records. The test retained its assertions and now supplies valid records. |
| `vendor/bin/pint --dirty --format agent` and `vendor/bin/phpstan analyse --memory-limit=512M --no-progress` | PASS.                                                                                                                                                                                                             |
| `npm run types:check` and `npm run check`                                                                   | PASS.                                                                                                                                                                                                             |
| `npm run build`                                                                                             | PASS. Existing optional Fontaine warning.                                                                                                                                                                         |
| Markdown formatting and Git whitespace                                                                      | PASS.                                                                                                                                                                                                             |

Independent HTTP sessions and a separate PostgreSQL coordinator on verified local `iomdms_test` exercised a controlled fixture. The test-only router paused a request after the staff eligibility statement and before the detail query. PostgreSQL reported one waiter in each overlap. The coordinator used SCRUM-39-compatible route, Driver, vehicle and assignment locks for the controlled row changes. These trials verify fresh read behavior rather than the operational writer workflow. The temporary router, workers and fixtures were removed.

| Trial | Observed result                                                                                                                                                      |
| ----- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| R01   | Original Driver saw the assignment before reassignment and received 404 afterward. New Driver saw it. Fresh dashboard and registry results moved with ownership.     |
| R02   | Registered address was present before cancellation. After cancellation, the recorded Driver received HTTP 200 with historical status and no protected location data. |
| R03   | A password-fingerprint revocation caused HTTP 401 on Home, registry and detail JSON requests.                                                                        |
| R04   | Both overlaps returned committed post-change state: 404 after reassignment, 200 with location suppressed after cancellation.                                         |

On the loopback demo, Taylor had 19 assignments and the sampled detail had three stops. Five authenticated HTTP requests per page returned 200. Min/median/max in milliseconds were Home 612.6/724.2/1061.9, registry 635.7/659.0/687.2 and detail 565.8/594.9/639.1. A separate instrumented local test request per page observed 10, 8 and 7 total SQL statements respectively, including auth/session checks. Details aggregate stops in one statement, and neither dashboard nor registry runs per-card queries. These are synthetic single-client measurements, with mixed local workload and no production load or response-time acceptance threshold applied.

## Demo preservation and browser steps

Verified local `iomdms_vismal_demo`. Both archives were listed and fully decoded, before fixtures `iomdms_vismal_demo-ef8464636dec.dump` and after fixtures `iomdms_vismal_demo-1224743b153a.dump`. The 35-table row comparison preserved every pre-existing record, including the S39 acceptance journeys, their audits and protected GPS record, and S38 Draft. Added one zone, three Drivers with owned vehicles, three Workers with staff/subtypes, seven routes, 21 stops, 20 assignments and two visits. No fixture audit was added. Development was outside the write scope.

Sign in at `http://127.0.0.1:8020/login`. Use separate browser profiles. Taylor, Robin and Empty use `s40.taylor@example.test`, `s40.robin@example.test` and `s40.empty@example.test`; passwords supplied separately. Home is `http://127.0.0.1:8020/driver/dashboard`, and My Routes is `http://127.0.0.1:8020/driver/routes`. Unless specified, use Taylor. Every checklist item expects zero domain writes and zero new mutation audits.

| ID  | Steps and expected result                                                                                                                                                                      |
| --- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| M01 | Sign in and open Home. See Hello, S40 Taylor and the populated dashboard.                                                                                                                      |
| M02 | Inspect Today's assignments using 10 December 2026 UTC. Expect count 2, S40 Active and S40 Today.                                                                                              |
| M03 | Inspect Upcoming. Expect one future scheduled journey, S40 Upcoming on 17 December 2026.                                                                                                       |
| M04 | Check the prominent card. S40 Active takes priority over S40 Today and Upcoming.                                                                                                               |
| M05 | Click Route in the bottom bar. My Routes opens and Route is highlighted.                                                                                                                       |
| M06 | Set 10 Dec 2026 and Scheduled, then Apply filters. Only S40 Today appears. Set 1 Jan 1999 for the empty state, then Clear filters. Check Next for page two.                                    |
| M07 | Open View route for S40 Active. Expect S40 Demo Zone, 10 Dec 2026, In progress, S40-TAYLOR and three stops.                                                                                    |
| M08 | Inspect saved positions. Expect S40 North, S40 Lake, S40 Missing at 1, 2 and 3.                                                                                                                |
| M09 | Inspect S40 North and Lake. Their current registered addresses and 0/79.9 coordinates show.                                                                                                    |
| M10 | On S40 Active confirm North is Completed with arrival and departure, Lake Arrived with arrival, Missing Pending without a recorded time. Times show UTC.                                       |
| M11 | Return to My Routes and open S40 Incomplete, dated 19 Nov 2026. Expect overdue status, an incomplete saved order, No saved sequence on Missing and missing coordinates.                        |
| M12 | Open S40 Completed (3 Dec) and S40 Cancelled (26 Nov). Worker names and historical summaries remain. Addresses and coordinates are absent and missing visits say Not recorded.                 |
| M13 | Inspect the detail controls. Back to My Routes remains available. Journey execution, stop actions and GPS controls are absent.                                                                 |
| M14 | Copy Taylor's S40 Active detail URL. Sign in as Robin in a separate profile and open it. Expect 404. Robin's My Routes contains only S40 Robin.                                                |
| M15 | Sign in as Empty. Open Home and Route. Expect zero counts, no current/upcoming journey and an empty registry.                                                                                  |
| M16 | Sign in separately as the established synthetic Admin, Manager, Supervisor and Outside Worker. Open Home, My Routes and Taylor's S40 Active detail directly. Expect twelve HTTP 403 responses. |
| M17 | Review R01-R04 above for controlled reassignment, cancellation and revocation. No manual mutation of a demo fixture is required.                                                               |
| M18 | As Taylor open More, My Profile, Security, Notifications and Logout. Keep account fields unchanged. Verify a fresh private URL redirects to login after logout, then sign back in.             |
| M19 | Set the viewport to 360 px. Open Home, Route and S40 Active. Verify readable cards, filters and bottom navigation with no page overflow.                                                       |
| M20 | Repeat at 390 px. Check Route stays highlighted on the detail page.                                                                                                                            |
| M21 | Repeat at 480 px. Scroll to the final stop and verify bottom navigation does not obscure it.                                                                                                   |
| M22 | Repeat at 820 px and desktop width. Tab through filters, cards, Back and More. Verify visible focus and fixed navigation.                                                                      |
| M23 | After acceptance, compare the demo to the post-fixture archive. Expect zero added, modified or deleted domain rows and zero new mutation audits. Session activity is outside this comparison.  |

## Final acceptance

The developer confirmed M01 through M22 individually as PASS on 10 December 2026, including all 12 unauthorized-role HTTP 403 responses, mobile widths 360, 390 and 480 px, tablet, desktop and keyboard navigation. No developer observations were reported.

M17 combines the earlier controlled HTTP reassignment and cancellation privacy trials with manual checks of current assignments, cancelled history and cross-Driver denial. No new browser reassignment or cancellation occurred.

### M23 read-only verification

**PASS.** The actual connection was local PostgreSQL `iomdms_vismal_demo`. The post-fixture, pre-browser archive `iomdms_vismal_demo-1224743b153a.dump` matched SHA-256 `19d07791804f03f2147d303c56db76e3f320b4951e0beeb5fd6596a6f62f5b39`. The row-multiset comparison across all 35 domain tables found zero additions, modifications or deletions. The 44 assignments, two visits and 41 audit rows matched exactly. Schema definitions, public table contents and all seven migration rows matched. Browser session infrastructure is separate from operational domain records. Verification used read-only access, and development was outside its scope.

All S40 accounts and staff profiles, owned vehicles, current and future journeys, completed and cancelled histories, incomplete route, Robin's assignments, stops and Worker locations matched. S40 Active (`b742fe96-0953-4abb-b8a6-9534f9ce36d8`) remained In progress for Taylor in S40-TAYLOR. Saved positions were North, Lake and Missing. North's Completed arrival and departure and Lake's Arrived timestamp were preserved. Missing retained NULL coordinates and no visit row. Pending is a display fallback. Historical location privacy leaves the registered location records intact.

The comparison also preserved SCRUM-36 ownership, statuses and audits, SCRUM-37 routes, zone assignments and audits, and S38 Draft's Proposed status in S37 North Zone, Cara/Ben/Missing order, retained stop identities, NULL optimization fields and three audits. Both S39 Main acceptance assignments and all five journey audits matched, including the Cancelled original (`62d9442b-4d99-4669-a487-6ea780405b68`) and Scheduled replacement (`3eeed3f1-64f9-4ad3-91bf-6c394cedcff2`) on 24 December for Beta with S39-BETA and all eight protected fields NULL. The protected S39 Historical journey and its GPS row matched. Workforce, stock, manufacturing, GPS and financial records had no changes.

### Final technical review

The eleven-file review found no new material defect. Role and staff eligibility, personal scoping, detail non-disclosure, date/filter behavior, actual visit relationships, location response filtering and read-only routes remain in place. Driver Home, My Routes and detail history restores add a fresh request. The existing handling for other role destinations is retained. The role authorization test adds the required Driver staff fixture with the original authorization assertions intact.

The focused, full-regression, controlled HTTP and performance results above are retained evidence. Tests were not rerun during final verification. Markdown formatting and Git whitespace checks were rerun. The isolated test database previously returned to 35 domain tables, seven migrations, zero domain rows and an unused net-number sequence.

Authoritative Driver and Worker availability remain integration dependencies. Unknown Driver availability blocks SCRUM-39 allocation, and synthetic positives are demo data. D2's Driver-before-route and assignment-before-vehicle ordering must be reconciled with SCRUM-39 before concurrent integrated writes. D2's Sri Lanka business date also needs reconciliation with the current UTC convention. Protected history restoration is subject to browser behavior, and previously displayed data cannot be remotely erased. There are no start, completion, stop execution, GPS or stock mutation actions in SCRUM-40.

## Changed files

- `app/Http/Controllers/DriverRouteWorkspaceController.php`
- `routes/web.php`
- `resources/js/components/application/driver-bottom-navigation.tsx`
- `resources/js/components/application/driver-journey-card.tsx`
- `resources/js/lib/authentication-history.ts`
- `resources/js/pages/driver/dashboard.tsx`
- `resources/js/pages/driver/routes.tsx`
- `resources/js/pages/driver/route-details.tsx`
- `tests/Feature/DriverRouteWorkspaceTest.php`
- `tests/Feature/RoleAuthorizationTest.php`
- `docs/testing/scrum-40-driver-route-workspace-test-report.md`
