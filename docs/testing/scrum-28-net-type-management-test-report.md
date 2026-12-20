# IOMDMS SCRUM-28 — Technical Testing Report

| Document attribute                | Value                                                            |
| --------------------------------- | ---------------------------------------------------------------- |
| Project                           | IOMDMS                                                           |
| Feature                           | Net Types, Applied Piece Rates and Net Type Lifecycle Management |
| Developer                         | Avishka Sanduni (D2)                                             |
| Module                            | M03 — Manufacturing Stock Management                             |
| Jira                              | SCRUM-28 / M03-T01                                               |
| Report version                    | 1.0                                                              |
| Report date                       | 4 December 2026                                                  |
| Time zone                         | Asia/Colombo                                                     |
| Development branch                | `work/avishka`                                                   |
| Original foundation commit        | `5505e7c`                                                        |
| Current implementation            | Uncommitted                                                      |
| Final automated result            | 161 tests passed, 944 assertions                                 |
| Developer-confirmed manual result | 22 of 22 checks passed                                           |
| Readiness                         | **READY FOR COMMIT, subject to final Git review**                |

## 1. Purpose and scope

This report records the implementation and testing evidence for the Manager Net Type catalog. It follows the evidence and acceptance conventions in the [authentication and responsive UI testing report](authentication-ui-test-report.md).

- Verified Managers reach **Operations → Net Types** using the existing Manager layout and navigation. Authentication, email verification, and Manager authorization are enforced on the server.
- The catalog supports listing, pagination, case-insensitive name search, and filtering by All, Active, Inactive, and Discontinued. Search and status filters can be combined.
- Managers can create and edit a name and current unit manufacturing price. The application validates names and prices, and PostgreSQL stores prices as fixed-scale decimals.
- New records default to Active. The Edit dialog requires confirmation before saving a status change. Active types can be deactivated, inactive types can be reactivated, and either can be discontinued. Discontinued is terminal. The catalog retains historical records and exposes no permanent deletion action or route.
- Case-insensitive name validation provides form feedback. A PostgreSQL unique expression index also prevents duplicates during concurrent creates and renames.
- Catalog price and status updates preserve historical applied prices. The Manager screen uses the existing desktop and tablet layouts, with compatibility covered by the developer's UI review and tablet acceptance check.

Sources: [Manager navigation](../../resources/js/components/application/manager-navigation.ts), [Net Types page](../../resources/js/pages/manager/net-types/index.tsx), [routes](../../routes/web.php), [controller](../../app/Http/Controllers/Manufacturing/NetTypeController.php), and [request validation](../../app/Http/Requests/Manufacturing/SaveNetTypeRequest.php).

## 2. Approved database changes

All three project developers approved both changes. The confirmed SQL supports both on a fresh installation. The two targeted migrations can be applied in order on an existing database with the IOMDMS schema. On a fresh import, they accept the existing schema objects and record the migrations in Laravel's ledger.

### Net Type lifecycle status

| Attribute        | Definition                                     |
| ---------------- | ---------------------------------------------- |
| Table            | `iomdms.net_types`                             |
| Column           | `status VARCHAR(20) NOT NULL DEFAULT 'active'` |
| Check constraint | `ck_net_types_status`                          |
| Allowed values   | `active`, `inactive`, `discontinued`           |

Status supports temporarily withholding a type from future allocation or permanently discontinuing it while retaining its record. Existing rows receive the Active default during an upgrade. The migration preserves UUIDs, names, prices, and foreign keys. It is forward-only to protect lifecycle data. [Status migration](../../database/migrations/2026_12_04_000000_add_status_to_net_types_table.php)

### Case-insensitive unique name index

```sql
CREATE UNIQUE INDEX uq_net_types_name_ci ON iomdms.net_types (LOWER(type_name));
```

The index closes the race between application validation and a database write. It covers both creates and renames across all statuses. The migration holds competing catalog writes while checking for duplicate groups and creating the index. If it finds duplicates, it stops and reports the normalized names and counts for review. Existing records and references are preserved. [Unique-index migration](../../database/migrations/2026_12_04_000001_add_unique_name_index_to_net_types_table.php) · [Confirmed SQL](../../database/sql/IOMDMS_confirmed_schema.sql)

**Development rollout evidence.** Avishka confirmed that both migrations were successfully applied to her development database, `iomdms`, and that the six post-migration integrity checks in Section 5 passed. The other two developers approved both changes and have yet to apply them. This rollout status comes from the developer's confirmation.

## 3. Automated testing evidence

The coding agent ran the reported automated checks during implementation and the pre-commit audit. The regression runs used the verified PostgreSQL database `iomdms_test` exclusively. PHPUnit forces the test database configuration, and the test initializer checks the environment, driver, and database name before rebuilding the isolated schema. The development database `iomdms` was never reset or recreated. This report uses the recorded results and source review. No suite or migration was run to prepare this report. [PHPUnit configuration](../../phpunit.xml) · [Isolated database initializer](../../tests/Concerns/RefreshIomdmsDatabase.php)

| Development stage                    | Tests passed | Assertions |
| ------------------------------------ | -----------: | ---------: |
| Shared foundation baseline           |           97 |        483 |
| Initial SCRUM-28 implementation      |          129 |        722 |
| Lifecycle enhancement                |          148 |        868 |
| Pre-commit audit                     |          152 |        894 |
| Final database integrity enhancement |          161 |        944 |

**Final automated result: 161 tests passed and 944 assertions.**

| Area                          | Coverage verified in source                                                                                                                                                                                                                                             |
| ----------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Catalog functionality         | Sorted listings, exact decimal display, case-insensitive substring search, literal wildcard handling, pagination, combined search and status filters, creation with Active default, separate name and price edits, and a combined name, price, and status edit.         |
| Validation                    | Duplicate creation and rename, blank and oversized names, malformed input, zero and maximum prices, excessive precision, out-of-range prices, and the negative-price message.                                                                                           |
| Authorization                 | Guests are directed to login, unverified Managers are directed to verification, and other verified roles are denied on catalog read and write routes. Tests also cover invalid IDs and rejection of DELETE requests on the edit and status URLs.                        |
| Lifecycle and data integrity  | Allowed transitions, unknown statuses, rejected transitions from Discontinued, and preservation of the old record when a combined edit fails. Existing allocations, worker qualifications, and applied StockItem prices survive catalog price and status edits.         |
| Database schema and migration | Status column, default, and check constraint on fresh and legacy schemas. Database-level case-insensitive inserts and renames are rejected. Tests cover fresh and pre-index migrations, repeat application, and aborting on duplicate groups with their records intact. |
| Exception handling            | An index conflict introduced after request validation becomes a name-field error on creation, rename, and rename with a status change. The failed write is rolled back. An unrelated primary-key violation still propagates.                                            |
| Concurrent writes             | Two real PostgreSQL sessions attempt to insert case variants of one name. The second write waits for the first to commit, then fails with SQLSTATE `23505` for `uq_net_types_name_ci`. Only one row is saved.                                                           |
| Shared foundation regression  | The full suite includes existing authentication, session, role authorization, dashboard, navigation, and account settings tests.                                                                                                                                        |

The two-session test ran successfully on Avishka's laptop. It may be skipped on hosts without PHP's native `pgsql` extension. The other database-level duplicate tests use the ordinary configured Laravel connection. [Catalog management tests](../../tests/Feature/Manufacturing/NetTypeManagementTest.php) · [Name integrity and concurrency tests](../../tests/Feature/Manufacturing/NetTypeNameIntegrityTest.php) · [Foundation testing report](authentication-ui-test-report.md)

## 4. Developer-confirmed manual acceptance

Avishka performed and confirmed these checks. They are separate from the coding agent's automated regression runs. Avishka also confirmed that the existing UI design, creation, and editing function correctly.

| ID              | Test description                                          | Expected result                                                          | Actual result                                        | Status |
| --------------- | --------------------------------------------------------- | ------------------------------------------------------------------------ | ---------------------------------------------------- | ------ |
| SCRUM28-MAN-001 | Create a Net Type.                                        | The new record defaults to Active.                                       | The new record showed Active.                        | PASS   |
| SCRUM28-MAN-002 | Deactivate an active Net Type.                            | The confirmed change saves Inactive.                                     | The record changed to Inactive.                      | PASS   |
| SCRUM28-MAN-003 | Reactivate an inactive Net Type.                          | The confirmed change saves Active.                                       | The record returned to Active.                       | PASS   |
| SCRUM28-MAN-004 | Permanently discontinue a Net Type.                       | The confirmed change saves Discontinued and retains the record.          | The record remained listed with Discontinued status. | PASS   |
| SCRUM28-MAN-005 | Attempt to reactivate a discontinued Net Type.            | The management interface prevents reactivation.                          | The discontinued type could not be reactivated.      | PASS   |
| SCRUM28-MAN-006 | Cancel a status-change confirmation.                      | The saved status stays as it was.                                        | The status stayed unchanged.                         | PASS   |
| SCRUM28-MAN-007 | Use All, Active, Inactive, and Discontinued filters.      | All shows every status and each filtered view shows the matching status. | All four filters returned the expected records.      | PASS   |
| SCRUM28-MAN-008 | Refresh after saving lifecycle changes.                   | Saved statuses persist after refresh.                                    | The saved statuses persisted.                        | PASS   |
| SCRUM28-MAN-009 | Submit duplicate Net Type names, including case variants. | The name is rejected as a duplicate.                                     | Duplicate names and case variants were rejected.     | PASS   |
| SCRUM28-MAN-010 | Submit a negative manufacturing price.                    | The value is rejected.                                                   | The negative value was rejected.                     | PASS   |
| SCRUM28-MAN-011 | Submit a price with more than two decimal places.         | The value is rejected.                                                   | The over-precision value was rejected.               | PASS   |
| SCRUM28-MAN-012 | Submit an empty name.                                     | The name is required.                                                    | The empty name was rejected.                         | PASS   |
| SCRUM28-MAN-013 | Open `/manager/net-types` as a verified Supervisor.       | The server responds with HTTP 403 Forbidden.                             | Avishka separately confirmed HTTP 403.               | PASS   |
| SCRUM28-MAN-014 | Open the catalog while logged out.                        | The user is redirected to login.                                         | The request redirected to login.                     | PASS   |
| SCRUM28-MAN-015 | Use the catalog on a tablet.                              | The existing tablet interface supports the catalog.                      | Tablet compatibility worked as expected.             | PASS   |
| SCRUM28-MAN-016 | Inspect catalog actions for permanent deletion.           | The management interface offers no permanent deletion action.            | No permanent deletion option was available.          | PASS   |

**Initial manual acceptance: 16 of 16 passed.**

## 5. Developer-confirmed post-migration integrity checks

Avishka confirmed the unique index migration completed successfully on her development database and verified the following behavior afterward.

| ID              | Test description                                                | Expected result                                       | Actual result                                   | Status |
| --------------- | --------------------------------------------------------------- | ----------------------------------------------------- | ----------------------------------------------- | ------ |
| SCRUM28-INT-001 | Create `Cargo Net` or identify its existing record.             | One `Cargo Net` record is available for the checks.   | `Cargo Net` was available.                      | PASS   |
| SCRUM28-INT-002 | Attempt to create `CARGO NET`.                                  | The case-variant creation is rejected as a duplicate. | The duplicate creation was rejected.            | PASS   |
| SCRUM28-INT-003 | Attempt to rename another type to `cargo net`.                  | The case-variant rename is rejected as a duplicate.   | The duplicate rename was rejected.              | PASS   |
| SCRUM28-INT-004 | Check the original names and prices after both rejected writes. | Original names and prices are preserved.              | The original names and prices stayed unchanged. | PASS   |
| SCRUM28-INT-005 | Create and edit Net Types using distinct names.                 | Normal creation and editing still succeed.            | Creation and editing worked correctly.          | PASS   |
| SCRUM28-INT-006 | Exercise the lifecycle actions after applying the index.        | The approved status transitions still work.           | Lifecycle status management continued working.  | PASS   |

**Final integrity checks: 6 of 6 passed. Combined manual check executions: 22 of 22 passed.**

## 6. Code quality and repository security evidence

| Check                     | Latest reported result                                                                                                                                                   |
| ------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Laravel Pint              | PASS                                                                                                                                                                     |
| PHPStan                   | PASS                                                                                                                                                                     |
| TypeScript                | PASS                                                                                                                                                                     |
| Vite Plus formatting      | PASS                                                                                                                                                                     |
| Vite Plus lint            | PASS                                                                                                                                                                     |
| Production build          | PASS. The optional `fontaine` warning remains a non-blocking issue.                                                                                                      |
| Git whitespace validation | PASS                                                                                                                                                                     |
| Repository hygiene review | PASS within the reviewed scope. The pre-commit review found no credential or debug-pattern matches in its changed paths and confirmed generated artifacts were excluded. |

The existing shared NPM dependency security updates remain outstanding.

## 7. Known limitations and future integration

- **SCRUM-29 and SCRUM-31** must restrict new allocations to Active Net Types. Existing allocations that reference Inactive or Discontinued types must remain valid, with qualifications, stock items, historical applied prices, and earnings records preserved.
- At future StockItem creation, the allocation workflow must copy the applicable current catalog price into `stock_items.applied_unit_price`. Tests already verify that catalog changes preserve an existing applied price. Stock allocation and price snapshot creation remain future implementation work.
- **M08** must audit Net Type rate changes when the shared audit functionality is available.
- Existing account lifecycle protections remain an **M01** follow-up. Shared dependency security updates remain open.
- Full system integration, performance testing, production security verification, and user acceptance testing are outside this feature's completed testing scope.

[Database integration requirements](../../database/sql/README.md#net-type-lifecycle-and-name-uniqueness)

## 8. Team database synchronization

After SCRUM-28 is merged into `main`, developers with pending migrations should obtain the latest GitHub changes and verify that Laravel points to their own local development database. Run the targeted commands from the repository root, in this order.

```cmd
php artisan migrate --path=database/migrations/2026_12_04_000000_add_status_to_net_types_table.php
php artisan migrate --path=database/migrations/2026_12_04_000001_add_unique_name_index_to_net_types_table.php
```

Avishka has already applied both migrations. Developers whose existing databases lack both migrations need both commands. Fresh installations should import the updated confirmed SQL and follow the targeted setup commands so Laravel records both migrations. If the unique-index migration reports duplicate groups, review the affected records with the team before rerunning. Preserve all records during this review and resolve any duplicates through an explicit team decision. [Repository setup](../../README.md#local-postgresql-setup) · [Database guide](../../database/sql/README.md#updating-each-developers-database)

## 9. Readiness conclusion

The implemented SCRUM-28 catalog and lifecycle scope passed the reported functional, authorization, validation, database integrity, concurrency, regression, and compatibility checks. The feature is **READY FOR COMMIT, subject to final Git review**, and ready for pull request review. GitHub CI and any required post-integration verification remain pending. This conclusion covers SCRUM-28's implemented scope. Completion of M03, the future allocation price-snapshot workflow, and system-wide IOMDMS acceptance require separate evidence.
