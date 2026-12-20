# IOMDMS PostgreSQL initialization and identity upgrades

## Versioned architecture

The confirmed SQL is the immutable SQL-first domain bootstrap. It contains 35 domain tables and remains aligned with the accepted D2 snapshot. The ten migration paths in `App\Actions\IomdmsDatabase::migrations()` are the authoritative initialization order:

1. Fortify identity columns.
2. Password reset tokens.
3. Net type lifecycle status.
4. Case-insensitive net type name uniqueness.
5. Worker/week stock uniqueness.
6. NET number sequence.
7. Stock item discrepancy constraints and indexes.
8. `2026_12_19_050618_upgrade_identity_to_shared_foundation`.
9. `2026_12_19_220000_finalize_supervisor_zone_assignment_lifecycle`.
10. `2026_12_20_070000_restore_scheduled_supervisor_renewals`.

Migration 8 introduces the shared revised identity contract; migration 9 adds the approved Supervisor assignment lifecycle; migration 10 restores scheduled status for linked renewals. Neither the historical testing overlay nor the destructive reset helper participates in this path. The default starter user/cache/job migrations are deliberately excluded. An initialized database has 35 domain tables, ten migration entries and the domain password-reset table; it does not automatically create session/cache/job tables.

## Scheduled renewal status correction

Migration 10 restores `scheduled` and adds a check requiring a renewal parent
for that stored status. Ordinary assignments still must start today; the
renewal service alone creates the linked next-day `scheduled` record on its
parent's final day. The parent remains active through its inclusive end date.
Permissions, cards and history derive active/ended status from Asia/Colombo
dates, so effective scheduled renewals become active on read and expired
assignments become ended without a background job. Stored scheduled history
remains valid after its start date; no time-dependent CHECK constraint is used.
Existing overlap constraints and all dates/history are retained.

After verifying an explicitly authorized database and its preceding nine
migrations, apply only:

```powershell
php artisan migrate --path=database/migrations/2026_12_20_070000_restore_scheduled_supervisor_renewals.php
```

On 20 December 2026 this path was applied to `iomdms_avishka_manual` only.
Gampaha renewal `2288a02d-2add-4bb4-863c-9f2ff27710e8`, starting
21 December 2026, was corrected from active to scheduled. Its parent remains
active through 20 December. All other assignment fields and all other business
records were verified unchanged. The preserved `iomdms` was not accessed.

## Supervisor assignment lifecycle upgrade

`2026_12_19_220000_finalize_supervisor_zone_assignment_lifecycle.php` follows
all eight existing migrations. It does not edit the confirmed SQL bootstrap.
Fresh installations import that bootstrap and apply the ten ordered migrations
from `IomdmsDatabase::migrations()`. Automated initialization uses the same order
and remains guarded to `iomdms_test`.

The upgrade makes `effective_to` mandatory and adds description, cancellation
timestamp/Manager/reason, a restrictive renewal parent foreign key, and a unique
renewal-parent index. Migration 9 initially restricted status to active, ended
and cancelled; migration 10 additionally permits scheduled linked renewals.
The existing Manager index is retained; additional indexes support cancellation
ownership and Supervisor/zone date queries. It installs PostgreSQL `btree_gist`
and two GiST exclusion constraints, one per Supervisor and one per zone. The
database role must have permission to install that extension, or a DBA must
install it through the approved deployment procedure first.

Planned dates remain inclusive and immutable through renewal/cancellation.
Generated `occupancy_period` is `[effective_from, effective_to + 1 day)` for
non-cancelled records. For cancelled records it ends exclusively on the
Asia/Colombo cancellation date: earlier occupied dates remain protected, while
the cancellation date is available for replacement. The exact timestamp and
reason preserve the partial-day history; this date-granularity occupancy model
does not claim that the original Supervisor never worked that morning.

The migration takes the existing account/assignment advisory lock and an
exclusive assignment-table lock. Before DDL it reports assignment IDs with
missing end dates, legacy scheduled/cancelled states or overlapping periods.
It stops without inventing historical dates, cancellation events, renaming,
merging or deleting records. Resolve those cases through an explicitly reviewed
data plan and a separately approved maintenance window. Rollback is forward-only
because discarding renewal and cancellation evidence would lose history.

The manual database's earlier open-ended sample assignment blocker was resolved
through the developer's separately authorized assignment-table-only cleanup,
then migration 9 was applied. No legacy end dates were invented. Other targets
still require an explicit data review and deployment approval.

For a **later explicitly authorized target**, verify Laravel's actual host,
database and preceding eight ledger entries before running only:

```powershell
php artisan migrate --path=database/migrations/2026_12_19_220000_finalize_supervisor_zone_assignment_lifecycle.php
```

The ordinary local `.env` may point to the preserved `iomdms`; the command alone
does not choose a safe target. Use the approved target's isolated runtime
configuration. No unrestricted migration, reset or environment edit is required.
The revised Zone Management UI and writers require these lifecycle migrations.
An unmigrated target must be upgraded explicitly before acceptance testing.

## Current schema reference

`IOMDMS_current_schema.sql` is a schema-only PostgreSQL dump of the verified
`iomdms_avishka_manual` structure after all ten ordered migrations. It includes the whole
domain structure, identity changes, extensions, public migration-ledger table,
sequences, indexes and constraints. It contains no rows, credentials, password
hashes, migration ledger entries or live sequence values. A schema-only dump is
not a data/sequence backup and is not a replacement for ordered initialization.

The file did not exist before this feature. It is generated from the actual
PostgreSQL catalog, not maintained as handwritten DDL. Generate it only when no
test runner is performing schema changes, after verifying `current_database()`
is exactly the explicitly approved target and its migration ledger is complete:

```powershell
pg_dump --host=127.0.0.1 --port=5432 --username=postgres --dbname=iomdms_avishka_manual --schema-only --no-owner --no-privileges --no-tablespaces --no-security-labels --restrict-key=IOMDMSCurrentSchema --file=database/sql/IOMDMS_current_schema.sql
```

Supply the configured test role and credentials securely; never commit a
password environment file. The fixed psql restrict key makes structural
comparison reproducible and is not an authentication secret. Verification uses
a second schema-only dump and compares it byte-for-byte after normalizing only
terminal empty lines to one final LF newline, then checks the live
required columns, validated constraints, indexes and migration ledger. Keep
`IOMDMS_confirmed_schema.sql` immutable. The current reference remains separate.

## Fresh installation

Install dependencies from the lockfiles, prepare a new environment file and application key, and configure the separate PostgreSQL connection fields as described in the [root guide](../../README.md). The explicit target replaces the database name and disables a connection URL for this command; the host, port and credentials come from the configured `pgsql` connection.

```powershell
createdb --host=127.0.0.1 --port=5432 --username=postgres iomdms_tempmain_dev
php artisan iomdms:database --database=iomdms_tempmain_dev --no-interaction
```

Use an authorized PostgreSQL role and enter credentials securely when prompted. The command prints the actual connected database name, verifies that it matches the requested target, refuses preserved database names and refuses existing application tables or sequences. It imports the SQL transaction and then invokes Laravel's migrator with the explicit ordered paths. An unexpected migration failure is reported; it never resets the target. Once SQL import has succeeded, resume with explicit `--upgrade` after resolving the reported issue.

Running fresh initialization a second time fails safely. Running upgrade again after completion reports that nothing needs migrating. No default user, password, zone or business record is seeded. Provision the initial Admin through a separately approved secure process.

## Revised identity contract

| Object                                  | Contract                                                                                                                           |
| --------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------- |
| `system_users.password_set_at`          | Nullable `TIMESTAMPTZ`; null means password setup remains pending.                                                                 |
| `system_users.email_verified_at`        | Nullable `TIMESTAMPTZ`; legacy timestamps are interpreted as UTC. Confirm that historical convention before upgrading legacy data. |
| `system_users.account_status`           | Defaults to `active`; existing active/deactivated constraint remains.                                                              |
| `company_staff`                         | Obsolete `status` removed; `onboarding_status` is pending/completed and defaults to pending.                                       |
| `company_staff.onboarding_completed_at` | Null for pending and non-null for completed, enforced by a check constraint.                                                       |
| `delivery_staff.zone_id`                | Required UUID; indexed foreign key to zones with `ON DELETE RESTRICT`.                                                             |
| Employee codes                          | Independent BIGINT sequences for MGR, SP, OW and DS; existing identifiers remain unchanged.                                        |

Existing UUID identities, role constraints, case-insensitive email uniqueness, NIC and employee-code uniqueness, subtype keys and relational foreign keys are retained. The migration is forward-only. A rollback cannot reconstruct obsolete staff status or historical password-establishment facts; use a verified backup and a reviewed recovery procedure instead.

## Existing SQL-first databases and backfills

Do not run these commands against the preserved development/demo databases or another developer's database. Rehearse with a disposable database first, then obtain authorization for the chosen shared target. Back up that target and stop writers before an upgrade. The migration takes the account lifecycle advisory lock and exclusive locks on the three identity tables; allow a maintenance window.

A database already containing the complete historical overlay can adopt the migration without a backfill file:

```powershell
php artisan iomdms:database --database=iomdms_tempmain_dev --upgrade --no-interaction
```

A populated legacy schema requires an explicit reviewed JSON plan. Do not guess Driver zones, treat every existing hash as established onboarding, or equate old staff status with account verification.

```powershell
php artisan iomdms:database --database=iomdms_tempmain_dev --upgrade --backfill=C:/local-review/identity-backfill.json --no-interaction
```

The plan must map every existing record exactly once for each legacy section requiring conversion. Use actual existing UUIDs; the following identifiers are synthetic examples. Do not include passwords, hashes, tokens, credentials or recovery codes in the file. Keep environment-specific plans outside the repository.

```json
{
    "acknowledge_legacy_staff_status_removal": true,
    "users": {
        "00000000-0000-4000-8000-000000000073": {
            "password_set_at": "2026-12-19T00:00:00Z",
            "account_status": "active"
        }
    },
    "staff": {
        "00000000-0000-4000-8000-000000000073": {
            "onboarding_status": "completed",
            "onboarding_completed_at": "2026-12-19T00:00:00Z"
        }
    },
    "drivers": {
        "00000000-0000-4000-8000-000000000073": {
            "zone_id": "00000000-0000-4000-8000-000000000074"
        }
    }
}
```

Use `password_set_at: null` for an unestablished password, and pending/null for incomplete onboarding. Completed onboarding requires existing verified email and an explicitly established password. The upgrade may retain account status or deactivate an account; it cannot reactivate one. Inactive legacy staff must remain deactivated under the new account-state contract. Migration deactivations rotate remember tokens, remove outstanding password-reset tokens and produce the existing non-secret lifecycle audit event, preserving the revocation fingerprint history. All other passwords, identities and existing employee codes remain unchanged.

Driver zones must exist. The upgrade validates mappings before identity DDL and applies the identity changes transactionally. Missing/extra mappings, unsupported fields, invalid timestamps, inconsistent onboarding or missing zones fail closed. Sequences advance past the largest existing numeric code for their prefix and never move backward; sequence allocation during later application transactions may legitimately leave gaps. The database role needs sequence usage and the SELECT privilege used for code previews.

The schema and account-state migration does not certify user profile completeness. Photos remain private application files; Worker coordinates remain separately validated profile data. Legacy image paths outside the supported per-user storage pattern will require a new upload.

## Shared module integration

All teammates must stop querying or inserting `company_staff.status`. Use `system_users.account_status` for account activation, `company_staff.onboarding_status` for operational registration completion, and the shared readiness rules for sensitive operations. Full verification additionally requires email, established password and a stored photo, plus Worker coordinates. These are distinct states.

Driver creation now requires a zone and creates one owned unavailable vehicle. Driver-zone/route-zone consistency must remain enforced. Supervisor zones continue to come from active, effective-dated assignments; creating a Supervisor does not assign a zone. Preserve the imported manufacturing migrations and the existing NET sequence.

Avishka's pinned route execution, production monitoring, weekly stock and workforce queries need adaptation to the removed staff column. Abishek's current zone/assignment modules need independent reconciliation against this contract. No teammate business module is rewritten here.

## Verification and tooling boundaries

Pest validates the actual `iomdms_test` connection before resetting its schema. Its refresh uses the same ordered migrations and does not execute `testing_identity_v1.sql`. The native migration is tested for guarded initialization, explicit legacy mappings, data preservation and overlay adoption.

`testing_identity_v1.sql`, `reset-testing-identity.php` and the original baseline report remain historical local testing artifacts. Never run the reset helper as an upgrade. `demo.ps1 init` is retired; existing demo start/verify/stop/backup actions remain available and do not initialize the shared schema.

Production shared-session storage is still deferred to SCRUM-82. The excluded starter `sessions` table uses a numeric user reference and must not be assumed compatible with UUID identities. Do not install it as a substitute for the approved Redis verification plan.

## Historical baseline verification

Avishka's original SQL-first rehearsal created 34 domain tables. The synchronized confirmed snapshot includes StockItem discrepancies and creates 35. The December 14 testing-overlay report records the earlier seven-migration local state; the ordered initialization now produces a ten-entry ledger on new integration databases.

## Manufacturing feature migration references

The following feature-specific requirements remain applicable alongside the shared ten-migration initialization above.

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

| Proposed shared model                                                          | Confirmed relationship and ownership                                                                                                                                                                                                                                                                                                                                                |
| ------------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `App\Models\User`                                                              | Existing identity model for `iomdms.system_users` with UUID `user_id`. A verified `supervisor` account also requires a Supervisor profile.                                                                                                                                                                                                                                          |
| `App\Models\CompanyStaff`, `App\Models\Supervisor`, `App\Models\OutsideWorker` | Proposed names to coordinate with M02. Profiles share the user UUID through `company_staff.user_id`. `outside_workers.zone_id` references the worker's current zone. A worker eligible for creation has role `outside_worker`, account status `active`, and staff status `active`.                                                                                                  |
| `App\Models\Zone`, `App\Models\SupervisorZoneAssignment`                       | Proposed M02 names. Zones use UUID `zone_id`. The `delivery_day` is independent of production weeks. Assignments use UUID `assignment_id` and connect Manager UUID, Supervisor UUID, and zone UUID. The immutable bootstrap includes legacy `scheduled`; migration 9 restricts current statuses to `active`, `ended`, and `cancelled` with mandatory end dates and linked renewals. |
| `App\Models\Stock`                                                             | M03 model for `iomdms.stocks` with UUID `stock_id`. The `outside_worker_id` references `outside_workers.user_id`. Each new header starts `planned` with a positive integer quantity. A worker can have one non-cancelled Stock per production week.                                                                                                                                 |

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
