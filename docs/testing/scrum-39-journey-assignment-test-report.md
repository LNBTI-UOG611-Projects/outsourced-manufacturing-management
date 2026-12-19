# SCRUM-39 Journey Assignment Test Report

**Date** 10 December 2026 | **Branch** `work/vismal` | **Status** Accepted for independent module delivery. M01 through M22 passed.

## Implementation

| Rule | Enforcement                                                                                                                                                                             |
| ---- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| BR01 | Supervisors have current, inclusive-date zone scope. Managers browse all zones. Other roles are denied. Scoped reads and writes use the verified account and active-session middleware. |
| BR02 | An approved route must have a nonempty list with consecutive sequences and registered coordinates.                                                                                      |
| BR03 | A Driver needs the supported role, active verified account, active staff, Delivery Staff subtype and confirmed availability on the date.                                                |
| BR04 | The server derives the privately owned vehicle. The client cannot supply or transfer one.                                                                                               |
| BR05 | The owned vehicle must separately have stored Available status. Driver availability does not change stored vehicle status.                                                              |
| BR06 | Unknown availability blocks writes. Approved leave is an authoritative negative for dates within its inclusive interval.                                                                |
| BR07 | Today and future dates use the application's UTC date. The ISO weekday must match the zone delivery day.                                                                                |
| BR08 | Driver and vehicle conflicts cover all zones, including completed journeys on the same date and in-progress journeys on any date.                                                       |
| BR09 | Route and date are unique across non-cancelled journeys. Cancelled journeys free a slot.                                                                                                |
| BR10 | New journeys are Scheduled, set by the server. Strict payload validation rejects additional business fields.                                                                            |
| BR11 | Only scheduled journeys may change date or Driver. The route and UUID stay fixed. The vehicle is rederived and the server checks the original version.                                  |
| BR12 | Cancellation requires explicit confirmation, retains the record, and does not require Driver or vehicle availability.                                                                   |
| BR13 | In-progress, completed and cancelled journeys cannot be edited or cancelled. Route, stop and Worker records are never mutated by this registry.                                         |
| BR14 | New execution, agreement and distance fields are NULL. Any existing such value blocks real edits and cancellation.                                                                      |
| BR15 | Structural readiness also verifies same-zone Outside Worker subtype, role, active account and staff. Authoritative Worker availability remains a live-use dependency.                   |

Manager GET `/manager/journeys` and Supervisor GET `/supervisor/journeys` provide scoped lists and detail dialogs, search, filters and pagination. Supervisor GET `/supervisor/journeys/options` returns advisory date-specific choices for a scoped route, and POST `/supervisor/journeys`, PATCH `/supervisor/journeys/{assignment}`, and POST `/supervisor/journeys/{assignment}/cancel` apply locked write checks. An options response may include unavailable or unknown candidates for explanation. Confirmation stays disabled for them. A stale edit can be closed and reopened after refreshing the registry.

The registry uses the confirmed Route, Zone, route-stop, user and staff subtype, vehicle, leave, assignment and audit relationships. Existing journey stop visits, GPS updates, stock handovers (including their dependent items) and earnings block mutation whenever linked, even if pending. Existing execution timestamps, agreement linkage, or distance/confirmation values also block mutation. This conservative rule retains all downstream records and defers distinctions about pending records.

## Availability and transaction contracts

`DriverAvailabilityLookup::forDate` returns Available, Unavailable or Unknown. Outside the verified demo configuration, approved leave can produce Unavailable and otherwise the default is Unknown. Absence of leave never supplies Available. For production, integrate a workforce service at this seam and maintain fail-closed behavior for unknown or inaccessible data.

The ignored `storage/app/scrum-39-demo-availability.json` map is keyed by exact synthetic Driver UUID and date. The provider requires the local app environment, configured loopback URL on port 8020, dedicated demo session cookie, PostgreSQL with loopback connection and no URL override, and exact configured and connected `iomdms_vismal_demo` identity. It additionally requires an S39 synthetic account email. The loopback demo launcher supplies those settings. Requests cannot enable the map. Approved leave has precedence over the map. The demo mapping is synthetic infrastructure, not workforce integration.

The write order is lifecycle advisory lock `81219001`, acting account, effective Supervisor-zone assignment, route row and zone share lock, route Worker subtypes and staff/account share locks for readiness, sorted old/new Delivery Staff subtypes (`FOR NO KEY UPDATE`), sorted Driver account/staff rows, sorted owned and previously assigned vehicle rows, then the assignment row. All checks and the audit commit in one transaction. Cancellation takes the same Driver/vehicle locks even when those records are unavailable. Audits `journey.created`, `journey.updated` and `journey.cancelled` capture assignment, actor, route, zone, date, Driver, vehicle and status. Identical edits, rejected writes and dismissed forms create no audit.

Future workforce writers must coordinate on matching Worker, Driver or zone-assignment rows before changing eligibility or authoritative availability. New writers must acquire the lifecycle gate first when sharing these cross-module mutations, coordinate on the route before its stops or optimization metadata, and use the same Driver and vehicle locks before checking or changing allocation. Dependency writers must coordinate on the parent assignment row and recheck status after locking. The pinned D2 execution implementation presently takes the Driver lock before the route and the assignment before the vehicle. This lock-order incompatibility blocks integration. Reconcile the ordering or put participating writes under the same lifecycle gate before these writers operate together. The isolated tests establish safety for current writers, not for uncoordinated future writers. Worker availability, mobile Driver execution, GPS, stock handover workflows, optimization, planned distance, and payments remain outside this delivery.

## Verification

| Check                                                                | Result                                                                               |
| -------------------------------------------------------------------- | ------------------------------------------------------------------------------------ |
| `php artisan test --compact tests/Feature/JourneyAssignmentTest.php` | PASS, 8 tests and 256 assertions.                                                    |
| `php artisan test --compact`                                         | PASS, 180 tests and 1,753 assertions. Prior baseline 172 tests and 1,498 assertions. |
| `vendor/bin/pint --dirty --format agent`                             | PASS.                                                                                |
| `vendor/bin/phpstan analyse --memory-limit=512M --no-progress`       | PASS after fixing two static analysis findings.                                      |
| `npm run types:check`, `npm run check`                               | PASS.                                                                                |
| `npm run build`                                                      | PASS. Existing optional Fontaine warning.                                            |
| Markdown and Git whitespace                                          | PASS.                                                                                |

Independent authenticated PHP workers and a separate PostgreSQL coordinator ran against verified local `iomdms_test`. The test-only router supplied a positive result only for two fixture Driver UUIDs, while using the real approved-leave check for negatives. No synthetic provider was exposed through application requests.

| Trial | Observed lock waits and outcome                                                                                                                                    |
| ----- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| C01   | Two advisory waiters. HTTP 302/422. One scheduled journey and one creation audit for competing Driver allocation.                                                  |
| C02   | Two advisory waiters. HTTP 422/302. One scheduled journey and one creation audit for competing route allocation.                                                   |
| C03   | One vehicle row waiter. HTTP 422 after stored availability changed to Unavailable. Zero journeys or audits.                                                        |
| C04   | One advisory waiter. HTTP 422 after approved leave committed. Zero journeys or audits.                                                                             |
| C05   | One advisory waiter. HTTP 404 after zone assignment cancellation. Zero journeys or audits.                                                                         |
| C06   | One advisory waiter. HTTP 401 after password-based session revocation. Zero journeys or audits.                                                                    |
| C07   | One route row waiter. HTTP 422 after the route was rejected. Zero journeys or audits.                                                                              |
| C08   | Two advisory waiters. HTTP 422/302. One update audit and one preserved assignment identity.                                                                        |
| C09   | Two advisory waiters. HTTP 422/302. Cancellation won, retaining the assignment and original allocation. One cancellation audit.                                    |
| C10   | Two advisory waiters. Journey creation HTTP 302 and stale SCRUM-36 warning confirmation HTTP 422. The vehicle stayed Available and the journey remained scheduled. |

Temporary workers and trial rows were cleaned up. The test database returned to 35 domain tables, seven migrations, zero domain rows and an unused net-number sequence.

## Demo data and preservation

The launcher verified, listed and fully decoded these local demo archives.

| Baseline                                     | Archive                                |
| -------------------------------------------- | -------------------------------------- |
| Before fixture inserts                       | `iomdms_vismal_demo-71710ee58a7e.dump` |
| After fixture inserts, before browser checks | `iomdms_vismal_demo-ef387a946a25.dump` |

The live demo was verified as `iomdms_vismal_demo`. A 35-table row-multiset comparison preserved all pre-existing records, including SCRUM-36 fixtures, accepted SCRUM-37 routes and S38 Draft with its three stops and three audits. Only new S39 fixture rows were inserted: seven Drivers with subtype and staff rows, six vehicles, seven routes and stops, nineteen assignments, one approved leave request, and one synthetic location update on a protected journey. Existing S37 zones and office accounts and S38 Worker identities were reused without changes. Development was outside the write scope.

Verified UTC date at preparation was 10 December 2026. Both S37 zones deliver on Thursdays. The synthetic map covers 10, 17, 24 and 31 December 2026 and 7 January 2027. It has positive entries for S39 Alpha, Beta, Parked, Unowned, History and Leave. S39 Leave's approved leave overrides its positive entries, and S39 Unknown has no map entries. S39 Parked owns an unavailable vehicle. S39 Unowned has none. S39 History has an existing in-progress journey.

## Browser acceptance steps

Sign in at `http://127.0.0.1:8020/login`. Use separate sessions per role. North, South and Unassigned use `http://127.0.0.1:8020/supervisor/journeys`. Manager uses `http://127.0.0.1:8020/manager/journeys`. Synthetic login details are shared separately. Dates below are in 2026. Run in order, while 17 December is still today or in the future.

| ID  | Account and exact procedure                                                                                                                                                                 | Expected result                                                                                                                                                                  |
| --- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| M01 | North. Open Journey Assignments, search S39.                                                                                                                                                | North rows only. View shows route, zone, date, Driver, vehicle, number of stops and status. No writes.                                                                           |
| M02 | North. Click Assign journey. Choose S39 Main, 17 Dec, S39 Alpha. Confirm assignment.                                                                                                        | Scheduled row appears. Creation audit 1.                                                                                                                                         |
| M03 | North. Search S39 Main, click View.                                                                                                                                                         | S39 Alpha and S39-ALPHA, one stop. No writes.                                                                                                                                    |
| M04 | North. Assign journey, S39 Alternate, 17 Dec, S39 Alpha. Close.                                                                                                                             | Driver conflict, disabled confirmation. No writes.                                                                                                                               |
| M05 | North. Assign journey, S39 Main, 17 Dec, S39 Beta. Close.                                                                                                                                   | Route conflict despite a different Driver, disabled confirmation. No writes.                                                                                                     |
| M06 | North. Assign journey, S39 Alternate, 17 Dec. Select S39 Leave, then S39 Unknown. Close.                                                                                                    | Unavailable and Unknown shown separately. Both blocked, no writes.                                                                                                               |
| M07 | North. Same route/date. Select S39 Parked, then S39 Unowned. Close.                                                                                                                         | Stored vehicle Unavailable for Parked and no registered vehicle for Unowned. Both blocked.                                                                                       |
| M08 | North. Choose S39 Alternate. Try 3 Dec and Friday 18 Dec. Close.                                                                                                                            | Past date is outside the allowed range and Friday fails the Thursday rule. No writes.                                                                                            |
| M09 | North. Open Assign journey and inspect route choices.                                                                                                                                       | S39 Proposed, S39 Rejected and S39 Unready are absent. No writes.                                                                                                                |
| M10 | North. Search S39 Main and click Edit. Change the date to 24 Dec, select S39 Alpha again, save.                                                                                             | Same journey moves to 24 Dec. Update audit 2.                                                                                                                                    |
| M11 | North. Edit that row again. Keep 24 Dec and select S39 Beta. Review S39-BETA and save.                                                                                                      | Same journey now uses Beta and Beta's owned vehicle. Update audit 3.                                                                                                             |
| M12 | North. Click Cancel journey for S39 Main on 24 Dec. Tick Confirm cancellation and click Confirm cancellation.                                                                               | Original journey remains visible as Cancelled. Audit 4.                                                                                                                          |
| M13 | North. Assign S39 Main, 24 Dec, S39 Beta again and confirm.                                                                                                                                 | New Scheduled row alongside the cancelled row. Creation audit 5.                                                                                                                 |
| M14 | North. Search S39 Historical and inspect In progress, Completed and Cancelled rows.                                                                                                         | View is available for each. No edit or cancellation controls. No writes.                                                                                                         |
| M15 | North. Search S39 Historical, date 24 Dec, Scheduled. Try cancelling with explicit confirmation. Then Edit, choose 31 Dec and S39 Alpha, and save. Close.                                   | Both actions are rejected because of the linked GPS record. Journey and GPS row remain unchanged.                                                                                |
| M16 | Manager. Search S39 and open View on North and South rows.                                                                                                                                  | Both zones visible. Read-only actions.                                                                                                                                           |
| M17 | South, then Unassigned. Search S39 and inspect route choices.                                                                                                                               | South sees its own route and scheduled journey. Unassigned sees no scoped rows or creation choices. North data is absent.                                                        |
| M18 | Admin, Driver, Worker. Independently visit both registry URLs.                                                                                                                              | Six requests return HTTP 403. No writes.                                                                                                                                         |
| M19 | North. Search S39 Historical, click Next, then filter Cancelled and apply a date filter such as 3 Dec. Search a nonexistent name.                                                           | Pagination stays scoped, filters work and empty state is clear.                                                                                                                  |
| M20 | North. Filter S39 Main to Scheduled on 24 Dec. Open Edit, save the unchanged Beta selection. Reopen, select 31 Dec and close without saving. Open cancellation and close before confirming. | Same scheduled row, no additional audits.                                                                                                                                        |
| M21 | North and Manager. Open registry at desktop and 820 px. Use keyboard to focus options and dialogs. Resize below 768 px.                                                                     | Responsive office shell, keyboard controls and larger-screen boundary retained.                                                                                                  |
| M22 | After developer acceptance, compare all domain tables with the post-fixture archive.                                                                                                        | Two new S39 Main journeys on 24 Dec for Beta and S39-BETA, one Cancelled and one Scheduled. Five audits in the order above. Existing fixtures and unrelated data match baseline. |

The developer confirmed M01 through M21 individually as PASS on 10 December 2026, including all six unauthorized-role HTTP 403 checks. No additional observations or implementation corrections were reported. The loopback smoke check confirmed scoped North, South, Manager and Unassigned results and the expected S39 Driver and vehicle choices.

## M22 final read-only verification

**PASS.** Verified the actual local connection to `iomdms_vismal_demo` and the SHA-256 of the post-fixture, pre-browser archive before comparing all 35 domain tables. The comparison showed exactly two new `route_assignments` rows and five new `audit_logs` rows, with no removed or modified baseline rows.

Both final records use the approved **S39 Main** route (`3921aa32-dc49-4cea-ac3d-e43d6ea37813`) in **S37 North Zone**, 24 December 2026 (Thursday, matching ISO delivery day 4), and **S39 Beta** with the verified owned vehicle **S39-BETA**. The final scheduled row has zero conflicting non-cancelled assignments under the registry criteria. Route stops and vehicle ownership and status matched the backup.

| Record      | Assignment UUID                        | Final status |
| ----------- | -------------------------------------- | ------------ |
| Original    | `62d9442b-4d99-4669-a487-6ea780405b68` | Cancelled    |
| Replacement | `3eeed3f1-64f9-4ad3-91bf-6c394cedcff2` | Scheduled    |

Both rows have NULL `driver_agreement_id`, `started_at`, `finished_at`, `planned_dist_km`, `actual_dist_km`, `payable_dist_km`, `dist_confirmed_at` and `dist_confirmed_by`.

All five new audits were attributed to **S37 North**, with entity type `route_assignments`. The original entity ID remained fixed through the first four events and each old payload matched the preceding new payload. Route and zone IDs remained fixed throughout. The replacement uses its own entity ID.

| Event | Action              | Entity      | Verified old to new values                                           |
| ----- | ------------------- | ----------- | -------------------------------------------------------------------- |
| M02   | `journey.created`   | Original    | NULL to Scheduled, 17 Dec, Alpha / S39-ALPHA                         |
| M10   | `journey.updated`   | Original    | 17 Dec to 24 Dec, Alpha / S39-ALPHA and Scheduled preserved          |
| M11   | `journey.updated`   | Original    | Alpha / S39-ALPHA to Beta / S39-BETA, 24 Dec and Scheduled preserved |
| M12   | `journey.cancelled` | Original    | Scheduled to Cancelled, 24 Dec and Beta / S39-BETA preserved         |
| M13   | `journey.created`   | Replacement | NULL to Scheduled, 24 Dec, Beta / S39-BETA                           |

The protected **S39 Historical** assignment `c66c1cbc-bb1b-40d4-b0d4-20d94b66636f` remained Scheduled on 24 December with S39 History and S39-HISTORY. The original route and linked GPS row `a90b78cf-e226-4569-85e2-0d36cf88f562` matched the backup exactly. No audit was added for the protected row or other rejected or no-op browser actions.

All other records matched, including SCRUM-36 vehicles and audits, both accepted SCRUM-37 routes and audits, S38 Draft's Cara, Ben, Missing order and three audits, existing S39 fixtures, workforce, stops, leave, locations, stock, GPS and finance. The demo retains seven migration entries. The delivery contains no schema or migration changes. Final verification was read-only and development was outside the write scope.

The bounded eleven-file review confirmed all fifteen rules, including fail-closed availability, actor and zone checks, server-derived ownership, approved route readiness, version and conflict checks, protected cancellation, transactional audits and SCRUM-36 warning compatibility for current writers. The existing automated and contention evidence was retained without rerunning tests. Formatting and whitespace checks were rerun for this documentation update. Live-use restrictions above remain in place, including reconciliation of D2 Driver-before-route and assignment-before-vehicle locking before those writers operate together.

## Changed files

- `app/Distribution/DriverAvailability.php`
- `app/Distribution/DriverAvailabilityLookup.php`
- `app/Http/Controllers/JourneyAssignmentController.php`
- `routes/web.php`
- `resources/js/components/application/journey-registry.tsx`
- `resources/js/components/application/manager-navigation.ts`
- `resources/js/components/application/supervisor-navigation.ts`
- `resources/js/pages/manager/journeys.tsx`
- `resources/js/pages/supervisor/journeys.tsx`
- `tests/Feature/JourneyAssignmentTest.php`
- `docs/testing/scrum-39-journey-assignment-test-report.md`
