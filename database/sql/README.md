# IOMDMS PostgreSQL initialization and identity upgrades

## Verified shared schema - 26 migrations

On **31 December 2026**, the existing shared Neon `iomdms_shared` database was upgraded from its verified 24-migration baseline to **26 migrations**, using TLS `verify-full`. Only the following forward-only migrations were pending and applied:

- `2026_12_30_000000_add_review_tracking_to_availability_requests.php`
- `2026_12_30_000001_allow_cancelled_capacity_requests.php`

Migration 25 adds only `requested_at TIMESTAMPTZ NOT NULL DEFAULT now()`, nullable `reviewed_by UUID` with a Supervisor FK (`ON DELETE RESTRICT`), and nullable `reviewed_at TIMESTAMPTZ`. It does not add `review_note`. Existing percentages and statuses are preserved. For historical rows, the required submission timestamp defaults to migration time; it must never be presented as a recovered original submission time. Historical reviewer IDs and review times remain null. Neon had zero capacity requests at this upgrade.

Migration 26 adds `cancelled` to the existing status check without changing columns or historical rows. The active-request unique index remains limited to `pending` and `approved`. Cancelled requests remain in history, do not affect capacity and permit reapplication for the same week. Workers cannot cancel Approved requests.

`IOMDMS_confirmed_schema.sql` was regenerated from the actual post-upgrade Neon structure using read-only `pg_dump --schema-only --schema=iomdms --no-owner --no-privileges --no-tablespaces`. Its header includes the full migration manifest and verified catalog inventory. The only export normalization is a reference header, the verified existing `public.btree_gist` extension prerequisite, and removal of ephemeral psql restrict markers. It contains no business rows, secrets, ledger rows or runtime sequence positions. The tracking/cancellation changes are now synchronized to Neon; they are no longer local-only deltas. Monday-only deliveries and percentage-based capacity requests are preserved; the cancelled stock-name feature is absent.

**Preservation verification:** a private custom-format backup of the `iomdms` and `public` schemas/data was checked by SHA-256, archive listing and complete offline SQL decode before the upgrade. No recovery database was created or restored. Both migrations and their ledger inserts ran within one controlled preservation transaction. All original domain rows (all 36 tables projected onto their original columns), domain sequence states and existing migration rows were checked before/after, including a fresh read-only post-commit check. No local demo records were imported into Neon. Backups and private verification manifests stay outside Git.

Never execute the final schema snapshot against a populated database. Fresh installs use immutable `IOMDMS_bootstrap_schema_v1.sql` plus versioned migrations; upgrades use only reviewed pending migrations after verifying identity and backup.

## Capacity Requests behavior and verification

Worker submissions record real submission time. Pending requests have null review metadata. Supervisor approval/rejection records the authenticated reviewer and real review timestamp together with each audit event. Cancellation preserves the original submission/review fields and appends its own Worker audit event. Clients cannot supply tracking identities or timestamps.

Review/cancellation uses the existing advisory transaction lock and Worker/request row locks. Selected Supervisor reviews are atomic: one stale, unauthorized or non-upcoming request rolls back the entire selection and its audits. Supervisor history is limited server-side to the current authorized zone, with All/Previous/Current/Upcoming week filters and counts calculated before pagination. Unassigned or conflicting Supervisors fail closed. Only approved percentages affect `floor(normal_weekly_capacity * approved_capacity_percent / 100)`; permanent qualifications and existing stocks are not rewritten.

Focused verification passed: **54 backend tests / 65 assertions**, six frontend tests, and **229 guarded local rollback checks** covering scope, filters/counts, reviewer tracking, cancellation/reapplication, both serialized decision orders, two-connection lock exclusion, atomic bulk decisions and preservation fingerprints. Synthetic intercepted browser checks cover desktop/tablet Supervisor cards, percentage rings, selection/confirmation payloads and duplicate-click protection; the existing Supervisor phone-screen restriction remains. TypeScript, PHPStan, Pint, formatting, lint, production build and Git whitespace checks passed. This does not claim full regression, simultaneous competing HTTP coverage or new developer manual acceptance.

The opt-in `tests/Support/verify-local-capacity-cancellation.php` harness permits only exact verified local `127.0.0.1:5432/iomdms`, rolls back all temporary fixtures and checks unchanged original domain fingerprints. Never use it against Neon.

## Non-destructive local identity compatibility

`UpgradeLegacyLocalIomdms` is a separate guarded compatibility path for the legacy accounts/catalog-only local installation. It requires a validated archive/fingerprint manifest, table locks and reviewed UUID/email/role preservation or an explicitly approved demo-replacement plan. Direct migrations still fail closed. It does not use the rebuild exception. See the [preservation and selective replacement contract](../../docs/integration/non-destructive-local-identity-upgrade.md).

The prior 24-migration Neon/local comparison on 30 December is the historical baseline. The schema-only reference has since been regenerated from the verified 26-migration shared database, without copying any shared business data into the repository.

## Destructive local rebuild (explicit approval required)

`--rebuild-local` is disabled by default and is independent of normal initialization
or upgrade mode. It permits only a console process in the `local` environment,
uncached configuration, and the configured **and live** PostgreSQL identity
`127.0.0.1:5432/iomdms`, with `search_path=public`. It does not create a database.
Neon, other databases, redirected connections, concurrent clients and external
schema dependencies are rejected. Ordinary migrations still cannot upgrade the
protected `iomdms` database.

After explicit approval to discard this local application's records, supply its
verified custom-format `pg_dump` backup and matching `.json` inventory/checksum
manifest. The manifest must describe the existing 35-domain-table baseline and
both public Laravel tables; all current row fingerprints must still match it.
`pg_restore` must be available on PATH. The backup stays outside the database.

```powershell
php artisan iomdms:database --database=iomdms --rebuild-local --backup=storage/app/private/local-iomdms-before-tempmain-20261226-092919-bd4aeb.dump --no-interaction
```

This deletes only `iomdms` and the explicitly approved `public.migrations` and
`public.password_reset_tokens`, then executes the historical bootstrap and the
full versioned migration manifest. Migration 9 installs `public.btree_gist` if
needed. It is **destructive local development tooling**, not a production upgrade
or a general `migrate:fresh` substitute. The backup is checked before deletion;
reset and all migrations share one PostgreSQL transaction. Failure rolls back
the old schema and records. Rebuild approval is bound to that exact connection
and active transaction and is cleared on completion or failure. No users, password
timestamps or business fixtures are seeded. Initial Admin provisioning still
requires a separately approved secure process.

## Independent Company-return receipt

The forward-only `2026_12_26_000001_protect_receiver_verified_company_returns.php` extends immutable receiver and missing-discrepancy provenance protections to new protocol-3 Driver-to-Company returns, preserving legacy handovers and protocol-2 Worker collections. It adds no tables or columns. See [Company-return migration and acceptance](../../docs/testing/company-return-workflow.md) for the exact targeted command, backup/connection checks and strict custody closure policy. It must not be applied to the browser demo or shared databases without separate target-specific authorization.

## Worker-origin collection safeguard

The targeted forward migration `2026_12_26_000000_protect_receiver_verified_worker_collections.php` adds protocol-2 receiver and immutable-history protections for Worker-to-Driver collections, preserving legacy protocol-0/1 records. It adds no tables or columns. Collection-driven unfinished manufacturing finalization requires verified receipt evidence. See [collection integration and local acceptance](../../docs/testing/previous-stock-collection-notes.md) for target verification, the exact targeted command and manual checks. Do not apply it automatically to protected environments or treat the historical schema snapshot as an upgrade script.

## Versioned architecture

`IOMDMS_bootstrap_schema_v1.sql` preserves the historical SQL-first domain bootstrap (35 domain tables) byte-for-byte. Fresh initialization imports **only this versioned bootstrap**, then runs the migration manifest.

`IOMDMS_confirmed_schema.sql` is the readable full-schema reference, and `IOMDMS_current_schema.sql` is a PostgreSQL schema-only export. Both describe the current structure after migration 24 and contain no application data or migration ledger rows. They are references, not substitutes for the complete migration manifest.

**Do not import either final snapshot before the existing migrations.** Doing so applies structural changes twice. Do not import these references into existing databases. Use the initializer for a fresh installation and versioned migrations for upgrades; the final snapshots are not a replacement for migration-ledger initialization.

The twenty-four migration paths in `App\Actions\IomdmsDatabase::migrations()` are the authoritative initialization order:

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
11. `2026_12_20_080000_add_status_to_worker_qualifications_table`.
12. `2026_12_20_090000_add_planned_net_type_to_stocks_table`.
13. `2026_12_20_105451_enforce_stock_assignment_lifecycle`.
14. `2026_12_21_064745_replace_rejected_route_status_with_cancelled`.
15. `2026_12_21_091306_simplify_route_optimization_status`.
16. `2026_12_23_034059_add_receiver_verification_to_stock_handovers`.
17. `2026_12_25_000000_extend_net_manufacturing_workflow`.
18. `2026_12_25_000001_extend_net_discrepancy_provenance`.
19. `2026_12_25_000002_create_stock_item_sections`.
20. `2026_12_25_000003_enforce_sequential_net_stages`.
21. `2026_12_26_000000_protect_receiver_verified_worker_collections`.
22. `2026_12_26_000001_protect_receiver_verified_company_returns`.
23. `2026_12_28_142728_remove_zone_delivery_day_for_monday_deliveries`.
24. `2026_12_28_153203_convert_availability_requests_to_capacity_percentages`.

Migrations 17–18 extend the 16-migration baseline with seven NET manufacturing states, Driver/Worker discrepancy reporters, exact originating handover-item linkage, structured Supervisor inspection outcomes and immutable discrepancy history. Apply both in order before deploying the updated receipt service. Existing data is preserved; historical shortages are not reconciled automatically. Original bootstrap and existing reference exports remain unchanged in this increment; ordered migrations are authoritative for the extension.

See [NET manufacturing foundation](../../docs/testing/net-manufacturing-foundation.md) for status rules, targeted commands and the read-only-by-default, isolated demo reconciliation tool. No migration or reconciliation was executed on shared Neon or preserved manual databases. The isolated journey demo later received migrations 17–19 after separate approval; reconciliation was not part of that upgrade.

Migration 19 adds `iomdms.stock_item_sections`: one row per NET, five stored percentages, revision/submission protection and deferred aggregate-consistency constraints. Migration 20 restricts those values to consecutive binary stages. The resulting schema has 36 domain tables. No invented section values are backfilled for existing progress. See [Worker My NETs implementation and testing](../../docs/testing/worker-my-nets-test-report.md) for legacy handling and deployment requirements. Apply outstanding migrations 17–20 in order, only after approval for the verified target. No missing-NET reconciliation is included in migration execution.

The revised manufacturing requirement supersedes independent section editing. Migration 20 adds a validated binary/prefix CHECK: each stage is 0 or 100, ordered Top → Left side → Back → Right side → Bottom, with no gaps. Existing aggregate guards then enforce exact 20% increments. It stops without converting records if fractional or non-sequential section rows exist. Review those records explicitly rather than discarding history. Historical aggregate-only progress remains unchanged and is never reconstructed into invented stages. Migration 20 was tested only on local `iomdms_test`; it has not been applied to the browser demo. The demo now has migrations 17–19 and its private manufacturing flag enabled following separate approval. After backup, exact target verification and approval, apply only outstanding migration 20:

```powershell
php artisan --env=journey-demo.local migrate --database=pgsql --path=database/migrations/2026_12_25_000003_enforce_sequential_net_stages.php
```

## Receiver-verified issuance (migration 16)

The initializer resolves `DATABASE_URL` (or `DB_URL` when it is absent/empty)
before selecting a connection. A URL's database must match the explicit
`--database` target. For a private Neon environment, select `--env=neon.local`
with uncached configuration; incomplete settings fail before connecting and
cannot inherit localhost defaults. Neon initialization enforces `verify-full`
TLS and retains the configured CA and schema search path. Environment files and
credentials remain local; the initializer never overwrites `.env`.

For focused tests against an already-upgraded local `127.0.0.1:5432/iomdms_test`,
set `IOMDMS_TEST_EXISTING_SCHEMA=true` in the test process. This opt-in mode
validates the live connection and complete migration ledger before using test
transactions. It never automatically migrates, drops or rebuilds the schema;
missing migrations stop execution. Independent-process concurrency tests use
committed synthetic fixtures and guarded cleanup exclusively in `iomdms_test`.

New company-to-Driver and Driver-to-Worker handovers start as `pending` offers.
They do not transfer custody. The authenticated recipient independently records
the received NET IDs; unchecked offered NETs are recorded as missing and stay
with the sender. Finalized Company shortages cannot be re-offered in the current delivery workflow. Migration 18 requires a meaningful explanation and atomically creates OPEN, uniquely linked missing-item reports. One pending offer per NET is protected by a partial unique index.
Stock delivery counts come from verified item custody, independently of stock
manufacturing status and progress. A stock is delivered only after every NET has
been confirmed by its Worker.

The existing handover tables retain sender, receiver and offer timestamps, plus
receiver confirmation identity/time and individual receipt results. Existing
history remains protocol 0; new issuance uses protocol 1. Database guards reject
old sender-only issuance writes and edits/deletes of finalized protocol-1 history.
Returns and completed manufacturing/payments are not introduced by this change.

**Shared-database cutover requires all applications to update together.** Pause
team writes, verify a full backup, deploy the new sender/receiver code and apply
the migration before reopening writes. An old application's issuance requests
fail closed rather than transferring custody without recipient verification.
The Driver verifies incoming offers from Home or Handovers; the Worker verifies
incoming offers from Home. An approved route can start on its scheduled day after
pending Driver receipts are resolved. Pending Worker receipts must be finalized
before departure from that stop. These controls require no location tracking.

Both schema references now describe all 16 migrations: 35 domain tables, two
public framework tables, five domain sequences and the framework ledger sequence.
They include the receiver history guard functions/triggers. The migration ledger
is initialized by the supported command, not by importing either reference.
Earlier dated migration descriptions below document historical checkpoints.

Migration 8 introduces the shared revised identity contract; migration 9 adds the approved Supervisor assignment lifecycle; migration 10 restores scheduled status for linked renewals. Migration 14 replaces rejected routes with cancelled routes, safely cancels their scheduled assignments, and refuses automatic conversion if protected operational history exists. Route statuses are proposed/approved/cancelled; journey statuses remain scheduled/in_progress/completed/cancelled. Approved and cancelled routes are immutable to Supervisors. Cancellation reasons are retained in transactional audit history. Migration 15 sets optimization status to optimized/not_optimized (non-null, default not_optimized). Legacy pending/succeeded/failed/NULL flags do not prove final stop-order equality, so existing routes become not_optimized. New routes compare complete ordered Worker IDs against a server-retained recommendation for the same Worker coordinates and warehouse origin; missing/expired comparison evidence is conservatively not_optimized. Recommendations and road-preview evidence expire after 30 minutes; saving makes no optimization API call. Neither the historical testing overlay nor the destructive reset helper participates in this path. The default starter user/cache/job migrations are deliberately excluded. An initialized database has 35 domain tables, sixteen migration entries and the public password-reset table; it does not automatically create session/cache/job tables.

## Delivery-week Stock Assignment

Supervisor Route Assignment creates a proposed route, its ordered Worker stops
and a scheduled Driver/owned-vehicle assignment in one transaction. Existing route
approval requirements for Driver execution remain intact. Only verified zone
Workers with GPS and fully NET-assigned stock for the next delivery week qualify.
Driver leave, vehicle availability and conflicting schedules are checked again
under the established advisory and record locks. The map is a straight-line order
preview, never road distance or payable kilometres. No payment calculation occurs.
`driver_agreements` and the already-nullable assignment foreign key remain as
legacy historical structures; the new workflow neither selects nor writes an
individual agreement. No DDL change or new migration is needed for this workflow.

Migration 12 adds a nullable `stocks.net_type_id` with a restrictive Net Type
foreign key and index. Existing stock records remain unchanged and may retain a
null Net Type as legacy history. Migration 13 enforces one non-cancelled stock per Worker/week for **all** headers,
including typed plans. It refuses duplicate existing headers without altering them;
resolve any such conflict explicitly before upgrading. The Worker dropdown omits
occupied upcoming weeks, while editing may retain the current plan's Worker.
The Worker lock and PostgreSQL unique index protect concurrent requests.
No legacy Net Type is guessed or backfilled, and no NET/employee sequence is reset.

Stock Assignment computes the next zone delivery date strictly after today.
The current viewing week begins on the most recent delivery day, including today;
the upcoming viewing week is the following seven-day period. That date starts a seven-day period with an exclusive end.
Planning accepts only that server-calculated upcoming period; assignment accepts
the already-planned current or upcoming period, never an expired or arbitrary
future period. The Supervisor assignment must cover the whole period.

One typed stock has one Worker, one qualified active Net Type and one delivery
week. Drafts reserve quantity; overlapping assigned legacy items and approved
availability restrictions also count. Cancelled empty drafts release their
reservation. Ambiguous overlapping legacy drafts require review rather than an
invented Net Type. Each stock retains the established 1,000-item generation limit.

Assign Nets reuses the PostgreSQL NET sequence and transactional allocation
writer, snapshots the current price, and creates exactly the planned quantity.
The parent changes atomically from `planned` to `nets_assigned` after all NETs
are inserted, then follows existing production progress to `in_progress` and
`completed`. Cancellation is allowed only for an empty `planned` stock. Assigned
NETs open in a scoped list popup; typed legacy batch/NET URLs return to Stock
Assignment. The presence of items also fixes the stock against editing/cancellation,
including through legacy batch endpoints. Sequence gaps on rollback remain valid;
no partial item set or assignment audit is committed. Existing custody, progress,
verification and earnings continue to reference the original stock/item UUIDs.
The Worker reader retains historical headers and non-Monday delivery weeks, and
calendar production summaries include stock start dates within their calendar week.

The current schema reference is a schema-only export after migration 24. Apply
forward-only migrations through the approved upgrade command after a verified
backup; do not use destructive reset helpers on an existing manual database.

## Worker qualification lifecycle

Migration 11 adds a required `status` to `iomdms.worker_qualifications`, defaulting
to `qualified`, with a database check allowing only `qualified` or `disqualified`.
Existing UUIDs, Net Type/Worker relationships and weekly capacities are preserved.
The migration is forward-only because dropping this status would erase lifecycle
information. No additional tables or employee/NET sequence changes are required.

Future allocation and alternative-Worker selection require both a qualified
qualification and an active Net Type. Disqualification retains the record and its
capacity; existing StockItems and completed production are not rewritten. The
Supervisor editor saves the complete qualification set transactionally, validates
current status/capacity versions, and records non-secret audits. Capacity cannot
be reduced below an existing weekly allocation.

For an authorized existing target, back up and verify its actual connection, then
use the documented `iomdms:database --database=<target> --upgrade` process. The
local demo additionally requires `--authorize-demo-upgrade`; never run reset
helpers as an upgrade or target the preserved `iomdms`. The migration manifest
also initializes guarded automated tests through that same ordered manifest.

`IOMDMS_current_schema.sql` is regenerated schema-only from the authorized local
database after migration 24 on 28 December 2026. It contains no table data and
remains a reference, not an alternative bootstrap. The historical versioned
bootstrap remains unchanged; the readable confirmed reference matches this final schema.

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
all eight existing migrations. It does not edit the historical versioned bootstrap.
Fresh installations import the historical versioned bootstrap and apply the thirteen ordered migrations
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
`iomdms_vismal_demo` structure after all thirteen ordered migrations. The earlier
ten-migration reference came from the accepted Avishka integration; this update
reflects the new qualification lifecycle contract. It includes the whole
domain structure, identity changes, extensions, public migration-ledger table,
sequences, indexes and constraints. It contains no rows, credentials, password
hashes, migration ledger entries or live sequence values. A schema-only dump is
not a data/sequence backup and is not a replacement for ordered initialization.

The file did not exist before this feature. It is generated from the actual
PostgreSQL catalog, not maintained as handwritten DDL. Generate it only when no
test runner is performing schema changes, after verifying `current_database()`
is exactly the explicitly approved target and its migration ledger is complete:

```powershell
pg_dump --host=127.0.0.1 --port=5432 --username=<configured-role> --dbname=<explicitly-authorized-target> --schema-only --no-owner --no-privileges --no-tablespaces --no-security-labels --restrict-key=IOMDMSCurrentSchema --file=database/sql/IOMDMS_current_schema.sql
```

Supply the configured test role and credentials securely; never commit a
password environment file. The fixed psql restrict key makes structural
comparison reproducible and is not an authentication secret. Verification uses
a second schema-only dump and compares it byte-for-byte after normalizing the reference-only header and
terminal empty lines to one final LF newline, then checks the live
required columns, validated constraints, indexes and migration ledger. Keep
`IOMDMS_bootstrap_schema_v1.sql` immutable. Both final schema references describe the same structure; neither initializes the migration ledger.

## Fresh installation

Install dependencies from the lockfiles, prepare a new environment file and application key, and configure the separate PostgreSQL connection fields as described in the [root guide](../../README.md). The explicit target replaces the database name and disables a connection URL for this command; the host, port and credentials come from the configured `pgsql` connection.

```powershell
createdb --host=127.0.0.1 --port=5432 --username=postgres iomdms_tempmain_dev
php artisan iomdms:database --database=iomdms_tempmain_dev --no-interaction
```

Use an authorized PostgreSQL role and enter credentials securely when prompted. The command prints the actual connected database name, verifies that it matches the requested target, refuses preserved database names and refuses existing application tables or sequences. It imports the SQL transaction and then invokes Laravel's migrator with the explicit ordered paths. An unexpected migration failure is reported; it never resets the target. Once SQL import has succeeded, resume with explicit `--upgrade` after resolving the reported issue.

Running fresh initialization a second time fails safely. Running upgrade again after completion reports that nothing needs migrating. No default user, password, zone or business record is seeded. Provision the initial Admin through a separately approved secure process.

## Explicitly authorized local demo upgrade

Fresh initialization of `iomdms_vismal_demo` remains forbidden. After explicit
developer authorization, stop its writers, verify a full backup and review the
existing schema, records and any required backfill mappings. In the local
environment, use:

```powershell
php artisan iomdms:database --database=iomdms_vismal_demo --upgrade --authorize-demo-upgrade --no-interaction
```

This exception requires the actual PostgreSQL database to match the target on
`127.0.0.1:5432`. It applies only to upgrades of this demo and is scoped to the
command process; normal migration execution still refuses the demo. It never
permits initialization, resets, another protected database or production use.
The original `iomdms` and guarded `iomdms_test` remain forbidden command targets.
Do not supply invented backfill values or bypass legacy-assignment conflicts.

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

Avishka's original SQL-first rehearsal created 34 domain tables. The versioned bootstrap includes StockItem discrepancies and creates 35. The December 14 testing-overlay report records the earlier seven-migration local state; the ordered initialization now produces a thirteen-entry ledger on new integration databases.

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

For a fresh installation, use `iomdms:database` as documented above. It imports the historical bootstrap and records the ordered migration chain. Never import the final confirmed snapshot before this chain. Automated tests cover fresh and existing schemas in `iomdms_test`.

## SCRUM-29 workforce integration contract

Weekly Stock lets Supervisors list Stock headers and create, edit or cancel Planned batches. Its manufacturing query layer reads the confirmed workforce tables so Avishka can test independently. During final integration, test registration, zone reassignment and worker relocation with Abishek's M02 implementation. Verify both overlapping assignments deny access and valid non-overlapping handovers work. Exercise StockItem creation alongside batch edits and cancellation and verify qualification, capacity and applied-price behavior across the integrated workflows.

| Proposed shared model                                                          | Confirmed relationship and ownership                                                                                                                                                                                                                                                                                                                                                                                                                                                 |
| ------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `App\Models\User`                                                              | Existing identity model for `iomdms.system_users` with UUID `user_id`. A verified `supervisor` account also requires a Supervisor profile.                                                                                                                                                                                                                                                                                                                                           |
| `App\Models\CompanyStaff`, `App\Models\Supervisor`, `App\Models\OutsideWorker` | Proposed names to coordinate with M02. Profiles share the user UUID through `company_staff.user_id`. `outside_workers.zone_id` references the worker's current zone. A worker eligible for creation has role `outside_worker`, account status `active`, and staff status `active`.                                                                                                                                                                                                   |
| `App\Models\Zone`, `App\Models\SupervisorZoneAssignment`                       | Proposed M02 names. Zones use UUID `zone_id`. All zones deliver on Monday; stock weeks run Monday?Sunday (exclusive next-Monday end). Migration 23 removes the obsolete per-zone delivery-day column. Assignments use UUID `assignment_id` and connect Manager UUID, Supervisor UUID, and zone UUID. The immutable bootstrap includes legacy `scheduled`; migration 9 restricts current statuses to `active`, `ended`, and `cancelled` with mandatory end dates and linked renewals. |
| `App\Models\Stock`                                                             | M03 model for `iomdms.stocks` with UUID `stock_id`. The `outside_worker_id` references `outside_workers.user_id`. Each new header starts `planned` with a positive integer quantity. A worker can have one non-cancelled Stock per production week.                                                                                                                                                                                                                                  |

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

Fresh installations receive the final index through the historical bootstrap and ordered migrations, including migration 13. Use the initializer to establish the complete ledger. For an existing database, confirm the configured target and obtain approval before running this command. Apply any outstanding SCRUM-28 migrations separately using the order above.

```cmd
php artisan migrate --path=database/migrations/2026_12_06_000000_add_unique_worker_week_index_to_stocks_table.php
```

The transactional migration locks `iomdms.stocks` against writes while checking non-cancelled worker/week groups and creating or verifying the index. If duplicates exist, it reports the worker UUID, week and count, then stops. Review the affected records with the team before rerunning. The migration preserves records and foreign keys.

## SCRUM-30 numbered StockItems

`iomdms.stock_item_net_no_seq` is a standalone PostgreSQL `BIGINT` sequence with a minimum of 1, increment of 1, `NO CYCLE`, and `CACHE 1`. The server issues `NET-` numbers globally with a minimum of six digits. `NET-999999` advances to `NET-1000000` when there is no intervening issuance. The sequence never resets by worker, zone, week or year. The existing `stock_items.unique_net_no` constraint remains the final authority. Preserve existing serials exactly and keep issued numbers permanent.

Fresh installations receive the sequence through the historical bootstrap and ordered migration chain. After obtaining the approved schema changes, each developer should verify the database target and migration ledger, apply outstanding targeted migrations in the documented order, then run this targeted migration only after approval for that database.

```cmd
php artisan migrate --path=database/migrations/2026_12_06_000001_create_stock_item_net_no_sequence.php
```

The migration holds a `SHARE ROW EXCLUSIVE` lock on StockItems while inspecting the identifier namespace. It reserves the suffix of any case-insensitive `NET-` identifier consisting entirely of digits, regardless of padding, and starts a new sequence above the highest such suffix. Other identifiers remain untouched. Numeric values that exhaust the available BIGINT range stop migration. A sequence that already exists must match the required definition and have a next value above the stored numeric suffixes. An incompatible or exhausted sequence stops migration for review. The migration never rewinds it. Retain the sequence state when restoring data, including numbers issued and lost to rollbacks. A live catalog check can compare with retained records but cannot reconstruct issuance history after an external reset or a data-only restore. PostgreSQL does not roll back `nextval`, so failed operations can leave gaps. The migration is forward-only to preserve number history.

The internal writer generates one complete allocation for an existing Planned Stock with zero items. Line quantities must be positive integers, each Net Type may appear only once, and the total must equal the planned quantity. The parent remains Planned. New items capture the exact current rate from the locked Active Net Type and begin Planned at zero progress without verification, handover or earnings data. A generated-number collision aborts the item transaction without rewinding the sequence. Price changes preserve prior snapshots.

## SCRUM-31 allocation contract

The Phase 2 generator always validates qualification, per-type capacity and approved weekly availability inside its write transaction. It locks the worker before reading those inputs. Creation, editing and generation share an application limit of 1,000 items. The SQL column and constraints are unchanged. Supervisor StockItem details remain read-only. Production allocation and alternative-worker routes require a later integration decision.

D3's qualification, capacity and availability writers must share the worker serialization protocol and protect existing commitments. See the [SCRUM-31 workforce allocation contract](../../docs/integration/scrum-31-workforce-allocation-contract.md) for the lock order, shared rules and integration responsibilities. Physical printing, correction and production rollout remain separate decisions. The proposal targets 95% of routine submissions of up to 40 items within five seconds.

## SCRUM-34 StockItem discrepancies

The historical seven-migration bootstrap contains 35 domain tables, including `iomdms.stock_item_discrepancies` and its indexes for item history and open issues. The table protects its StockItem, reporter and resolver references with restrictive foreign keys. Category, nonblank description, resolution completeness and chronology are enforced in PostgreSQL. The final decision and its evidence stay independent of manufacturing progress and finance.

After verifying the database target and obtaining approval, upgrade an existing database by applying this targeted migration after its earlier targeted migrations. A fresh install uses the initializer and historical bootstrap first, then the complete migration manifest. Reapplying the path preserves discrepancy history. The migration is forward-only.

```cmd
php artisan migrate --path=database/migrations/2026_12_07_000000_create_stock_item_discrepancies_table.php
```

SCRUM-35 dashboard reads require this table. Before the update, authorized office users see an unavailable dashboard state. SCRUM-34 writes also require `MANUFACTURING_VERIFICATION_ENABLED=true` and a `local` or `testing` environment. Manager monitoring remains read-only. Production continues to block the SCRUM-34 writes when the flag is enabled.

## Retained historical eight-migration reference notes

The following local notes describe the 19 December eight-migration snapshot, not the current thirteen-migration shared schema. The original local SQL snapshot is preserved in the verified pre-merge backup; the current reference file follows TempMain. These historical counts and regeneration provenance do not supersede the shared migration manifest above.

Three separate artifacts have different purposes:

| Artifact                         | Purpose                                                                                             | Execution rule                                                                                               |
| -------------------------------- | --------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------ |
| `IOMDMS_confirmed_schema.sql`    | Readable final schema snapshot with inline table constraints.                                       | Read/review only; never import before the existing migrations or into a populated database.                  |
| `IOMDMS_bootstrap_schema_v1.sql` | Original versioned SQL-first domain bootstrap, preserved unchanged.                                 | Imported only by the documented fresh initialization process into an empty authorized database.              |
| Eight Laravel migrations         | Authoritative versioned changes, including the revised identity contract and safe legacy backfills. | Applied in the explicit manifest order by `php artisan iomdms:database`; do not rewrite existing migrations. |
| `IOMDMS_current_schema.sql`      | Schema-only reference of the resulting fresh database, including public support structures.         | Read/review only; not an alternative bootstrap, upgrade path, seed or rollback mechanism.                    |

The reference was generated on **19 December 2026** from TempMain commit `4821b5a5371a3126a34a560058cb053a8ea8e374`, using PostgreSQL and pg_dump **18.3**. A newly created and owner-verified disposable database, `iomdms_schema_ref_20261219_7660658`, was initialized through the documented command and all eight migrations. It contained zero domain records and eight migration ledger rows before export. The schema-only export contains no table rows, including no migration ledger rows, password hashes, reset-token values, credentials or runtime data. Column names such as password_hash/token are schema definitions, not secret values.

| Namespace | Tables | Sequences | Constraints | Indexes |
| --------- | -----: | --------: | ----------: | ------: |
| `iomdms`  |     35 |         5 |         344 |      92 |
| `public`  |      2 |         1 |           7 |       2 |
| Total     |     37 |         6 |         351 |      94 |

The two public tables are migrations and password_reset_tokens. The six sequences comprise four employee-code sequences, the domain NET sequence and the migrations identity sequence. PostgreSQL 18 catalogs include 171 NOT NULL constraints in the total; the remainder are 75 checks, 54 foreign keys, 37 primary keys and 14 unique constraints. Index counts include primary/unique backing indexes. Sequence definitions and ownership dependencies are exported, but runtime sequence positions are not.

The reference was produced with `pg_dump --schema-only --no-owner --no-privileges --no-tablespaces --schema=iomdms --schema=public` against that verified fresh target. Only a reference-only header was added and ephemeral psql restrict/unrestrict markers removed; schema objects were not invented or manually redesigned. Database-role ownership and ACL statements are deliberately excluded. The PostgreSQL 18 export is a reference, not a claim of direct restore compatibility with older PostgreSQL clients. After export and validation, only this owner-verified disposable database was removed, with no forced connection termination.

These are historical export notes. Current references were regenerated read-only from the explicitly authorized demo after migration 13; no snapshot was executed against that database. Verify the actual connection and complete migration ledger before export. Keep the pinned historical bootstrap and migration history unchanged; never use a final snapshot to bypass the initializer or ledger.

The accompanying [permission catalogue](../../docs/architecture/permission-catalogue.md), [role matrix](../../docs/architecture/role-permission-matrix.md) and [dynamic permissions proposal](../../docs/architecture/dynamic-permissions-design.md) distinguish existing behavior from planned authorization work. No permissions or role_permissions tables exist in the snapshot or were created by that analysis.
