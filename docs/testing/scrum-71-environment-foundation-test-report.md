# SCRUM-71 development environment and foundation verification

9 December 2026 · S01-T01 · D1 · `work/vismal` at `5505e7c`

## Environment and onboarding

The verified Windows stack uses PHP 8.4.27 with PDO PostgreSQL, Composer, Laravel 13.40.0, Fortify 1.41.0, PostgreSQL 18.3, Node 22.22.2 and npm 10.9.7. Frontend versions are React 19.3.1, TypeScript 5.9.3, Inertia React 3.11.0, Tailwind 4.3.5 and Vite Plus 1.4.0. The Laravel Inertia adapter is 3.7.0 and Pest is 5.3.5. Make the PostgreSQL 18 client tools available on PATH.

1. Check the team branch with `git status -sb`. Install locked dependencies with `composer install` and `npm ci` on a fresh clone. On first setup only, copy `.env.example` to `.env` and generate the local application key. Configure loopback PostgreSQL, local credentials, file sessions and cache, synchronous queues and log mail.
2. For a **new empty development database**, create the agreed database and confirm its identity with `select current_database(), inet_server_addr(), inet_server_port();`. Import `database/sql/IOMDMS_confirmed_schema.sql` with `psql -X -v ON_ERROR_STOP=1 -d <new-database> -f database/sql/IOMDMS_confirmed_schema.sql`. Supply local connection options as needed. Verify Laravel resolves to that same new database before running either command below.

```powershell
php artisan migrate --path=database/migrations/2026_11_17_135029_add_fortify_columns_to_system_users_table.php
php artisan migrate --path=database/migrations/2026_11_17_164143_create_password_reset_tokens_table.php
```

3. Existing initialized databases skip initialization. The generic Composer setup script invokes unrestricted migrations and is unsuitable for SQL-first onboarding. Missing domain tables indicate a baseline issue. A duplicate reset-token table requires inspecting the migration ledger before proceeding.
4. Create a separate, disposable local PostgreSQL database named `iomdms_test` for Pest. Check database identity, effective environment, contents and ownership before every reset. Build with `npm run build`, then use `php artisan serve` for ordinary local development. Keep credentials outside Git. A teammate still needs to rehearse fresh-clone onboarding.

## Isolation, regression and preservation

The effective test configuration was `testing`, PostgreSQL, `127.0.0.1:5432/iomdms_test`. The 34 domain tables and token table contained zero records. Only the two migration ledger entries were present. PHPUnit forces the database name and driver and clears the URL override. Pest applies the guarded refresh helper to feature tests. It verifies environment, driver and database before dropping the domain schema, importing the confirmed SQL and running the two authentication migrations.

Fresh Pest run passed **97 of 97 tests, 483 assertions, zero failures and zero skips**. Pint check, PHPStan, TypeScript and production build passed. The build reported plugin timing overhead, chiefly Wayfinder generation. The [foundation report](authentication-ui-test-report.md) records 22 earlier manual checks and 14 post-integration smoke checks.

Development retained 34 domain tables, five domain records and two migration ledger entries. SHA-256 over ordered domain rows, column metadata, constraints and index definitions matched before and after setup and regression:

```text
f4cf1928f4ecfb5ca815e11842de5c6b21200084888909b39c07c6dc167e7a06
```

## Isolated demo and recovery

Run from the repository root in a separate PowerShell process. The launcher checks the actual PostgreSQL connection before serving. It binds only to loopback. Use a separate browser profile for the demo to isolate browser cookies and local storage.

```powershell
# Fresh machine only. Refuses to overwrite an existing database.
powershell -NoProfile -ExecutionPolicy Bypass -File .\demo.ps1 init
# Read-only connection check, followed by foreground startup
powershell -NoProfile -ExecutionPolicy Bypass -File .\demo.ps1 verify
powershell -NoProfile -ExecutionPolicy Bypass -File .\demo.ps1 start
# From another terminal, stop the matching demo server. Restart with start.
powershell -NoProfile -ExecutionPolicy Bypass -File .\demo.ps1 stop
powershell -NoProfile -ExecutionPolicy Bypass -File .\demo.ps1 backup
```

Initialization created five active, verified UUID users using the application's password hash cast. Emails follow `demo.<database-role>@example.com`. Initialization prints a randomly generated demo password once. The shell needs no subtype rows. All operational tables remain empty. If port 8020 is occupied, identify its owner or stop the demo in its original terminal. If Vite is running, stop the dev server and build the assets first.

The backup action writes a custom-format archive to the user's temporary directory, checks the catalog, decodes the entire archive and prints its SHA-256. Preserve a copy in approved backup storage if needed. To rehearse restoration, create a separate empty disposable database, confirm its identity, then run `pg_restore --exit-on-error --single-transaction -d <verified-disposable-database> <archive>`. Compare tables, fixtures and migration ledger. The final restoration drill below also verified the restored schema and records.

## Developer acceptance

Headless Edge previously rendered both login fields. Vismal accepted all nine guided checks.

| ID  | Result | Observed behavior                                                                 | Evidence supplied                            |
| --- | ------ | --------------------------------------------------------------------------------- | -------------------------------------------- |
| A01 | PASS   | Launcher selected the isolated demo database                                      | Terminal or screenshot                       |
| A02 | PASS   | Server restarted, assets loaded and a duplicate listener was refused              | Terminal or screenshot                       |
| B01 | PASS   | Incorrect credentials were rejected                                               | Terminal or screenshot                       |
| B02 | PASS   | All five roles signed in to their respective workspaces                           | Terminal or screenshot                       |
| B03 | PASS   | Driver received HTTP 403 on the Admin dashboard and guest was redirected to login | Terminal or screenshot                       |
| C01 | PASS   | Office desktop sidebar, tablet taskbar and phone restriction worked               | Developer confirmation                       |
| C02 | PASS   | Driver and Worker mobile navigation, More, My Profile and Security worked         | Developer confirmation                       |
| C03 | PASS   | Logout, cross-tab revalidation and browser Back protection worked                 | Developer confirmation                       |
| D01 | PASS   | Development database fingerprint and inventory matched the baseline               | Developer acceptance of read-only comparison |

**D01 passed technical and developer acceptance.** A fresh repeatable-read, read-only snapshot of `iomdms` produced exactly the original SHA-256 above. It covered the ordered domain records, column metadata, constraints and indexes. Counts remained 34 domain tables and five original records. The separate ledger check found the two expected authentication migrations in batches 1 and 2. The demo resolved separately to `iomdms_vismal_demo`.

## Final restore and onboarding drills

The custom archive `iomdms_vismal_demo-9d1f76a533ed.dump` matched its recorded SHA-256, `f9621449d4cf780be39b4681b6b72d9460f3b0c7e69513eb4079a14c9cc2fe31`. The final drill checked the actual destination name and empty catalog of `iomdms_s71_restore_07c62cbfc8f3` before a single-transaction restore. All 36 archived table data sets matched the restored rows, including five domain records and both migration entries. Schema statements matched after ignoring dump ordering, comments, random dump guard tokens and PostgreSQL's equivalent representations of text casts on array literals in check constraints. The current live demo fingerprint differed from the backup snapshot. The archive itself was the comparison baseline. The database OID was rechecked before cleanup. All drill-created databases, including intermediate comparison attempts, were removed.

A separate temporary checkout of the committed source used a fresh environment file and application key. The offline Composer install could not complete, so the rehearsal reused a copy of the existing vendor directory. On an empty disposable PostgreSQL database, the documented psql import and two individual Artisan migrations succeeded, producing 34 empty domain tables and both expected ledger entries. The disposable database was removed. This earlier offline attempt was superseded by the clean installation below.

### Clean installation on the existing Windows host (PASS)

A fresh temporary workspace used archived source from `5505e7c`. Both dependency directories started empty. Network access and existing package download caches were available. Cache-hit counts were not measured. The host already had the required toolchain.

| Command or check                                  | Recovered result                                                                                                                                                                                                                              |
| ------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `composer install --prefer-dist --no-interaction` | Exit 0. Composer reported 154 installations, zero updates and zero removals.                                                                                                                                                                  |
| `npm ci --no-audit --no-fund`                     | Exit 0. Installed 237 packages. Both lockfile hashes matched the originals.                                                                                                                                                                   |
| `composer check-platform-reqs --lock`             | Passed on the host, including the required PHP runtime and extensions. PDO PostgreSQL was available.                                                                                                                                          |
| SQL-first initialization                          | Verified an exclusively created loopback database, imported the confirmed SQL with psql and ran the two individual authentication migrations documented above.                                                                                |
| `npm run build`                                   | Passed in the new workspace. The production manifest was present.                                                                                                                                                                             |
| Browser and HTTP authentication                   | With an isolated process-specific app key, Edge rendered email and password fields on loopback port 1717. An HTTP form submission using a synthetic Manager account, session cookies and CSRF token reached /manager/dashboard with HTTP 200. |

An initial wrapper failed to launch npm and a later page-source assertion failed to recognize the login component. The successful run verified the rendered controls and authenticated redirect directly. Its database was `iomdms_s71_clean_35d0e1a18fc0`. The server stopped and the identity-checked disposable database was dropped. At continuation, both lockfiles and the build manifest were verified, no rehearsal process or trial database remained, and the ordinary database again matched the recorded D01 fingerprint (34 tables, five rows, two ledger entries). The 97-test regression baseline remains from the earlier run. Vismal approved deferring independent teammate onboarding until final team integration because the teammate is unavailable. A fresh physical machine has not been tested.

## Final technical review

**SCRUM-71 accepted for closure.** All nine guided checks passed. The clean local installation, SQL-first rehearsal, backup integrity check and restoration drill passed. At final team integration, an available teammate will run the independent handoff below and record their own results. The existing 97-test, 483-assertion run applies because this review edited documentation only. Final checks cover Vite Plus formatting and lint, Git whitespace and a review of the launcher and guide for embedded secrets. The launcher generates and prints a synthetic password during initialization; the files contain no fixed password, personal account details or machine-specific secret. The two SCRUM-71 deliverables are `demo.ps1` and `docs/testing/scrum-71-environment-foundation-test-report.md`. Only the latter was edited during final review.

## Outstanding work

SCRUM-18/19 require an account deletion and historical retention policy. SCRUM-19/21 require existing-session deactivation enforcement and profile validation aligned to the 160-character name limit, 254-character email limit and case-insensitive unique index. These remain separate from environment acceptance. No new Jira credit is claimed. Files introduced for this task are `demo.ps1` and this report, which also serves as the setup guide.

## Independent developer handoff

1. Use the Windows software versions listed above and PostgreSQL client tools matching the server. Check `git status -sb` and `git rev-parse HEAD` on the intended team branch before starting. Record the commit and versions.
2. In a fresh workspace install the two lockfiles with `composer install --prefer-dist --no-interaction` and `npm ci`. Run `composer check-platform-reqs --lock`. Compare lockfile hashes before and after.
3. Generate a local application key. Use an individually controlled local PostgreSQL instance and a **new empty database**. Verify server address, port, database name and absence of application tables. Follow the SQL import and the two exact migration paths above. Record the 34-table inventory and migration ledger.
4. For Pest use a dedicated disposable `iomdms_test` on that instance. Confirm the effective test connection and contents first. If an existing database has unknown data or another developer uses the instance, stop and provision a separate instance. Run `php vendor/bin/pest` only after establishing exclusivity. Keep the demo on its own verified database. Run demo initialization only where its fixed name is available.
5. Run Pint in check mode, PHPStan, `npm run types:check`, `npm run check` and `npm run build`. Start on an available loopback port with the intended application database. Record login rendering, a synthetic role redirect, test counts and check results. Share sanitized evidence, the commit and the teammate's own confirmation.

## Compatibility reference outside SCRUM-71 acceptance

Inspected D2 commit `26f93095a30d818dd34937954daaedb04e89356f` through a temporary bare clone. The five older migration filenames are shared. D2's accepted SQL baseline and five additional targeted migrations represent the following schema changes. Acceptance on D2's branch and authorization to apply changes to a particular developer database are separate decisions.

| D2 migration under database/migrations                               | Schema change and dependency                                                                                                                                                                                        |
| -------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `2026_12_04_000000_add_status_to_net_types_table.php`                | Adds net_types.status, default active, with ck_net_types_status allowing active, inactive and discontinued.                                                                                                         |
| `2026_12_04_000001_add_unique_name_index_to_net_types_table.php`     | uq_net_types_name_ci enforces lower(type_name). Review existing case duplicates before upgrade.                                                                                                                     |
| `2026_12_06_000000_add_unique_worker_week_index_to_stocks_table.php` | uq_stocks_worker_week_active enforces one non-cancelled stocks row per outside_worker_id and week_start_date. Review duplicate active headers.                                                                      |
| `2026_12_06_000001_create_stock_item_net_no_sequence.php`            | iomdms.stock_item_net_no_seq uses bigint; initialization locks stock_items and starts above existing numeric NET identifiers including legacy case and padding. Keep unique_net_no uniqueness.                      |
| `2026_12_07_000000_create_stock_item_discrepancies_table.php`        | Adds a UUID PK, fk_item_discrepancies_item/reporter/resolver to stock_items and supervisors, ck_item_discrepancies_category/description/resolution, idx_item_discrepancies_history and idx_item_discrepancies_open. |

| Boundary / classification         | Integration decision                                                                                                                                                                                                                                                                                                                                                  |
| --------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Shared foundation                 | UUID users, five DB role values, staff subtypes and existing role guards. D1 owns shared sessions and deactivation policy; D2 independently rechecks active staff and zone scope at operational writes.                                                                                                                                                               |
| D2 implementation                 | Allocation snapshots the locked Net Type rate in existing stock_items.applied_unit_price. Preserve historical rates. Existing audit_logs holds actor_user_id, action, entity_type/id, JSONB old/new values and timestamp. Neither feature requires an additional rate or audit migration.                                                                             |
| D3 / future workforce contract    | D3 qualification, capacity and availability writers and D2 allocation must share the worker lock and committed-capacity rules. Verify both write orderings against actual endpoints. See D2 docs/integration/scrum-31-workforce-allocation-contract.md (SCRUM-25/26/50/51).                                                                                           |
| D1/D2 journey contract            | D1 owns assignment lifecycle. D2 RouteExecution and StockHandover already validate an approved route, in-progress assignment, assigned driver, ordered stops and visit timestamps. Supervisor dispatches/receives within authorized zone; driver delivers/collects on assigned visits. Agree one owner for arrival/departure and prevent duplicate transition writes. |
| Closure contract                  | Call OutstandingCustody::forAssignment within the shared custody transaction before completing a journey. Fail closed on ambiguous/unscoped transfers as well as outstanding items; an unscoped result can have a zero item count.                                                                                                                                    |
| Potential source/schema conflicts | Reconcile routes, authorization, role navigation, visit transitions and the SQL-first test/bootstrap path. Confirm deployment approval and data preflights first. Rehearse clean import and existing-schema upgrade in disposable databases, then workforce concurrency, dispatch/receipt and blocked closure before integrating reporting.                           |
