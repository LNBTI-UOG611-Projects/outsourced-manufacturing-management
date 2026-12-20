# IOMDMS SCRUM-29 — Technical Testing Report

| Document attribute                           | Value                                                                       |
| -------------------------------------------- | --------------------------------------------------------------------------- |
| Project                                      | Integrated Outsourced Manufacturing and Delivery Management System (IOMDMS) |
| Team                                         | Team H                                                                      |
| Developer                                    | Avishka Sanduni (D2)                                                        |
| Jira and task reference                      | SCRUM-29 / M03-T02 — Weekly Stock Batch Setup                               |
| Development branch                           | `work/avishka`                                                              |
| Foundation commit                            | `e24cdca47b95761968de78b24729b4e91c3afae7`                                  |
| Report version and date                      | 1.0 · 6 December 2026                                                       |
| Business timezone                            | `Asia/Colombo`                                                              |
| Implementation state                         | Uncommitted at report preparation                                           |
| Final automated result                       | 250 tests passed, 1,966 assertions                                          |
| Combined developer-confirmed manual evidence | 56 passed, 4 unverified, 0 confirmed failures                               |
| Final audit verdict                          | **READY FOR COMMIT**                                                        |

The project title above follows the reporting brief. The repository README uses “Integrated Outsourced Manufacturing & Distribution Management System.” The branch and foundation commit were verified against Git. The report follows the evidence conventions used for SCRUM-28. [Repository README](../../README.md) · [SCRUM-28 testing report](scrum-28-net-type-management-test-report.md)

## 1. Purpose and approved requirements

The initial Weekly Stock implementation let Supervisors list and create Planned Stock headers for outside workers. Later team-approved corrections introduced editing and cancellation, removed manual zone selection and filtering, established one non-cancelled Stock per worker and week, clarified temporal one-to-one zone assignments, and closed the listing consistency race.

| Area                           | Final rule                                                                                                                                                                                                                                                                                                                                                                                                                         |
| ------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Access and zone resolution     | Only an authenticated, email-verified Supervisor with a Supervisor profile can use Weekly Stock. The server resolves the current zone automatically. A Supervisor can manage one zone at a time, and a zone can have one Supervisor at a time. Historical and non-overlapping future assignments remain valid. Conflicting current assignments block access. The interface has no manual zone selector or zone filter.             |
| Worker and week eligibility    | For Create and Edit, the selected worker must belong to the authorized zone, hold the Outside Worker role, and have active account and staff records. One active assignment must cover the action date and the entire Monday–Sunday production week. Any overlapping active assignment on either endpoint during that week blocks the write. Dates use `Asia/Colombo`, and only the current week or a future week can be selected. |
| Quantity and weekly uniqueness | Planned quantity is a positive integer within the PostgreSQL integer range. A worker can have one non-cancelled Stock for a given production week. Planned, In Progress, and Completed all count. A Stock can contain multiple Net Types through future StockItems.                                                                                                                                                                |
| Stock lifecycle                | New Stocks start Planned. Edit and Cancel require current zone access, Planned status, and zero StockItems. In Progress, Completed, Cancelled, and Planned Stocks with StockItems are read-only. Cancellation retains the original Stock for history and allows an eligible replacement. The feature exposes no permanent deletion.                                                                                                |

## 2. Implementation overview

| Component                    | Responsibility                                                                                                                                                                                                                                                                                                                                                                            |
| ---------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Route and navigation         | The Supervisor navigation links **Workforce & Production → Weekly Stock**. The routes provide listing, creation, editing, and a dedicated cancellation POST. They use the existing authentication, email-verification, and Supervisor role middleware.                                                                                                                                    |
| Controller and authorization | `WeeklyStockController` builds the Inertia listing and handles writes. `WeeklyStockWorkforce` resolves effective assignments, checks conflicts in both directions, scopes workers to the authorized zone, and locks the relevant workforce records for write-time rechecks.                                                                                                               |
| Request and domain model     | `StoreWeeklyStockRequest` validates the worker UUID, Monday-based date, current or future week, and quantity. It rejects client-supplied status on Create and Edit. `Stock` maps to `iomdms.stocks` with a UUID primary key and date, quantity, and `StockStatus` casts.                                                                                                                  |
| Listing                      | The page displays the resolved zone, worker, production week, planned quantity, and status. Week and worker filters can be combined. The list paginates 20 rows at a time and preserves active filters across pages. Historical Stocks for inactive workers remain visible in the currently authorized zone.                                                                              |
| Dialogs and feedback         | The searchable Outside Worker picker shows eligible workers in the assigned zone. The zone is read-only. The production-week picker offers Mondays and opens inline. The Edit dialog preloads worker, week, and quantity. Choosing Cancelled requires confirmation before submission. Field errors appear in the form, and successful operations use the existing notification mechanism. |
| Layout and module ownership  | The feature uses the existing Supervisor shell and dialog components. Developer-confirmed acceptance includes desktop and tablet compatibility. Login, authentication configuration, shared middleware, and other developers’ workforce or manufacturing features are outside this implementation.                                                                                        |

[Routes](../../routes/web.php) · [Supervisor navigation](../../resources/js/components/application/supervisor-navigation.ts) · [Controller](../../app/Http/Controllers/Manufacturing/WeeklyStockController.php) · [Workforce authorization](../../app/Manufacturing/WeeklyStockWorkforce.php) · [Request validation](../../app/Http/Requests/Manufacturing/StoreWeeklyStockRequest.php) · [Stock model](../../app/Models/Stock.php) · [Stock status](../../app/StockStatus.php)

[Weekly Stock listing](../../resources/js/pages/supervisor/weekly-stock/index.tsx) · [Batch form](../../resources/js/components/manufacturing/weekly-stock-batch-form.tsx) · [Production-week picker](../../resources/js/components/manufacturing/production-week-picker.tsx)

## 3. Database integrity and migration

The approved targeted migration is `2026_12_06_000000_add_unique_worker_week_index_to_stocks_table.php`. The confirmed schema includes the same partial unique index.

```sql
CREATE UNIQUE INDEX uq_stocks_worker_week_active
ON iomdms.stocks (outside_worker_id, week_start_date)
WHERE status <> 'cancelled';
```

- The migration takes a `SHARE ROW EXCLUSIVE` lock on `iomdms.stocks` within its transaction. It reports worker UUIDs, weeks, and counts for duplicate non-cancelled groups and aborts before index creation if any exist.
- For a fresh import with the index already present, the migration checks the table, index definition, and PostgreSQL uniqueness and validity flags before recording it. An unexpected same-name definition causes the migration to fail.
- The historical lookup index `idx_stocks_worker_week` remains available for queries that include cancelled Stocks. The targeted migration does not rewrite records or foreign keys. Fresh and pre-index tests verified preservation against populated fixtures.
- The rollout recorded successful application on `iomdms` and `iomdms_weekly_stock_demo`. Both databases retained the two SCRUM-28 migrations for Net Type status and case-insensitive name uniqueness. No migration was executed during report preparation.
- The guarded initializer verifies the testing environment, PostgreSQL driver, and configured and live database name before rebuilding `iomdms_test`. It imports the confirmed SQL and applies the targeted setup migrations.

After receiving the approved schema changes, each developer should verify the local database and migration ledger. On an existing installation, apply any missing SCRUM-28 migrations in their documented order, then the SCRUM-29 target. If the duplicate check reports rows, review the affected records before retrying. On a fresh database, import the confirmed SQL and run the targeted setup paths so the ledger records the verified schema. Coordinate these changes through the approved branch and final integration workflow.

[Confirmed schema](../../database/sql/IOMDMS_confirmed_schema.sql) · [Targeted migration](../../database/migrations/2026_12_06_000000_add_unique_worker_week_index_to_stocks_table.php) · [Guarded test initializer](../../tests/Concerns/RefreshIomdmsDatabase.php) · [Database synchronization guide](../../database/sql/README.md)

## 4. Authorization and concurrency safeguards

The listing scopes worker options and Stock records to the resolved zone. A worker filter outside that scope is rejected. The write routes independently resolve the assignment, check the original Stock’s zone for Edit and Cancel, and validate the selected worker and week for Create and Edit. Worker relocation and assignment revocation are rechecked at submission. Client-supplied zone values do not determine access.

Edit and Cancel lock the parent Stock row before checking status and StockItems. Write transactions then lock the Supervisor, zone, and relevant assignments, followed by the worker records. An update or cancellation that encounters a changed status or existing StockItems is rejected. Application duplicate checks give a week-field error, and the partial unique index arbitrates competing writes. Only violations of that index are translated into the duplicate-week error. A replacement may be submitted after cancellation commits.

The listing opens a request-scoped, read-only PostgreSQL **Repeatable Read** transaction. Authorization, zone details, worker options, worker filter validation, pagination totals, and Stock rows use the same snapshot. Pagination and worker data are materialized before the transaction ends. An in-flight listing can finish with its original authorized snapshot after an assignment changes. A subsequent request reevaluates access against a fresh snapshot. Write-side authorization is independent of the listing snapshot.

| Evidence                                                  | What it establishes                                                                                                                                                                                                                                                                                                                      |
| --------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Two PostgreSQL sessions with competing inserts            | A competing insert waits for the first transaction and then fails with SQLSTATE `23505` for `uq_stocks_worker_week_active`.                                                                                                                                                                                                              |
| Two PostgreSQL sessions with cancellation and replacement | The competing replacement waits, then proceeds after the cancellation commits. The original cancelled row remains recorded.                                                                                                                                                                                                              |
| Two PostgreSQL connections during listing                 | A second connection commits either reassignment or a new assignment conflict after authorization and before listing queries. The in-flight response keeps consistent worker options, Stock rows, and pagination, excluding later inserts. The next request rejects the former worker filter and resolves the new zone or conflict state. |
| HTTP feature tests and source inspection                  | Tests exercise raw duplicate edits, injected PostgreSQL violations on Create and Edit, stale status, out-of-zone requests, and record preservation. The partial index also governs concurrent edits. These checks do not represent simultaneous HTTP edits or races involving future StockItem writers.                                  |

[Weekly Stock feature and snapshot tests](../../tests/Feature/Manufacturing/WeeklyStockBatchTest.php) · [Concurrent Stock write tests](../../tests/Feature/Manufacturing/WeeklyStockConcurrencyTest.php)

## 5. Automated testing evidence

The final run took place during the authorization integrity correction. The live PostgreSQL connection was verified as `iomdms_test` before the approved test reset. The production assets were built before the suite. This report records those results and repository verification.

| Implementation stage                               | Tests passed | Assertions |
| -------------------------------------------------- | -----------: | ---------: |
| Previous SCRUM-28 baseline                         |          161 |        944 |
| Initial SCRUM-29 implementation                    |          212 |      1,342 |
| Weekly Stock lifecycle and uniqueness enhancements |          242 |      1,687 |
| Temporal one-to-one assignment correction          |          248 |      1,858 |
| Final listing authorization consistency correction |      **250** |  **1,966** |

The final run had **zero failures and zero skipped tests**. It added two tests and 108 assertions relative to the one-to-one assignment milestone.

| Coverage area                      | Automated checks                                                                                                                                                                                                                                                 |
| ---------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Listing and validation             | Zone scoping, worker and week filters, filter normalization, pagination, positive integer range, malformed input, inactive workers, and Colombo week rollover.                                                                                                   |
| Access and assignment rules        | Guest, unverified, wrong-role and missing-profile access. Cross-zone reads and writes, forged zone values, missing or invalid assignments, conflicts on either endpoint, historical assignments, non-overlapping handovers, and overlaps during the target week. |
| Stock lifecycle and data integrity | Planned defaults, eligible edits, cancellation and replacement, repeat cancellation, stale requests, read-only states, and preservation of existing StockItems, qualifications, and applied prices.                                                              |
| Migration and uniqueness           | Fresh and pre-index schemas, duplicate reporting, same-name index definition validation, record and foreign-key preservation, raw duplicate inserts and updates, and index-specific validation feedback.                                                         |
| Concurrency and shared regression  | Two-connection snapshot tests and overlapping PostgreSQL Stock writes. The full suite also covers SCRUM-28 and existing shared authentication and authorization behavior.                                                                                        |

[Test configuration](../../phpunit.xml) · [Weekly Stock feature tests](../../tests/Feature/Manufacturing/WeeklyStockBatchTest.php) · [Stock write concurrency tests](../../tests/Feature/Manufacturing/WeeklyStockConcurrencyTest.php) · [SCRUM-28 regression evidence](scrum-28-net-type-management-test-report.md)

## 6. Developer-confirmed manual acceptance

The developer confirmed the following results on `iomdms_weekly_stock_demo`. Phases A–F cover original acceptance, G covers security and compatibility, I covers focused post-correction regression, and J covers the final smoke checks. The combined evidence spans implementation stages. Phase H remains unverified by the developer, with relevant assignment conflicts covered by automated tests.

| Phase     | Category                                          | Passed | Not manually verified |
| --------- | ------------------------------------------------- | -----: | --------------------: |
| A         | Automatic zone and interface                      |      6 |                     0 |
| B         | Creation and uniqueness                           |      7 |                     0 |
| C         | Planned Stock editing                             |      6 |                     0 |
| D         | Cancellation and replacement                      |      8 |                     0 |
| E         | Read-only restrictions                            |      4 |                     0 |
| F         | Zone authorization                                |      6 |                     0 |
| G         | Security and compatibility                        |      6 |                     0 |
| H         | Assignment conflict testing before the correction |      0 |                     4 |
| I         | Post-correction regression                        |      8 |                     0 |
| J         | Final smoke testing                               |      5 |                     0 |
| **Total** | **Combined manual evidence**                      | **56** |                 **4** |

There were **zero confirmed failures**. The earlier **33/35** preliminary result is separate from this total because some expectations were superseded by the approved business-rule corrections.

### Final smoke checks

| ID  | Developer-confirmed result                                                | Status |
| --- | ------------------------------------------------------------------------- | ------ |
| J01 | Avishka sees Colombo and only Colombo Stock records.                      | PASS   |
| J02 | The Anusha worker filter displays the correct records.                    | PASS   |
| J03 | The Dilani worker filter displays the correct records.                    | PASS   |
| J04 | Clearing all filters restores the listing and pagination works correctly. | PASS   |
| J05 | Nadeesha sees the no-assignment state and cannot create a Stock.          | PASS   |

Final smoke result **5/5 passed**, included in the combined evidence above.

## 7. Code quality verification

| Check                     | Reported final result                                                    |
| ------------------------- | ------------------------------------------------------------------------ |
| Laravel Pint              | Passed                                                                   |
| PHPStan                   | Passed                                                                   |
| TypeScript                | Passed                                                                   |
| Vite Plus formatting      | Passed                                                                   |
| Vite Plus lint            | Passed                                                                   |
| Production build          | Passed with the optional `fontaine` warning for optimized font fallbacks |
| Git whitespace validation | Passed for the feature changes                                           |

Dependency advisories were outside this verification scope.

## 8. Known limitations and final integration

- **Workforce.** SCRUM-23 owns prevention of temporal Supervisor-to-zone overlaps at the source. SCRUM-24 owns complete worker registration and handoff of role, account and staff status, and valid zone membership. Historical Stock visibility follows the worker’s current zone because the Stock header has no historical zone snapshot.
- **Future StockItems.** SCRUM-30 owns unique `stock_items.unique_net_no` assignment. SCRUM-31 owns qualification-based allocation and remaining weekly capacity enforcement. Use Active Net Types for new StockItems, snapshot the applicable manufacturing rate into `stock_items.applied_unit_price`, and preserve historical applied prices when catalog rates change.
- **Transaction boundaries.** A listing can finish with its original authorized snapshot. Future StockItem writers must lock the parent Stock and recheck authorization, status, and eligibility before inserting. Coordinate lock order across modules, using Stock header, Supervisor, zone, assignment rows, and worker records before child writes where applicable.
- **Integration acceptance.** Exercise registration, reassignment, worker relocation, StockItem allocation, capacity, and price history with the other developers’ modules. Keep Phase H’s four unverified manual checks separate from automated coverage. Individual SCRUM-29 acceptance is complete. Integrated system acceptance remains a team milestone.

[Workforce and manufacturing integration contract](../../database/sql/README.md#scrum-29-workforce-integration-contract)

## 9. Repository hygiene and readiness

The proposed commit covers the Weekly Stock implementation, its agreed database and test changes, the setup and integration documentation, and this report. Local environment configuration, credentials, backups, temporary launchers, and generated assets are outside that scope. The repository remains on `work/avishka` with nothing staged during report preparation. No test suite, build, or database migration was rerun to prepare the report.

**READY FOR COMMIT**

```text
SCRUM-29: Add Supervisor Weekly Stock setup and lifecycle controls
```
