# SCRUM-37 Zone-Based Route Registry Test Report

**Date** 10 December 2026 | **Branch** `work/vismal` | **Status** Accepted for delivery. M01 through M10 and R01 through R02 passed.

## Rules and implementation

| Role                          | Scope                    | Actions                                                     |
| ----------------------------- | ------------------------ | ----------------------------------------------------------- |
| Supervisor                    | Currently assigned zones | Browse, create proposed routes, and rename proposed routes. |
| Manager                       | All zones                | Browse only.                                                |
| Admin, Driver, Outside Worker | No registry access       | None.                                                       |

The registry uses the existing `iomdms.routes`, `iomdms.zones`, `iomdms.supervisor_zone_assignments` and `iomdms.audit_logs` tables. Zones and Supervisor assignments are provisioned separately by the workforce module. A Supervisor assignment qualifies when its status is active, its effective start is today or earlier, and its end is null or today or later. Both dates are inclusive and use the application's configured UTC date. Future, expired, scheduled, ended and cancelled assignments supply no access. Multiple qualifying rows for the same zone do not duplicate route results.

Supervisor GET/POST `/supervisor/routes` and PATCH `/supervisor/routes/{route}` use authenticated, verified and role-specific middleware and the established active-account session middleware. Manager GET `/manager/routes` is read-only. Supervisor search, pagination, and zone choices use the same assignment scope. A valid but unauthorized zone filter returns no results. Cross-zone or nonexistent rename targets both return 404.

The server generates the route UUID and proposed status. Names are required, trimmed and capped at 180 characters, and repeats are allowed. Creation leaves optimization fields null. Rename accepts only name and version, preserves the zone and metadata, and rejects approved and rejected rows. There are no deletion, approval, stop, assignment, or optimization actions. The shared React registry uses the existing workspace shells, navigation, Wayfinder, dialog, inputs, route status badges and Inertia notifications. Route UUIDs remain internal to row identity and mutation targeting. Neither role displays raw IDs or includes them in rename button labels. Duplicate names remain supported.

## Locking and audit behavior

Writes acquire lifecycle advisory lock `81219001`, reload and lock the actor, and require an active, verified Supervisor with the original matching session fingerprint. They then lock a qualifying Supervisor-to-zone assignment. Rename locks the route under that zone and rechecks the proposed status and PostgreSQL `xmin` version. The mutation and `route.created` or `route.renamed` audit commit together. Audits include the actor, route UUID, zone, status and old/new name values as applicable. Denials, stale edits and unchanged rows create no mutation audit.

Workforce writers must coordinate on the same assignment rows. Writers that also acquire the lifecycle gate or actor locks must acquire those first, then assignment rows in deterministic order. Future route mutations that also need a Supervisor assignment must take that lock before the route row. SCRUM-38 must lock the route when changing stops or approval state, recheck proposal state and block approval of empty routes. SCRUM-39 must coordinate with route updates before assignment and preserve SCRUM-36 Driver-to-vehicle ownership and availability contracts, including compatible Driver and vehicle locks. SCRUM-40 owns the operational mobile Driver workspace. SCRUM-41 owns Google Maps, directions and planned distance. Those modules remain deferred.

## Technical results

| Command or check                                                                                    | Result                                                             |
| --------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------ |
| `php artisan test --compact tests/Feature/ZoneRouteRegistryTest.php`                                | PASS, 7 tests and 203 assertions.                                  |
| `php artisan test --compact`                                                                        | PASS, 161 tests and 1,194 assertions.                              |
| `vendor/bin/pint --dirty --format agent`                                                            | PASS.                                                              |
| `vendor/bin/phpstan analyse --memory-limit=512M --no-progress`                                      | PASS.                                                              |
| `npm run types:check`                                                                               | PASS.                                                              |
| `npm run check`                                                                                     | PASS, formatting and lint.                                         |
| `npm run build`                                                                                     | PASS. The optional Fontaine fallback optimization warning remains. |
| `vp fmt --check docs/testing/scrum-37-zone-route-registry-test-report.md` and Git whitespace checks | PASS.                                                              |

The first build detected a duplicate icon import and the associated focused run could not render from the old Vite manifest. Removing the duplicate and rebuilding resolved both failures. The first revocation contention harness expected HTTP 403. The established session middleware returned HTTP 401 for the expired JSON session, so the trial was repeated with HTTP 401 and persisted database state asserted.

Three real HTTP cases used independent PHP request workers and a PostgreSQL coordinator on verified local `iomdms_test`. The same-version rename had two observed advisory waiters and returned 302/422. Exactly one rename and audit committed, with the original zone and status preserved. For assignment cancellation a waiting rename returned 404 after cancellation committed. For password-based session revocation a waiting rename returned 401 after revocation committed. Both denial trials verified unchanged route data and audit counts. Temporary workers and fixtures were cleaned up. The test database finished with 35 domain tables, seven migrations, zero domain rows and an unused net-number sequence (`1`, `false`).

## Demo preservation and manual acceptance

The loopback application runs on port 8020 against the existing `iomdms_vismal_demo`. Before seeding, the verified `iomdms_vismal_demo-396196664ab0.dump` archive was listed and fully decoded. The 35-table baseline included one route, two route assignments and 30 total audits. A row-multiset comparison confirmed that fixture preparation preserved every pre-existing domain row. The transaction inserted two zones, 17 routes, three zone assignments and five synthetic accounts with required subtype and staff rows. Development data was outside the write scope.

HTTP smoke checks confirmed Supervisor zone scoping, the unassigned Supervisor empty state, Manager access across both zones, and Outside Worker denial.

| Check                              | Developer result on 10 December 2026           |
| ---------------------------------- | ---------------------------------------------- |
| M01 Create proposed route          | PASS                                           |
| M02 Rename proposed route          | PASS                                           |
| M03 Cross-zone protection          | PASS                                           |
| M04 Duplicate route names          | PASS                                           |
| M05 Historical route protection    | PASS                                           |
| M06 Manager read-only access       | PASS                                           |
| M07 Unauthorized role protection   | PASS, all six direct URL checks.               |
| M08 Search, filters and pagination | PASS                                           |
| M09 Responsive UI                  | PASS, before the UUID presentation refinement. |

### M10 read-only persistence verification

Verified the connected database as local `iomdms_vismal_demo`. Both accepted rows are named **S37 Acceptance Renamed**, belong to **S37 North Zone**, and remain Proposed. All three optimization fields are NULL. The audit trail contains exactly two creations and one rename, all attributed to **S37 North**, and records the same zone and proposed status throughout.

| Observed route UUID                    | Audit history                                                                   |
| -------------------------------------- | ------------------------------------------------------------------------------- |
| `c1a95306-07cb-4157-88e4-89a9f9ef9c2d` | Created as **S37 Acceptance East**, then renamed to **S37 Acceptance Renamed**. |
| `18d9ec51-a7e2-43ff-b301-973642427094` | Created directly as **S37 Acceptance Renamed**.                                 |

The audit trail resolved the initial UUID discrepancy. The developer accepted M10 as PASS using the corrected route attribution above. No database records were changed during verification.

The comparison used the verified pre-fixture archive plus the recorded seed additions because there was no separate post-seed archive. Every pre-existing row across 35 domain tables matched, including SCRUM-36 vehicles, assignments and audits. The 17 seeded route names, zones, statuses and metadata also matched. Row-count deltas were limited to the recorded seed additions, two acceptance routes and three acceptance audits.

### Final UUID presentation check

The shared registry removed the raw UUID beneath the route name and from the Supervisor rename button's accessible label. Its internal UUID key and generated mutation target remain. Backend feature tests assert record identity and authorization and required no presentation expectation changes.

In the Supervisor and Manager registries, hard-refresh and search for **S37 Acceptance Renamed**. Confirm two rows show the name, zone and status without a UUID line. As Supervisor, open and cancel a Rename dialog. As Manager, confirm that there is no Rename control. The developer confirmed R01 (Supervisor) and R02 (Manager) both passed, with no additional observations.

The final rerun passed **7 focused tests and 203 assertions** and **161 full-regression tests and 1,194 assertions**, matching the previous baseline. All three HTTP contention scenarios passed. The optional Fontaine warning is non-blocking. Finalization changed documentation only. The database schema and records were unchanged during finalization.

## Changed files

- `app/Http/Controllers/RouteRegistryController.php`
- `routes/web.php`
- `resources/js/components/application/manager-navigation.ts`
- `resources/js/components/application/supervisor-navigation.ts`
- `resources/js/components/application/route-registry.tsx`
- `resources/js/pages/manager/routes.tsx`
- `resources/js/pages/supervisor/routes.tsx`
- `tests/Feature/ZoneRouteRegistryTest.php`
- `docs/testing/scrum-37-zone-route-registry-test-report.md`
