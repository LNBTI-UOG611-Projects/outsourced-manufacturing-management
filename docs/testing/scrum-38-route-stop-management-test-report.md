# SCRUM-38 Ordered Route Stops Test Report

**Date** 10 December 2026 | **Branch** `work/vismal` | **Status** Accepted for delivery. M01 through M15 passed.

## Implementation and approved rules

| Rule | Implemented behavior                                                                                                                                                               |
| ---- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| BR01 | Supervisor views and edits within currently assigned zones. Manager views across zones. Admin, Driver and Outside Worker are denied. Cross-zone or nonexistent details return 404. |
| BR02 | New stops require the same-zone Outside Worker subtype and role, an active account, and active company staff. Worker email verification is outside this selection rule.            |
| BR03 | A Worker is unique within a route and can appear on another route.                                                                                                                 |
| BR04 | Add appends to the draft, Up and Down change order, and each changed save stores consecutive sequences. Existing stop UUIDs are retained.                                          |
| BR05 | Removal renumbers remaining stops and leaves Worker identity and location intact. Empty proposed routes are allowed.                                                               |
| BR06 | Missing coordinates are accepted with a warning and prevent readiness. Zero is a valid coordinate.                                                                                 |
| BR07 | Names, addresses and coordinates are read-only. These are current registered values, including on historical route pages. They are not historical location snapshots.              |
| BR08 | Approved or rejected routes and routes with any journey assignment are read-only.                                                                                                  |
| BR09 | This interface shows manual visiting order and readiness signals. Approval and optimization are deferred.                                                                          |
| BR10 | A changed save invalidates all three optimization fields and advances the route version. An unchanged save preserves both.                                                         |
| BR11 | Authoritative Worker availability and operational eligibility remain future integration checks.                                                                                    |

Endpoints are Supervisor GET and PUT `/supervisor/routes/{route}/stops`, and Manager GET `/manager/routes/{route}/stops`. Both role registries link to separate stop detail pages using the existing application shell. Draft changes require an explicit save. Cancel restores the saved list. In-app GET visits and page unload warn about unsaved changes. Browser history traversal can discard an unsaved draft.

Existing stops that become ineligible are visible with a warning. A proposed, unassigned route can retain, reorder or explicitly remove those stops. New additions must meet the current eligibility rule. No stop membership is changed automatically by workforce changes.

## Transaction and integration contracts

The write order is lifecycle gate `81219001`, actor, effective zone-assignment row, route row, then new Workers in UUID order. Worker locking follows the D2 pattern of Outside Worker subtype before shared staff and account locks. The route lock protects the current status, assignment existence and `xmin` checks. Actual changes remove only explicitly removed stops, temporarily clear retained sequences, then populate the requested consecutive order and update the route. The confirmed nullable sequence and unique constraints permit this approach. The existing stop-visit foreign key restricts removal of referenced stops, and the parent journey check prevents edits to those routes.

The route update, metadata invalidation and `route.stops_updated` audit commit atomically. Audit payloads reconstruct old and new stop order and metadata, including stop identities, without address or coordinate data. Rejection, cancellation, no-op and rollback create no mutation audit.

Future workforce writers should use compatible Worker locks and avoid acquiring a route or lifecycle gate after those locks. SCRUM-39 must lock the route and revalidate eligibility before creating a journey, preserve SCRUM-36 Driver ownership and availability rules, and coordinate ordering if it also takes other locks. SCRUM-41 must reject empty routes, missing coordinates and operationally ineligible Workers before final approval and use route locks and version checks when publishing optimization. Those integrations are deferred.

## Verification evidence

| Check                                                                  | Result                                    |
| ---------------------------------------------------------------------- | ----------------------------------------- |
| `php artisan test --compact tests/Feature/RouteStopManagementTest.php` | PASS, 11 tests and 305 assertions.        |
| `php artisan test --compact`                                           | PASS, 172 tests and 1,498 assertions.     |
| `vendor/bin/pint --dirty --format agent`                               | PASS.                                     |
| `vendor/bin/phpstan analyse --memory-limit=512M --no-progress`         | PASS.                                     |
| `npm run types:check`                                                  | PASS.                                     |
| `npm run check`                                                        | PASS, formatting and lint.                |
| `npm run build`                                                        | PASS. Existing optional Fontaine warning. |
| Markdown and Git whitespace checks                                     | PASS.                                     |

Two independent authenticated workers and a separate PostgreSQL coordinator exercised actual contention on verified local `iomdms_test`. The first C04 observer did not observe a waiter. The retry verified the blocker PID directly with `pg_blocking_pids`.

| Trial | Actual outcome                                                                                                                                             |
| ----- | ---------------------------------------------------------------------------------------------------------------------------------------------------------- |
| C01   | Two advisory waiters. HTTP 422/302. The winning order persisted with sequences 1 and 2, metadata cleared and exactly one audit.                            |
| C02   | One advisory waiter. HTTP 404 after zone assignment cancellation. No route, stops, metadata or audit changes.                                              |
| C03   | One advisory waiter. HTTP 401 after password-based session revocation on an otherwise editable route. Zero stops and audits, with pending metadata intact. |
| C04   | One route-row waiter. HTTP 422 after a scheduled assignment committed. The assignment remained scheduled, zero stops and audits, pending metadata intact.  |
| C05   | Two advisory waiters. Rename returned 422 and stop save 302. One stop at sequence 1, one audit, no rename or metadata overwrite.                           |

The automated database finished with 35 domain tables, seven migrations, zero domain rows, and an unused net-number sequence. Development data was outside the write scope.

## Demo preparation

The local demo at port 8020 uses `iomdms_vismal_demo`. The launcher verified database identity, listed and fully decoded both temporary archives.

| Baseline                  | Archive                                |
| ------------------------- | -------------------------------------- |
| Pre-fixture               | `iomdms_vismal_demo-32356bd2a529.dump` |
| Post-fixture, pre-browser | `iomdms_vismal_demo-5479af66d595.dump` |

A multiset comparison across all 35 domain tables preserved every pre-existing row, including SCRUM-36 journeys and audits and the accepted SCRUM-37 routes. Inserts were six synthetic Worker accounts with staff and subtype rows, six routes, seven stops and one cancelled assignment. Existing S37 zones and office accounts were reused. The new assignment references the existing synthetic S36-OPEN vehicle and its owner, without changing either. HTTP smoke checks confirmed North and Manager access, 404 for South and Unassigned on the North detail, and 403 for the Outside Worker.

North Workers are S38 Ada, Ben, Cara, Missing and Inactive. S38 South belongs to South Zone. The active Workers have the registered address **S38 [name] registered address**. S38 Missing has both coordinates NULL. The other Worker fixtures have latitude 6.9 and longitude 79.9. S38 Inactive has a deactivated account.

- **S38 Draft** is empty and proposed, with seeded optimization metadata.
- **S38 Ordered** is proposed with Ada, Ben and Cara in that order.
- **S38 Approved**, **S38 Rejected** and **S38 Assigned** contain Ada, Ben and Cara respectively, one stop each. Assigned has a cancelled journey.
- **S38 South** is proposed with one stop for S38 South.

## Developer browser checklist

Use separate browser profiles for different roles. Sign in at `http://127.0.0.1:8020/login`. Supervisor registry is `http://127.0.0.1:8020/supervisor/routes`; Manager registry is `http://127.0.0.1:8020/manager/routes`. Search by the fixture name and select **Manage stops** or **View stops**. Credentials are supplied separately. Run in numerical order.

| ID  | Steps and expected result                                                                                                                                                                                                                                            |
| --- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| M01 | As S37 North, open **S38 Ordered**. Look for Ada, Ben and Cara at positions 1, 2 and 3. Make no edits.                                                                                                                                                               |
| M02 | Open **S38 Draft**. Select S38 Ada and click **Add stop**. Repeat with Ben and Cara in that order. Click **Save stops**, refresh and confirm Ada, Ben, Cara. This adds audit 1 and clears all optimization metadata.                                                 |
| M03 | Click **Up** twice on Cara and save. Refresh and confirm Cara, Ada, Ben. This adds audit 2 and preserves all three stop identities.                                                                                                                                  |
| M04 | Remove Ada and save. Expect Cara at 1 and Ben at 2. This adds audit 3 and leaves Ada's Worker record intact.                                                                                                                                                         |
| M05 | Open the Worker selector. Cara and Ben are absent because they are already stops. Close without changes.                                                                                                                                                             |
| M06 | Add S38 Missing and save. Expect Cara, Ben and Missing, plus the missing-coordinates warning. This adds audit 4.                                                                                                                                                     |
| M07 | Inspect addresses and coordinates on S38 Draft. Cara and Ben display registered values. Missing shows missing coordinates. There are no address or coordinate inputs.                                                                                                |
| M08 | As North, verify S38 South and S38 Inactive are absent from the picker. As S37 South and S37 Unassigned, try the North Draft detail URL and expect 404.                                                                                                              |
| M09 | As North, open **S38 Approved** and **S38 Rejected**. Each has one saved stop and no active mutation controls.                                                                                                                                                       |
| M10 | Open **S38 Assigned** as North. Its cancelled journey still makes the list read-only.                                                                                                                                                                                |
| M11 | As S37 Manager, open **S38 Draft** and **S38 South**. Verify both zones and only read-only controls.                                                                                                                                                                 |
| M12 | In separate profiles, sign in as S36 Admin, S36 Open Driver and S37 Worker. Open the North Draft detail under both role URL prefixes. All six requests should return 403.                                                                                            |
| M13 | As North, add Ada to the S38 Draft locally, click **Cancel**, then refresh. The saved three stops remain. Click **Save stops** without changes and expect **No stop changes**. Both operations add zero audits.                                                      |
| M14 | Inspect the North workspace and Draft at desktop, approximately 820 px and below 768 px. Check the list and keyboard controls on desktop and tablet, and the existing larger-screen requirement on mobile.                                                           |
| M15 | After the developer reports results, compare the demo with its post-fixture backup. Expect S38 Draft to have Cara, Ben and Missing at 1, 2 and 3, four stop-update audits, and NULL optimization metadata. All unrelated rows should match the pre-browser baseline. |

## Final acceptance verification

The developer confirmed M01 through M14 passed on 10 December 2026, including all six direct unauthorized-role HTTP 403 checks. Developer observations: none. No implementation changes were requested. The preceding table describes the prescribed procedure and expected results.

**M15 verdict:** PASS after developer clarification. The prescribed procedure expected four saves. The developer confirmed, "I added and reordered the workers before saving." The combined first save produced one audit, so three audits are correct.

Read-only verification connected to local `iomdms_vismal_demo` and verified the SHA-256 of the post-fixture archive before comparing rows. S38 Draft (`2f5ad9e9-4855-44d1-a7b2-8b83e18e4dc2`) remains Proposed in S37 North Zone. All three optimization fields are NULL.

| Sequence | Worker      | Persisted stop UUID                    |
| -------- | ----------- | -------------------------------------- |
| 1        | S38 Cara    | `eb5fdb5a-88c8-4570-9718-ccf9b2e28693` |
| 2        | S38 Ben     | `5c620515-2236-48f3-95a8-e343dff8c2af` |
| 3        | S38 Missing | `6f78e41e-249c-4ecd-899f-b30f0c19ba80` |

Workers and sequence numbers are unique. Cara and Ben retain the UUIDs from the first recorded creation. S38 Missing retains NULL latitude and longitude. Ada is absent from S38 Draft with the Worker identity and location preserved.

| Event | Expected old to new order        | Observed old to new order             |
| ----- | -------------------------------- | ------------------------------------- |
| 1     | Empty to Ada, Ben, Cara          | Empty to Cara, Ada, Ben               |
| 2     | Ada, Ben, Cara to Cara, Ada, Ben | No separate audit for this transition |
| 3     | Cara, Ada, Ben to Cara, Ben      | Cara, Ada, Ben to Cara, Ben           |
| 4     | Cara, Ben to Cara, Ben, Missing  | Cara, Ben to Cara, Ben, Missing       |

The first audit contains the reordered list because adding and reordering were performed in one draft. Each changed save produced one audit. Cancelled drafts and unchanged saves produced no mutation audits. All three audit events use the same route and zone, each old list matches the preceding new list, and retained stop IDs stay stable. The first event records the original generated timestamp, Succeeded optimization status and 31-minute estimate changing to NULL. Later events preserve the NULL values. No other new mutation audits were present.

The 35-table comparison found only the S38 Draft metadata update, three new stop rows and three new audit rows. All 33 pre-browser audits remain intact. All other data matched, including the SCRUM-36 vehicles and journeys, both accepted SCRUM-37 routes, the other five S38 routes and their stops, the cancelled journey, Worker records and locations, zone assignments, and unrelated operational records. Final verification made no database writes. The schema and all seven migrations are unchanged in this delivery, and development data was outside the write scope.

The bounded review confirmed all eleven business rules, including role and zone authorization, active Worker eligibility, sequence integrity, stable stop UUIDs, historical protections, route version advancement and stale rejection, transactional auditing and optimization invalidation, and read-only registered locations. The existing 11 focused tests and 305 assertions, 172 regression tests and 1,498 assertions, and five passing HTTP contention scenarios were retained. Implementation was unchanged during finalization. Markdown and Git whitespace checks were rerun. The optional Fontaine warning remains non-blocking. Browser history can discard unsaved drafts. The workforce, journey and optimization contracts above remain future integration work.

## Changed files

- `app/Http/Controllers/RouteRegistryController.php`
- `routes/web.php`
- `resources/js/components/application/route-registry.tsx`
- `resources/js/components/application/route-stops.tsx`
- `resources/js/pages/manager/route-stops.tsx`
- `resources/js/pages/supervisor/route-stops.tsx`
- `tests/Feature/RouteStopManagementTest.php`
- `docs/testing/scrum-38-route-stop-management-test-report.md`
