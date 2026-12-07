# IOMDMS PostgreSQL schema setup

Run these commands from the repository root in Windows Command Prompt.
Use a new local test database so the existing application database is not changed.
If the test database name already exists, choose a new name and use it in all three commands.

```cmd
psql -h 127.0.0.1 -p 5432 -U postgres -d postgres -c "CREATE DATABASE iomdms_schema_test;"
psql -h 127.0.0.1 -p 5432 -U postgres -d iomdms_schema_test -v ON_ERROR_STOP=1 -f "database\sql\IOMDMS_confirmed_schema.sql"
psql -h 127.0.0.1 -p 5432 -U postgres -d iomdms_schema_test -c "SELECT COUNT(*) AS table_count FROM information_schema.tables WHERE table_schema = 'iomdms' AND table_type = 'BASE TABLE';"
```

## Verification result

Avishka created a fresh local PostgreSQL test database named
`iomdms_schema_test_avishka` and ran the IOMDMS schema script. The script
finished with `COMMIT` without errors. She verified that all 34 tables
were created in the `iomdms` schema.

## Net Type lifecycle and name uniqueness

All three project developers approved both SCRUM-28 schema changes. The confirmed SQL defines `iomdms.net_types.status` as `VARCHAR(20) NOT NULL DEFAULT 'active'`, with a check constraint permitting `active`, `inactive`, and `discontinued`. The separate `uq_net_types_name_ci` unique index on `lower(type_name)` enforces case-insensitive names across all statuses on both creation and rename.

| Current status | Meaning                                     | Manager transitions       |
| -------------- | ------------------------------------------- | ------------------------- |
| Active         | Available for new stock allocations         | Deactivate or discontinue |
| Inactive       | Temporarily unavailable for new allocations | Reactivate or discontinue |
| Discontinued   | Retained for historical records             | Terminal                  |

The status migration gives existing net types the default active status and preserves their UUIDs, names, and prices. Status changes retain worker qualifications, stock items, historical applied prices, earnings, and payments. Previously allocated stock can continue through its workflow. Historical lookups must resolve types in every status.

- New allocations in SCRUM-31 must use only active net types. At StockItem creation, copy the applicable current manufacturing rate to `stock_items.applied_unit_price`. Later catalog price updates must preserve the applied prices of existing StockItems.
- **M08** must record Net Type rate changes through the shared audit functionality when it becomes available.

### Updating each developer's database

After merging, confirm the configured PostgreSQL target is your own local database. Apply the targeted migrations in order. Laravel skips migrations already recorded in its ledger. Avishka's development database already has the status migration. Apply its index migration only after Avishka's review and approval. Developers whose databases still lack the status migration need both commands.

```cmd
php artisan migrate --path=database/migrations/2026_12_04_000000_add_status_to_net_types_table.php
php artisan migrate --path=database/migrations/2026_12_04_000001_add_unique_name_index_to_net_types_table.php
```

The status migration is forward-only because removing the column would erase lifecycle data. During the index migration, PostgreSQL briefly blocks writes to the catalog while it checks for duplicate names and builds the index. If duplicate groups exist, the migration stops and reports their normalized names and counts. Review those records with the team before rerunning. The migration preserves all records and foreign keys.

For a fresh installation, import the updated confirmed SQL and follow the targeted migration paths in the [repository setup guide](../../README.md#local-postgresql-setup). The SQL already defines both changes. The targeted migrations accept that schema and record both changes in Laravel's migration ledger. Automated tests cover fresh and existing schemas in `iomdms_test`.

## SCRUM-29 workforce integration contract

Weekly Stock lets Supervisors list Stock headers and create, edit or cancel Planned batches. Its manufacturing query layer reads the confirmed workforce tables so Avishka can test independently. During final integration, test registration, zone reassignment and worker relocation with Abishek's M02 implementation. Verify both overlapping assignments deny access and valid non-overlapping handovers work. Exercise StockItem creation alongside batch edits and cancellation and verify qualification, capacity and applied-price behavior across the integrated workflows.

| Proposed shared model                                                          | Confirmed relationship and ownership                                                                                                                                                                                                                                               |
| ------------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `App\Models\User`                                                              | Existing identity model for `iomdms.system_users` with UUID `user_id`. A verified `supervisor` account also requires a Supervisor profile.                                                                                                                                         |
| `App\Models\CompanyStaff`, `App\Models\Supervisor`, `App\Models\OutsideWorker` | Proposed names to coordinate with M02. Profiles share the user UUID through `company_staff.user_id`. `outside_workers.zone_id` references the worker's current zone. A worker eligible for creation has role `outside_worker`, account status `active`, and staff status `active`. |
| `App\Models\Zone`, `App\Models\SupervisorZoneAssignment`                       | Proposed M02 names. Zones use UUID `zone_id`. The `delivery_day` is independent of production weeks. Assignments use UUID `assignment_id` and connect Manager UUID, Supervisor UUID, and zone UUID. SQL statuses are `scheduled`, `active`, `ended`, and `cancelled`.              |
| `App\Models\Stock`                                                             | M03 model for `iomdms.stocks` with UUID `stock_id`. The `outside_worker_id` references `outside_workers.user_id`. Each new header starts `planned` with a positive integer quantity. A worker can have one non-cancelled Stock per production week.                                |

- The list uses the worker's current zone and the Supervisor's current access. Authorization requires an `active` assignment covering the action date. Creation additionally requires one matching assignment to cover the selected Monday through Sunday. Start and end dates are inclusive, and a null end date is open-ended. Dates use `Asia/Colombo`, and creation accepts the current Monday or a later Monday. Historical records in authorized zones can include workers who are no longer eligible for new batches. A date selected in the list filter is normalized to its production Monday.
- The Supervisor-to-zone relationship is one-to-one at any point in time. A Supervisor can manage one zone, and a zone can have one Supervisor. Weekly Stock blocks access to workers and Stocks and disables creation when the current assignment is missing or either side conflicts. Create and Edit also reject overlaps on either side anywhere in the selected Monday–Sunday week. The checks use active assignments with inclusive effective dates. Historical and future reassignments can share an endpoint when their dates do not overlap. The list keeps the week and worker filters and ignores legacy zone values. Worker relocation can change historical visibility because the Stock header carries no zone snapshot.
- The listing uses one PostgreSQL Repeatable Read snapshot for authorization, worker options, filter validation, pagination totals and page rows. A request already using a snapshot can finish with that snapshot's view after a reassignment commits. A new listing request reevaluates access. Create, Edit and Cancel independently recheck access under their write-side locks.
- SCRUM-23 owns enforcement when creating, activating or reassigning workforce assignments. Its transaction must lock affected Supervisor rows, then zone rows, then assignment rows before checking overlaps on both endpoints. Lock rows within each group in ID order. SCRUM-29 takes the same endpoint locks and locks assignments touching either endpoint before rechecking current and selected-week eligibility on writes.
- SCRUM-24 owns Outside Worker registration. Publish a valid `system_users` account with role `outside_worker`, a corresponding `company_staff` record, and an `outside_workers` profile with a valid `zone_id`, using the shared user UUID. Register the records together so Weekly Stock sees a complete profile. Weekly Stock permits new batches only for workers whose account and staff record are both active and whose current zone is authorized. Coordinate changes to worker records with the same lock order used across M02 and manufacturing.
- Edit and Cancel require current access to the existing worker's zone, `planned` status, and zero associated StockItems. Editing can change the worker, week and quantity. It rechecks the same eligibility and full-week assignment rules as creation and preserves the Stock UUID and status. Cancellation changes only the status to `cancelled` and retains the batch in scoped historical listings. Cancelled, in-progress and completed batches are read-only.
- SCRUM-30 and SCRUM-31 must lock the same Stock header with `SELECT ... FOR UPDATE` inside their transaction before checking its latest status or inserting any StockItems. Recheck authorization, status and eligibility after acquiring the lock and hold it through commit. Use the same order when applicable: Stock header, Supervisor, zone, assignments, worker records, then child writes. The foreign key alone cannot enforce these lifecycle rules.
- SCRUM-30 owns creation of uniquely numbered StockItems. Each item has a unique `stock_items.unique_net_no` enforced by the confirmed schema. SCRUM-31 owns qualification-based allocation. Verify the worker is qualified for the Net Type and enforce remaining weekly capacity inside the allocation transaction, taking concurrent allocations into account. Use only Active Net Types for new items, snapshot the current manufacturing rate in `stock_items.applied_unit_price` at item creation, and preserve historical applied prices when catalog prices change.
- A Planned header can have zero StockItems. Later StockItems can contain multiple Net Types. The browser prevents repeat submissions while a request is pending. Application validation checks the worker/week pair and excludes the current Stock when editing. PostgreSQL arbitrates writes that pass validation concurrently. A request may receive a duplicate error while cancellation is still pending. Retry after cancellation commits.

## SCRUM-29 Weekly Stock index

`uq_stocks_worker_week_active` enforces one Planned, In Progress or Completed Stock per worker and week. Cancelled rows remain visible in history and allow a replacement. Keep `idx_stocks_worker_week` for worker/week lookups that include cancelled history.

Fresh installations get the index from the confirmed SQL. Run the targeted migration to validate its definition and record it in Laravel's ledger. For an existing database, confirm the configured target and obtain approval before running this command. Apply any outstanding SCRUM-28 migrations separately using the order above.

```cmd
php artisan migrate --path=database/migrations/2026_12_06_000000_add_unique_worker_week_index_to_stocks_table.php
```

The transactional migration locks `iomdms.stocks` against writes while checking non-cancelled worker/week groups and creating or verifying the index. If duplicates exist, it reports the worker UUID, week and count, then stops. Review the affected records with the team before rerunning. The migration preserves records and foreign keys.

## SCRUM-30 numbered StockItems

`iomdms.stock_item_net_no_seq` is a standalone PostgreSQL `BIGINT` sequence with a minimum of 1, increment of 1, `NO CYCLE`, and `CACHE 1`. The server issues `NET-` numbers globally with a minimum of six digits. `NET-999999` advances to `NET-1000000` when there is no intervening issuance. The sequence never resets by worker, zone, week or year. The existing `stock_items.unique_net_no` constraint remains the final authority. Preserve existing serials exactly and keep issued numbers permanent.

Fresh installations receive the sequence from the confirmed SQL. After obtaining the approved schema changes, each developer should verify the database target and migration ledger, apply outstanding targeted migrations in the documented order, then run this targeted migration only after approval for that database.

```cmd
php artisan migrate --path=database/migrations/2026_12_06_000001_create_stock_item_net_no_sequence.php
```

The migration holds a `SHARE ROW EXCLUSIVE` lock on StockItems while inspecting the identifier namespace. It reserves the suffix of any case-insensitive `NET-` identifier consisting entirely of digits, regardless of padding, and starts a new sequence above the highest such suffix. Other identifiers remain untouched. Numeric values that exhaust the available BIGINT range stop migration. A sequence that already exists must match the required definition and have a next value above the stored numeric suffixes. An incompatible or exhausted sequence stops migration for review. The migration never rewinds it. Retain the sequence state when restoring data, including numbers issued and lost to rollbacks. A live catalog check can compare with retained records but cannot reconstruct issuance history after an external reset or a data-only restore. PostgreSQL does not roll back `nextval`, so failed operations can leave gaps. The migration is forward-only to preserve number history.

The internal writer generates one complete allocation for an existing Planned Stock with zero items. Line quantities must be positive integers, each Net Type may appear only once, and the total must equal the planned quantity. The parent remains Planned. New items capture the exact current rate from the locked Active Net Type and begin Planned at zero progress without verification, handover or earnings data. A generated-number collision aborts the item transaction without rewinding the sequence. Price changes preserve prior snapshots.

## SCRUM-31 allocation contract

The Phase 2 generator always validates qualification, per-type capacity and approved weekly availability inside its write transaction. It locks the worker before reading those inputs. Creation, editing and generation share an application limit of 1,000 items. The SQL column and constraints are unchanged. Supervisor StockItem details remain read-only. Production allocation and alternative-worker routes require a later integration decision.

D3's qualification, capacity and availability writers must share the worker serialization protocol and protect existing commitments. See the [SCRUM-31 workforce allocation contract](../../docs/integration/scrum-31-workforce-allocation-contract.md) for the lock order, shared rules and integration responsibilities. Physical printing, correction and production rollout remain separate decisions. The proposal targets 95% of routine submissions of up to 40 items within five seconds.

## SCRUM-34 StockItem discrepancies

The confirmed SQL now contains 35 domain tables. It adds only `iomdms.stock_item_discrepancies` and its indexes for item history and open issues. The table protects its StockItem, reporter and resolver references with restrictive foreign keys. Category, nonblank description, resolution completeness and chronology are enforced in PostgreSQL. The final decision and its evidence stay independent of manufacturing progress and finance.

After verifying the database target and obtaining approval, upgrade an existing database by applying this targeted migration after its earlier targeted migrations. A fresh install imports the confirmed SQL first. Run the same command to recognize its existing table and record the migration. Reapplying the path preserves discrepancy history. The migration is forward-only.

```cmd
php artisan migrate --path=database/migrations/2026_12_07_000000_create_stock_item_discrepancies_table.php
```

SCRUM-35 dashboard reads require this table. Before the update, authorized office users see an unavailable dashboard state. SCRUM-34 writes also require `MANUFACTURING_VERIFICATION_ENABLED=true` and a `local` or `testing` environment. Manager monitoring remains read-only. Production continues to block the SCRUM-34 writes when the flag is enabled.
