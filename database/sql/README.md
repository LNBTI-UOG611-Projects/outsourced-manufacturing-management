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

- **SCRUM-29 and SCRUM-31** must use only active net types for new allocations. At StockItem creation, copy the applicable current manufacturing rate to `stock_items.applied_unit_price`. Later catalog price updates must preserve the applied prices of existing StockItems.
- **M08** must record Net Type rate changes through the shared audit functionality when it becomes available.

### Updating each developer's database

After merging, confirm the configured PostgreSQL target is your own local database. Apply the targeted migrations in order. Laravel skips migrations already recorded in its ledger. Avishka's development database already has the status migration. Apply its index migration only after Avishka's review and approval. Developers whose databases still lack the status migration need both commands.

```cmd
php artisan migrate --path=database/migrations/2026_12_04_000000_add_status_to_net_types_table.php
php artisan migrate --path=database/migrations/2026_12_04_000001_add_unique_name_index_to_net_types_table.php
```

The status migration is forward-only because removing the column would erase lifecycle data. During the index migration, PostgreSQL briefly blocks writes to the catalog while it checks for duplicate names and builds the index. If duplicate groups exist, the migration stops and reports their normalized names and counts. Review those records with the team before rerunning. The migration preserves all records and foreign keys.

For a fresh installation, import the updated confirmed SQL and follow the targeted migration paths in the [repository setup guide](../../README.md#local-postgresql-setup). The SQL already defines both changes. The targeted migrations accept that schema and record both changes in Laravel's migration ledger. Automated tests cover fresh and existing schemas in `iomdms_test`.
