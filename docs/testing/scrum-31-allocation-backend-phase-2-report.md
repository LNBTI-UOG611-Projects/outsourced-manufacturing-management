# IOMDMS SCRUM-31 — Phase 2 backend testing report

| Attribute               | Value                                                        |
| ----------------------- | ------------------------------------------------------------ |
| Task                    | SCRUM-31 / M03-T04 · Qualification/capacity-based allocation |
| Developer               | Avishka Sanduni (D2), Team H                                 |
| Branch                  | `work/avishka`                                               |
| Foundation              | `88a5001409ebc26c90f8d39a44757a6a67e5c8a8`                   |
| Main baseline           | `5505e7c0ff6c7042d87af9fbe57bee4ee79d4737`                   |
| Prior regression        | 285 passed · 2,186 assertions · 0 failures · 0 skips         |
| Prior manual acceptance | 44/44 developer-confirmed checks for SCRUM-30                |

The branch was clean before implementation, and its tip and main matched the live GitHub refs. The approved Phase 2 scope includes backend allocation, read-only alternatives, and a unified quantity guard. This report covers independent D2 backend verification. No new browser acceptance is recorded.

## Implementation and policy

The existing `GenerateStockItems` transaction requires the concrete `StockAllocationValidator`. The writer accepts a Supervisor, Stock UUID, expected header and distinct integer type/quantity lines. It resolves the authoritative header and worker zone, checks the current full-week assignment and worker eligibility, and verifies active Supervisor staff, account, role and email state again under database locks. The writer locks catalog types, applies qualification, per-type capacity and approved availability checks, then issues numbers and inserts the whole batch. The Stock remains Planned. The existing rate, numbering and historical item rules are preserved.

Qualification uses the worker/Net Type pair. Committed items on non-cancelled Stocks use capacity in the relevant week, including Completed and Verified items. The worker-wide approved quantity ceiling and the per-type limits are independent. An approved unavailability blocks allocation, and multiple approved decisions require review, including identical duplicates. Cancelled parents with items and overfilled historical headers block new allocation. The shared 1,000-item limit applies to new or edited headers and generation. Existing oversized records remain readable, and authorized empty headers can still be edited down or cancelled.

The generator uses **Read Committed**. It locks the Stock header, Supervisor profile, zone, relevant assignments in UUID order, the Outside Worker row with `FOR NO KEY UPDATE`, Supervisor and worker account and staff rows, selected catalog rows in UUID order, qualification rows in Net Type order, and approved availability rows in request UUID order. It then reads current usage and validates before issuance and insert. The worker lock is specific to the Outside Worker row and precedes related shared locks. A nested generation transaction must use Read Committed. Advisory reads through the controller use a separate read-only Repeatable Read snapshot. [Lock and D3 handoff contract](../integration/scrum-31-workforce-allocation-contract.md)

## Phase 3 caller contract

| Unregistered action      | Contract                                                                                                                                                                                                                                                                                                                                                                                                                                                                                  |
| ------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `allocationOptions`      | Returns authoritative display context in `stock`, including fixed worker, zone, week, planned quantity, status and item count. Also returns `eligibility`, Active qualified `netTypes` with exact-rate strings and per-type counts, `availability` with worker-wide limits, `maxPlannedQuantity`, and `backUrl`.                                                                                                                                                                          |
| `allocate`               | Accepts JSON `expected` with `outside_worker_id`, `week_start_date`, and integer `planned_quantity`, plus `lines` with `net_type_id` and integer `quantity`. Success returns 201 and `itemsUrl`. Already allocated returns 409 with `status: already_allocated` and `itemsUrl`. Stale header returns 409 with `status: stale_stock`. Other business/input errors use Laravel's 422 error format. A sequence collision has a `sequence` error. A generation failure returns a generic 503. |
| `allocationAlternatives` | Accepts `scope` of `single_type` or `full_allocation` and `lines`. Returns the scope, week, checked quantities, and at most ten same-zone alternatives ordered by worker UUID. The result labels the existing-workflow prerequisite as `create_stock`, `use_existing`, `edit_existing`, or `review_existing`. It makes no database writes.                                                                                                                                                |

The item and return URLs use the existing validated Worker filter, production-week filter and return page. The action contracts are exercised through routes registered only by feature tests. No allocation or advice route is registered in the application.

## Regression and execution evidence

The preflight used Laravel's `testing` environment and verified the PostgreSQL driver, the configured and actual `iomdms_test` target, and a loopback server at `127.0.0.1:5432`. The existing reset guard remains in place. Subprocesses independently verify their database before operating.

| Run                         | Passed | Assertions | Failures | Skips |
| --------------------------- | -----: | ---------: | -------: | ----: |
| SCRUM-30 baseline           |    285 |      2,186 |        0 |     0 |
| Phase 2 final full Pest run |    363 |      2,652 |        0 |     0 |
| Difference                  |    +78 |       +466 |        0 |     0 |

The first full run overlapped the production build and failed one existing Weekly Stock page-rendering test while a font stylesheet was being replaced. The final run used the completed build and passed without a code or test change for that incident.

The SCRUM-30 suite still covers sequence issuance, global collision rollback, legacy IDs, exact price snapshots, old items, authorization, navigation and read consistency. Its fixtures now use real qualifications. The old callback-based lock probe was replaced with a test-only PostgreSQL query event probe. The new suites exercise the JSON contract, account and staff authorization, allocation boundaries, approved availability, replay, failure after insert, historical usage, and scoped alternatives.

All 18 Phase 2 PostgreSQL concurrency cases passed. For 17 blocking cases the harness held the first transaction open, confirmed its backend PID in `pg_blocking_pids()` for the second operation, committed the first and verified what the second observed. The independent-worker case completed a second allocation while the first transaction remained open.

| Competing operations                                                           | Verified outcome                                                                                                                                                                                                                                                                                                                    |
| ------------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Two allocations for one Stock                                                  | First allocation committed three uniquely numbered items. The waiting application allocation saw the populated Stock and returned already allocated.                                                                                                                                                                                |
| Allocation versus real Weekly Stock Edit or Cancel                             | When allocation committed first, both waiting header writes rejected the populated Stock. With Edit first, allocation rejected the changed header. With Cancel first, allocation rejected the Cancelled parent.                                                                                                                     |
| Allocation versus controlled qualification, capacity or availability mutations | A waiting simulated mutation saw committed allocation and protected existing commitments. With the mutation first, allocation observed the deleted qualification, capacity reduced below the request, newly inserted approval, or pending request changed to approved. All four reverse cases rejected allocation before numbering. |
| Allocation versus real Manager Net Type price and status updates               | With allocation first, stored items retained 120.50 after the catalog changed. A price of 99.95 committed first became the new applied rate. Deactivation committed first blocked allocation.                                                                                                                                       |
| Independent workers                                                            | Two workers in different authorized zones allocated successfully while transactions overlapped, with six distinct numbers and no partial allocations. This case does not measure throughput for workers sharing a Supervisor or zone lock.                                                                                          |

The D3 simulations run against real PostgreSQL rows and follow the planned worker-lock protocol. D3 endpoint implementation and integrated acceptance remain pending. [Concurrency suite](../../tests/Feature/Manufacturing/StockAllocationConcurrencyTest.php)

| Quality check                 | Result                                        |
| ----------------------------- | --------------------------------------------- |
| Laravel Pint and PHPStan      | Passed, PHPStan reported zero errors          |
| TypeScript                    | Passed                                        |
| Vite Plus formatting and lint | Passed, lint reported zero errors or warnings |
| Production build              | Passed                                        |
| Git whitespace                | Passed for tracked and new files              |

The build reported the optional `fontaine` optimization dependency and a plugin timing diagnostic. Neither prevented the build.

## Performance verification

The proposal measures at least 95% of routine valid and rejected allocation submissions up to 40 items returning within five seconds. For local service benchmarking, prepare synthetic eligible 40-item headers and capacity fixtures before timing. Time the actual writer invocation with a monotonic clock and retain separate valid and capacity-rejected samples. Collect median, p95, and the fraction within five seconds. Roll back the test fixture after each sample and use the verified test connection. Final integration must repeat the measurement with the approved HTTP route, representative records, and agreed traffic, including contention and validation failures. A service-only timing excludes the HTTP and browser layers.

Two warm-up iterations per outcome were excluded, followed by 20 measured runs per outcome. The valid request used one type with capacity of at least 40. The rejected request used the same planned quantity, with capacity set to 39. Fixture creation, verification queries and fixture rollback were outside the timed interval.

| 40-item service request | Samples |   Median |      p95 |  Maximum | Within 5 s |
| ----------------------- | ------: | -------: | -------: | -------: | ---------: |
| Valid                   |      20 | 13.86 ms | 25.59 ms | 26.07 ms |      20/20 |
| Capacity-rejected       |      20 | 14.63 ms | 21.07 ms | 21.48 ms |      20/20 |

These were local serial invocations in a test transaction. They establish neither end-to-end compliance nor representative load performance.

## Changed paths

| Change                | Files                                                                                                                                                                                                                                                                                       |
| --------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Modified PHP          | `app/Http/Controllers/Manufacturing/WeeklyStockController.php`, `app/Http/Requests/Manufacturing/StoreWeeklyStockRequest.php`, `app/Manufacturing/GenerateStockItems.php`, `app/Manufacturing/NetNumberGenerator.php`, `app/Manufacturing/WeeklyStockWorkforce.php`, `app/Models/Stock.php` |
| New PHP               | `app/Http/Requests/Manufacturing/AllocateWeeklyStockRequest.php`, `app/Manufacturing/StockAllocationOptions.php`, `app/Manufacturing/StockAllocationValidator.php`, `app/Manufacturing/StockItemNumberUnavailable.php`                                                                      |
| Modified UI           | `resources/js/components/manufacturing/weekly-stock-batch-form.tsx`                                                                                                                                                                                                                         |
| Modified tests        | `tests/Feature/Manufacturing/StockItemTest.php`, `tests/Feature/Manufacturing/WeeklyStockBatchTest.php`                                                                                                                                                                                     |
| New tests and support | `tests/Feature/Manufacturing/StockAllocationTest.php`, `tests/Feature/Manufacturing/StockAllocationConcurrencyTest.php`, `tests/Support/StockItemFixtures.php`, `tests/Support/StockAllocationParticipant.php`                                                                              |
| Documentation         | `database/sql/README.md`, `docs/integration/scrum-31-workforce-allocation-contract.md`, `docs/testing/scrum-31-allocation-backend-phase-2-report.md`                                                                                                                                        |

## Next phase and integration

The next phase can wire the dedicated Supervisor allocation page to the verified contracts after approval. Browser acceptance and representative HTTP performance remain pending, as do production route exposure and verification against D3's real qualification, capacity, availability and assignment endpoints. Shared session invalidation after role or account changes remains outside allocation. Label and reprint policy, separately authorized corrections, and sequence-state preservation during recovery remain integration responsibilities.

Any prior demo-only script that called the old writer with a callback must be updated before reuse. Seed valid demo qualifications with sufficient weekly capacity, confirm the demo Stock, workforce and availability satisfy the contract, and call the four-argument writer. No development or demo database changes were made in Phase 2. The confirmed schema, migrations and production route table are unchanged.
