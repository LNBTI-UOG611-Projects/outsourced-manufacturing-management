# Shared PostgreSQL schema synchronization

9 December 2026. D1 checkpoint on `work/vismal` from `981b8110eaa5324780e23b885491de7fb37779a3`. Source commit `26f93095a30d818dd34937954daaedb04e89356f` was fetched by SHA into a separate bare repository. SCRUM-71 remains a historical completed checkpoint.

## Pinned shared files

Each migration and the confirmed SQL matched the pinned Git blob byte-for-byte. SHA-256 values:

- `database/migrations/2026_12_04_000000_add_status_to_net_types_table.php` / `0cf5e7c5d593557c3f4a08140add0897580db44d0fffaeff5fe7dec288b4c0e6`
- `database/migrations/2026_12_04_000001_add_unique_name_index_to_net_types_table.php` / `e25d193c7236eb9d87fb008b04c06762f48943e10c94bfd94d3052b33c4f72b9`
- `database/migrations/2026_12_06_000000_add_unique_worker_week_index_to_stocks_table.php` / `d3a8300fc7beb75b0a3a7958b76a9396fbb3fa356a94c51f43ea3410e79eb813`
- `database/migrations/2026_12_06_000001_create_stock_item_net_no_sequence.php` / `deeb15e9ff6337212ad1eeaedecbed252d0dbf220292a3c2a84d1d6c448955db`
- `database/migrations/2026_12_07_000000_create_stock_item_discrepancies_table.php` / `8ddfba468ea8a7ce874ae87d876abba61866b19d2d42a7abfd18c57e2b2a5ae3`

Confirmed SQL SHA-256: `04eb2281e264be210b0a79a90bf197aba7be21243c5d8e452189d63087f15830`. The SQL diff adds net type status and its check, lower-case name uniqueness, a partial unique worker/week index excluding cancelled Stocks, the BIGINT net-number sequence and the discrepancy table with three foreign keys, validation checks and two indexes. The final newline also changed. No unrelated SQL definitions changed.

## Preflight and recovery

All three actual databases were verified on PostgreSQL at 127.0.0.1:5432. Each started with 34 domain tables and two authentication ledger entries. Development and demo each held five system users and zero other domain rows. Test domain tables were empty. The development combined fingerprint matched `f4cf1928f4ecfb5ca815e11842de5c6b21200084888909b39c07c6dc167e7a06` before upgrade. Preflight found no conflicting status column/check, target relation, duplicate name or active worker/week, numeric NET identifier or other connected session. Schema creation and relation ownership privileges passed.

Pre-upgrade PostgreSQL custom archives in the local user's temporary directory passed catalog listing and complete decoding:

| Database    | File                                        | SHA-256                                                          |
| ----------- | ------------------------------------------- | ---------------------------------------------------------------- |
| Development | iomdms-pre-sync-18f99c00ec.dump             | 2732db3eb66c03a7e93e523d29f8f86c80f17f9eb4505427942c7712903929ca |
| Demo        | iomdms_vismal_demo-pre-sync-55a5bb3d72.dump | 3248970505f0fda68886203a77951446b890087297142da5a875e6f1db2c0ad3 |

Keep archives available through review. Some migrations are forward-only. If recovery is necessary, restore the appropriate verified archive into a new database and reconcile before switching connections.

## Rehearsal and deployment

Three separately created databases exercised the old SQL plus seven migrations, fresh synchronized SQL plus seven migrations, and a populated legacy upgrade. Empty upgrade and fresh install produced identical normalized schema fingerprints. A synthetic user, staff/worker, zone, Stock, Net Type and StockItem retained their original row values. Legacy net-0000088 reserved 89 as the first unused sequence value. A pre-existing sequence with increment 2 was rejected. Case-duplicate names and duplicate active worker/week headers raised uniqueness violations. Cancelling the original header permitted replacement. Invalid discrepancy references and unresolved resolution fields were rejected. Rehearsal databases were dropped after rechecking their OIDs.

Port 8020 was free. Each real upgrade used its own transaction with exclusive NOWAIT locks on all original domain tables and both public support tables. Original fingerprints were rechecked under lock, actual database identity was checked before each targeted migration, and preservation and schema parity were checked before commit. Test initialization independently rebuilt only the guarded disposable database.

| Database           | Final tables / ledger | Original-domain projected row SHA-256, identical before and after |
| ------------------ | --------------------- | ----------------------------------------------------------------- |
| iomdms             | 35 / 7                | 19af5dda978825daa48d89b862c8a61aa78a03c5d29d57863a25ec1385192acb  |
| iomdms_vismal_demo | 35 / 7                | ae02ad6c7ae38c37da0e200af9a1b78332ae5e20189a5b84e26916f881724a1f  |
| iomdms_test        | 35 / 7                | 488db51e5084e8f45637896417595dadf54e895f7d7d0ba666e94dce610c2d24  |

Row hashes use ordered JSON values from the original tables and columns. The separate schema digest covers ordered domain column metadata, constraint definitions, indexes and sequence definitions. It changed from `ea1051beb91dd6c6a97ac00fef7a6292853e866064c95f3e9ca08a63ef3ed41a` to `2eb8d76ac1d0dabb58dd924df7d13a9df61a5150147b048f419d44d6e74ef80e` across all three databases. All discrepancy tables started empty. All three sequences read 1 with is_called=false. No real net number was consumed. The restarted demo authenticated all five existing accounts via CSRF-protected HTTP login and returned 200 on each corresponding dashboard.

## Regression and integration

Pest passed 98 tests and 490 assertions, up from 97 and 483. The added guard test simulates a configured test connection pointing at an actual development database and verifies rejection before destructive SQL. Pint, TypeScript and the production build passed. The build reported plugin timing overhead. PHPStan exceeded its default 128 MB limit and passed with zero errors on the 512 MB retry. Vite Plus formatting passed for 102 files, lint passed for 90 files, and Git whitespace validation passed.

Keep exactly one copy of each shared migration at final integration. Reconcile explicit migration paths in test and demo initializers and review later schema changes against this baseline. D1 owns accounts and journey lifecycle, D2 manufacturing, allocation and custody, and D3 workforce qualifications, locations and availability. Journey closure must consume OutstandingCustody::forAssignment transactionally and reject ambiguous or unresolved transfers. Preserve applied rates in ordinary writes and the agreed worker lock and committed-capacity checks.

Other developers must preflight their own existing data before upgrading.

## Final developer acceptance on 10 December 2026

| Check | Result | Evidence                                                                                      |
| ----- | ------ | --------------------------------------------------------------------------------------------- |
| S01   | PASS   | Developer verified the application used iomdms_vismal_demo.                                   |
| S02   | PASS   | Developer confirmed existing application functionality worked.                                |
| S03   | PASS   | Read-only inspection verified all three database identities, inventories and sequence states. |

Each database had 35 domain tables, zero StockItem discrepancies and the seven ledger entries below. Each sequence read last_value=1 and is_called=false. Verification consumed no net number. Development and demo retained five users each and matched their original-record fingerprints above. Both pre-synchronization archives remained readable and matched their recorded SHA-256 checksums.

```text
2026_11_17_135029_add_fortify_columns_to_system_users_table
2026_11_17_164143_create_password_reset_tokens_table
2026_12_04_000000_add_status_to_net_types_table
2026_12_04_000001_add_unique_name_index_to_net_types_table
2026_12_06_000000_add_unique_worker_week_index_to_stocks_table
2026_12_06_000001_create_stock_item_net_no_sequence
2026_12_07_000000_create_stock_item_discrepancies_table
```

## Changed files

The five migration files above, `database/sql/IOMDMS_confirmed_schema.sql`, `README.md`, `database/sql/README.md`, `demo.ps1`, `tests/Concerns/RefreshIomdmsDatabase.php`, `tests/Unit/DatabaseResetGuardTest.php` and this report.
