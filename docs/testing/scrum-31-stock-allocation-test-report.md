# IOMDMS SCRUM-31 — Stock Allocation Technical Acceptance

| Attribute               | Result                                                                                   |
| ----------------------- | ---------------------------------------------------------------------------------------- |
| Jira                    | SCRUM-31 / M03-T04 · Qualification and capacity-based allocation                         |
| Implementation subtasks | SCRUM-89 · Atomic allocation and eligibility · SCRUM-90 · Supervisor UI and verification |
| Developer               | Avishka Sanduni (D2), Team H                                                             |
| Development branch      | `work/avishka`                                                                           |
| Foundation              | `88a5001409ebc26c90f8d39a44757a6a67e5c8a8`                                               |
| Acceptance date         | 7 December 2026 · Asia/Colombo                                                           |
| Verdict                 | **Accepted for independent D2 development**                                              |

The scope is initial allocation into an existing empty Planned Stock. D2's implementation and manual acceptance are complete. D3's real qualification, capacity, availability and assignment endpoints still require integration and joint verification. Production allocation remains gated. [SCRUM-31](https://vismal2004.atlassian.net/browse/SCRUM-31) · [Shared workforce contract](../integration/scrum-31-workforce-allocation-contract.md)

## Business rules and user interface

- The existing Stock supplies the worker, zone, production week and planned quantity. Allocation requires an empty Planned Stock, the current authorized zone, active worker account and staff, and an active assignment covering the full Monday–Sunday week. Past weeks, incomplete coverage and assignment conflicts block allocation.
- Each line requires a distinct Active Net Type and a positive whole quantity. The total must equal the locked planned quantity. Setup, editing and generation share the 1,000-item application limit. Existing oversized Stocks stay readable, and authorized empty ones can be edited down or cancelled.
- The writer always invokes the concrete database-backed validator. Each selected type needs a qualification with sufficient weekly capacity. Capacity subtracts relevant committed items, including Completed and Verified items on non-cancelled Stocks. An empty Stock uses no capacity. Inconsistent historical commitments block new allocation for review.
- Approved unavailability blocks allocation. One approved quantity-change request sets the worker-wide weekly ceiling, minus committed usage. It cannot increase a type's remaining capacity. Pending and rejected requests have no effect. Multiple approved decisions, including identical duplicates, block allocation until reviewed.
- The transaction creates the complete batch with permanent globally unique numbers and the exact current rate from the locked catalog. New items start Planned at zero progress with no verification or earnings references. The parent stays Planned. A populated Stock cannot be edited or cancelled in Weekly Stock. A repeat request returns the existing items without issuing more numbers.
- View stays available under the existing access rules. The eligible Allocate action opens a fixed-context page with per-type capacity, availability, live totals, exact minor-unit estimates and an explicit confirmation. The light confirmation matches the existing Weekly Stock dialog style, including when the outer appearance is dark. The detail link preserves filters and return page.
- Single-type and full-allocation advice show eligible same-zone alternatives and the next Weekly Stock prerequisite. Advice writes no records and reserves no capacity. Any later allocation repeats authoritative checks.

[Phase 2 report](scrum-31-allocation-backend-phase-2-report.md) · [Phase 3 report](scrum-31-allocation-ui-phase-3-report.md)

## Authorization and transaction integrity

The feature defaults to disabled. The Supervisor allocation and advice actions require `WEEKLY_STOCK_ALLOCATION_ENABLED=true` in `local` or `testing`. A production request cannot reach the allocation actions even with the flag enabled. Session authentication, email verification, Supervisor role and profile, active account and staff, and zone scoping apply. The submission uses the session and CSRF cookie with JSON integer quantities and an expected-header check. The production gate test uses a valid CSRF token, confirming that access is denied by the gate.

The Read Committed writer locks the Stock, Supervisor profile, zone, assignments, Outside Worker, staff and accounts, catalog, qualifications and approved availability before reading usage, validating and inserting. The worker row takes `FOR NO KEY UPDATE` before related eligibility locks. Assignment, catalog and qualification ordering is deterministic. Failing validation happens before issuance. A later insert failure rolls back the batch, and PostgreSQL retains any issued sequence values.

All **18 concurrency cases** passed. Independent PostgreSQL processes verified blocking PIDs and fresh state after the first transaction committed. Coverage includes overlapping allocation, Edit and Cancel in both orderings, catalog price updates and deactivation, independent workers, and controlled qualification, capacity and availability mutations. Those mutations exercise the shared contract with real database rows. D3's production endpoints must adopt the worker lock and protect existing commitments before integration acceptance. [Concurrency tests](../../tests/Feature/Manufacturing/StockAllocationConcurrencyTest.php) · [Locking contract](../integration/scrum-31-workforce-allocation-contract.md)

## Automated verification

| Evidence                 | Result                                                                                                                                                                                       |
| ------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Phase 2 regression       | 363 passed · 2,652 assertions                                                                                                                                                                |
| Full SCRUM-31 regression | 385 passed · 2,796 assertions · 0 failures · 0 skips                                                                                                                                         |
| PostgreSQL concurrency   | 18 Phase 2 cases passed in the full suite                                                                                                                                                    |
| Automated headless Edge  | 1280 × 900, 1024 × 768 and 768 × 900 passed. The established mobile restriction was verified at 480 px. The final light confirmation was verified at 1024 × 768 in both appearance settings. |
| Code quality             | Laravel Pint, PHPStan, TypeScript, Vite Plus formatting and lint, production build, and Git whitespace checks passed                                                                         |

Regression and HTTP fixtures used verified loopback PostgreSQL `iomdms_test`. The production build completed before the full Pest regression. The optional `fontaine` fallback notice and plugin timing diagnostic were non-blocking. Earlier SCRUM-28 to SCRUM-30 behavior remains covered by the full suite.

## Authenticated HTTP performance

The benchmark used the real loopback Laravel endpoint, an authenticated Supervisor and session CSRF against `iomdms_test`. Omitting the token returned HTTP 419. Timing ran from dispatch through parsing the response. One warm-up per outcome was excluded. Each valid sample used a new empty Stock and created exactly 40 items. Each capacity rejection created zero. Test fixtures were removed afterwards.

| 40-item request              | Samples | HTTP |       Min |       P50 |       P95 |       Max | Within 5 s |
| ---------------------------- | ------: | ---: | --------: | --------: | --------: | --------: | ---------: |
| Valid allocation             |      20 |  201 | 238.62 ms | 255.87 ms | 369.91 ms | 377.93 ms |       100% |
| Capacity-rejected allocation |      20 |  422 | 235.88 ms | 249.45 ms | 367.44 ms | 367.81 ms |       100% |

Both outcomes met the proposal's 95% target in this measured local serial workload. Production-scale throughput and latency remain unmeasured.

## Developer-confirmed manual acceptance

Avishka confirmed **18 passed, zero failed and zero pending** using the isolated demo. The table records the supplied case identifiers and stage labels. The automated browser smoke is separate evidence.

| Stage                                                      | Case | Result |
| ---------------------------------------------------------- | ---- | ------ |
| A · Allocation form and input validation                   | A01  | PASS   |
| A · Allocation form and input validation                   | A02  | PASS   |
| A · Allocation form and input validation                   | A03  | PASS   |
| A · Allocation form and input validation                   | A04  | PASS   |
| A · Allocation form and input validation                   | A05  | PASS   |
| A · Allocation form and input validation                   | A06  | PASS   |
| A · Allocation form and input validation                   | A07  | PASS   |
| A · Allocation form and input validation                   | A08  | PASS   |
| B · Availability and alternative-worker advice             | B01  | PASS   |
| B · Availability and alternative-worker advice             | B02  | PASS   |
| B · Availability and alternative-worker advice             | B03  | PASS   |
| B · Availability and alternative-worker advice             | B04  | PASS   |
| C · Successful allocation                                  | C01  | PASS   |
| C · Successful allocation                                  | C02  | PASS   |
| D · Security, history, maximum quantity and responsiveness | D01  | PASS   |
| D · Security, history, maximum quantity and responsiveness | D02  | PASS   |
| D · Security, history, maximum quantity and responsiveness | D03  | PASS   |
| D · Security, history, maximum quantity and responsiveness | D04  | PASS   |

## Database preservation and final demo evidence

The confirmed SQL and migrations are unchanged. Preparation of `iomdms_weekly_stock_demo` used a verified backup, added four dedicated Stock headers, and preserved the original 26 numbered historical items, the legacy item and all prior rates. The normal development database was untouched.

During manual testing, the Anusha Stock `bc831392-9dae-46c8-826c-cea1f15dce38` for 7 December 2026 was allocated before validation testing finished. A fresh backup was fully decoded and verified to contain all six items. The targeted reset removed only `NET-000027` through `NET-000032` after confirming Planned status, zero progress, no completion, verification or earnings fields, and no downstream references. The Stock header and workforce data were preserved. The sequence stayed at 32, and the allocation page was verified eligible again.

The final read-only check of the loopback demo database found 48 Stocks and 33 StockItems. The completed acceptance run populated Anusha's planned quantity of six as follows.

| Final serials                     | Units | Status  | Progress | Applied rate |
| --------------------------------- | ----: | ------- | -------: | -----------: |
| `NET-000033` through `NET-000036` |     4 | Planned |       0% |       125.50 |
| `NET-000037` through `NET-000038` |     2 | Planned |       0% |       210.25 |

The six reset identifiers remain absent. The historical `NET-000001` through `NET-000026` and `DEMO-S29-READONLY-001` remain present. The sequence returned `last_value = 38` and `is_called = true`. The next available number was inferred as `NET-000039` without issuing it. The final audit performed no demo writes.

## Remaining integration

Verify allocation against D3's real qualification, capacity, availability and assignment writers in both transaction orderings before production exposure. Their use of the worker lock is required for the cooperative concurrency guarantee. Final team integration, production-scale performance verification, and separate approval for production allocation remain pending.
