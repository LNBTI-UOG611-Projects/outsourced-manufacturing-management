# IOMDMS SCRUM-30 — Technical Testing Report

| Document attribute                     | Value                                                                           |
| -------------------------------------- | ------------------------------------------------------------------------------- |
| Project                                | Integrated Outsourced Manufacturing and Distribution Management System (IOMDMS) |
| Team and developer                     | Team H · Avishka Sanduni (D2)                                                   |
| Jira and task reference                | SCRUM-30 / M03-T03 · Unique Numbered StockItems                                 |
| Development branch                     | `work/avishka`                                                                  |
| Foundation commit                      | `97b9062a9f846b10c1131164c9ab4f3249c8c9d0`                                      |
| Report version and date                | 1.0 · 6 December 2026                                                           |
| Business timezone                      | `Asia/Colombo`                                                                  |
| Implementation state                   | Uncommitted at report preparation                                               |
| Final automated regression             | 285 passed · 2,186 assertions · 0 failures · 0 skips                            |
| Developer-confirmed browser acceptance | 44 passed · 0 failed · 0 pending                                                |
| Individual-development verdict         | **READY FOR COMMIT**                                                            |

The foundation contains both SCRUM-28 and SCRUM-29. Live GitHub tips matched the local branch and main refs during this audit. The report records individual-development acceptance. Final cross-module integration remains pending. [SCRUM-28 testing report](scrum-28-net-type-management-test-report.md) · [SCRUM-29 testing report](scrum-29-weekly-stock-batch-test-report.md)

## 1. Scope and approved business rules

| Area                             | Rule and implementation                                                                                                                                                                                                                                                                                                                                                                              |
| -------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Numbering                        | The backend assigns globally unique, permanent `NET-` identifiers across workers, zones, production weeks and Net Types. Six digits is the minimum padding. `NET-999999` advances to `NET-1000000` without intervening issuance. Issuance does not reset by period or scope. PostgreSQL does not roll back sequence issuance, so gaps are permitted and issued numbers are never reclaimed.          |
| Initial generation               | The internal transaction accepts an empty Planned Stock, validates expected header fields, checks current zone and full production-week coverage, and requires eligible active workers and Active Net Types. It allows distinct Net Type lines with positive whole quantities that sum to the planned quantity.                                                                                      |
| Item state and historical prices | The writer copies the exact locked catalog rate into `stock_items.applied_unit_price`. It creates Planned items at 0% with no completion, verification or earnings data. The parent remains Planned. Existing identifiers and applied prices are preserved. Historical items remain visible after catalog status or rate changes.                                                                    |
| Model                            | `StockItem` uses the UUID `item_id`, explicit Stock and Net Type relations, a decimal price cast and guarded mass assignment. `Stock::items()` provides the inverse relation. `StockItemStatus` maps the existing Planned, In Progress, Completed and Verified values.                                                                                                                               |
| Supervisor interface             | The item detail page shows counts, Net Type breakdown, applied rates, status and progress. It paginates 25 items per page. Return navigation preserves Worker and Production week filters and the Weekly Stock list page.                                                                                                                                                                            |
| Weekly Stock table refinement    | Separate **StockItems** and **Actions** columns give View and Edit dedicated space. The outlined Eye **View** link has a worker-specific accessible label. The red Pencil **Edit** remains available only when the existing manageability flag permits it. Other rows show a muted em dash. Compact rows, fixed action widths, and horizontal scrolling maintain a usable desktop and tablet layout. |
| Scope boundary                   | Production allocation, label printing, renumbering, item mutation, progress verification, handover and earnings are outside the delivered scope.                                                                                                                                                                                                                                                     |

[Number generator](../../app/Manufacturing/NetNumberGenerator.php) · [Internal writer](../../app/Manufacturing/GenerateStockItems.php) · [StockItem model](../../app/Models/StockItem.php) · [Weekly Stock listing](../../resources/js/pages/supervisor/weekly-stock/index.tsx) · [StockItems page](../../resources/js/pages/supervisor/weekly-stock/items.tsx)

## 2. Database and migration verification

The confirmed SQL and targeted migration establish a standalone PostgreSQL `BIGINT` sequence, `iomdms.stock_item_net_no_seq`, with increment 1, minimum 1, `NO CYCLE` and `CACHE 1`. The valid existing `UNIQUE (unique_net_no)` constraint provides final uniqueness enforcement.

Fresh imports receive the sequence from the confirmed SQL. On an existing database the migration takes a StockItem table lock, reserves case-insensitive numeric `NET-` suffixes regardless of padding and preserves existing identifiers. It validates an existing sequence and rejects invalid, behind or exhausted state. A forward-only migration preserves issuance history. Apply outstanding targeted migrations only after confirming the intended database and team approval.

```text
php artisan migrate --path=database/migrations/2026_12_06_000001_create_stock_item_net_no_sequence.php
```

| Evidence                                     | Development · `iomdms`                                                                                                                                                               | Isolated demo · `iomdms_weekly_stock_demo`                                                                                             |
| -------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------- |
| Prior rollout                                | Approved targeted migration succeeded. Before and after fingerprints preserved records in all 34 domain tables and existing constraints. No serial was consumed during verification. | Approved targeted migration succeeded separately. The existing legacy item and original records were preserved by fixture preparation. |
| Ledger rechecked in this audit               | SCRUM-30 batch 6, after SCRUM-28 batches 3 and 4 and SCRUM-29 batch 5.                                                                                                               | Same targeted migration ledger, with SCRUM-30 in batch 6.                                                                              |
| Live read-only sequence recheck              | `last_value = 1`, `is_called = false`. Next available number is `NET-000001`, inferred without issuing it.                                                                           | `last_value = 26`, `is_called = true`.                                                                                                 |
| Live read-only record and constraint recheck | 34 domain tables, 0 StockItems, valid unique constraint and supporting index.                                                                                                        | 34 domain tables, 27 StockItems, valid unique constraint and supporting index. Dilani's `DEMO-S29-READONLY-001` remains present.       |

The Anusha demo Stock for **14 December 2026** remains Planned. It contains 13 items of the Active **Demo Weekly Net** at an applied rate of **125.50** (`NET-000001`–`NET-000013`) and 13 of the Discontinued **SCRUM-30 Historical Demo Net** at **175.75** (`NET-000014`–`NET-000026`). The final audit used read-only transactions on these two databases. [Confirmed SQL](../../database/sql/IOMDMS_confirmed_schema.sql) · [Targeted migration](../../database/migrations/2026_12_06_000001_create_stock_item_net_no_sequence.php) · [Database guide](../../database/sql/README.md)

## 3. Automated regression and quality checks

Before running the full suite, Laravel reported the `testing` environment, the PostgreSQL driver, and both configured and live database names as `iomdms_test` on `127.0.0.1:5432`. PHPUnit pins the test connection. The initialization trait independently checks the environment, driver, and configured and live database names before rebuilding the schema. Native connections used by concurrency tests also verify the live database name.

| Run                          | Passed | Assertions | Failures | Skips |
| ---------------------------- | -----: | ---------: | -------: | ----: |
| Previously recorded baseline |    285 |      2,186 |        0 |     0 |
| Final full Pest run          |    285 |      2,186 |        0 |     0 |
| Difference                   |      0 |          0 |        0 |     0 |

Coverage includes the fresh schema and legacy numbering initialization, sequence bounds and failures, global collisions and rollback, item state and exact rate snapshots, read-only details and pagination, authorization, filter restoration, and the existing SCRUM-28 and SCRUM-29 behavior. [StockItem tests](../../tests/Feature/Manufacturing/StockItemTest.php) · [Guarded initializer](../../tests/Concerns/RefreshIomdmsDatabase.php)

| Check rerun during this audit                                      | Result                      |
| ------------------------------------------------------------------ | --------------------------- |
| `php artisan test`                                                 | PASS                        |
| `php vendor/bin/pint --test`                                       | PASS                        |
| `php vendor/bin/phpstan analyse --memory-limit=512M --no-progress` | PASS · 0 errors             |
| `npm.cmd run types:check`                                          | PASS                        |
| `npm.cmd run check` · Vite Plus formatting                         | PASS                        |
| `npm.cmd run check` · Vite Plus lint                               | PASS · 0 warnings or errors |
| `npm.cmd run build`                                                | PASS                        |
| Git whitespace checks, including new files                         | PASS                        |

The production build reported an optional `fontaine` dependency for optimized font fallbacks and a plugin timing diagnostic. Both were non-blocking. No dependency changes were made.

## 4. Access and historical data protection

- The live route listing exposes only `GET|HEAD /supervisor/weekly-stock/{stockId}/items` for StockItems, guarded by authentication, email verification and the Supervisor role. The controller requires a Supervisor profile and reads the Stock within the currently authorized zone using a consistent read-only snapshot.
- Access tests cover guests, unverified accounts, other roles, missing Supervisor profiles, cross-zone requests, missing assignments and assignment conflicts. Direct POST, PATCH and DELETE attempts at the item detail URL return HTTP 405 for the authenticated Supervisor. Existing Weekly Stock header routes remain available under their separate rules.
- The UI exposes only item viewing. Populated Planned Stocks retain their existing edit and cancellation restrictions. Automated detail and contention tests verify historical rate visibility and preservation after catalog changes.

[Route definitions](../../routes/web.php) · [Weekly Stock controller](../../app/Http/Controllers/Manufacturing/WeeklyStockController.php) · [Access and data protection tests](../../tests/Feature/Manufacturing/StockItemTest.php)

## 5. PostgreSQL concurrency evidence

| Scenario rerun with the suite                        | What the test verifies                                                                                                                                                                                                                                                             |
| ---------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Independent native sessions issue sequence numbers   | Distinct PostgreSQL backend PIDs issue globally distinct values while both transactions are open. The second can issue while the first remains open and advances again after the first rolls back. This directly tests sequence behavior.                                          |
| Application generation versus catalog contenders     | The real internal writer holds catalog locks while independent PostgreSQL sessions asynchronously attempt a price update and deactivation. PostgreSQL reports the actual blocking PID. The catalog update commits after generation and existing items retain their captured rates. |
| Application generation versus parent lock contenders | Independent sessions wait on a `FOR UPDATE` parent lock during generation. They see the three committed children. After the direct lock session ends, another application generation or the Edit and Cancel requests are separately rejected.                                      |
| Fully overlapping application operations             | Pending for SCRUM-31. The exercised contention cases pair a real writer with raw SQL. They do not execute two overlapping end-to-end application operations or concurrent allocations for different parents.                                                                       |

[Concurrency tests](../../tests/Feature/Manufacturing/StockItemTest.php)

## 6. Developer-confirmed manual acceptance

Avishka completed these browser checks using the isolated demo at `http://127.0.0.1:8019` backed by `iomdms_weekly_stock_demo`. The developer supplied all results in this section. Codex did not independently rerun the browser checklist during this audit.

**44 planned · 44 passed · 0 failed · 0 pending.**

### A. Empty StockItem page (6/6 passed)

| ID  | Developer-confirmed observation                          | Result |
| --- | -------------------------------------------------------- | ------ |
| A01 | View StockItems action opens successfully.               | PASS   |
| A02 | Correct worker, zone, production week and parent status. | PASS   |
| A03 | Planned quantity displays 78.                            | PASS   |
| A04 | Created quantity displays 0.                             | PASS   |
| A05 | Remaining quantity displays 78.                          | PASS   |
| A06 | Empty state displays correctly without errors.           | PASS   |

### B. Existing populated Stock (5/5 passed)

| ID  | Developer-confirmed observation                                                        | Result |
| --- | -------------------------------------------------------------------------------------- | ------ |
| B01 | Dilani's populated StockItem page opens correctly.                                     | PASS   |
| B02 | Planned quantity displays 22.                                                          | PASS   |
| B03 | Created quantity displays 1.                                                           | PASS   |
| B04 | Remaining quantity displays 21.                                                        | PASS   |
| B05 | Exactly one existing item is displayed with its original number DEMO-S29-READONLY-001. | PASS   |

### C. Generated sequential StockItems (7/7 passed)

| ID  | Developer-confirmed observation                                                                 | Result |
| --- | ----------------------------------------------------------------------------------------------- | ------ |
| C01 | Correct worker, zone and production week.                                                       | PASS   |
| C02 | Planned quantity displays 26.                                                                   | PASS   |
| C03 | Created quantity displays 26.                                                                   | PASS   |
| C04 | Remaining quantity displays 0.                                                                  | PASS   |
| C05 | All 26 unique sequential numbers NET-000001 through NET-000026 are displayed across both pages. | PASS   |
| C06 | All generated items display Planned status and 0% progress.                                     | PASS   |
| C07 | Parent remains Planned and its Edit button is unavailable.                                      | PASS   |

### D. Net Types and historical prices (5/5 passed)

| ID  | Developer-confirmed observation                                                     | Result |
| --- | ----------------------------------------------------------------------------------- | ------ |
| D01 | Both Net Types appear in the breakdown.                                             | PASS   |
| D02 | Demo Weekly Net contains 13 items.                                                  | PASS   |
| D03 | SCRUM-30 Historical Demo Net contains 13 items.                                     | PASS   |
| D04 | Active demo type items display applied price 125.50.                                | PASS   |
| D05 | All 13 historical discontinued-type items remain visible with applied price 175.75. | PASS   |

### E. Pagination (5/5 passed)

| ID  | Developer-confirmed observation                                                       | Result |
| --- | ------------------------------------------------------------------------------------- | ------ |
| E01 | Page 1 displays NET-000001 through NET-000025.                                        | PASS   |
| E02 | Pagination controls and next-page navigation work.                                    | PASS   |
| E03 | Page 2 displays NET-000026 only.                                                      | PASS   |
| E04 | Summary quantities and breakdown remain unchanged.                                    | PASS   |
| E05 | Previous-page navigation restores the original 25 items without errors or duplicates. | PASS   |

### F. Navigation and filter preservation (5/5 passed)

| ID  | Developer-confirmed observation                            | Result |
| --- | ---------------------------------------------------------- | ------ |
| F01 | View opens the correct StockItem details.                  | PASS   |
| F02 | Application return button navigates correctly.             | PASS   |
| F03 | Outside Worker filter is preserved.                        | PASS   |
| F04 | Worker and production week filters are preserved together. | PASS   |
| F05 | Returning from details restores Weekly Stock list page 2.  | PASS   |

### G. Authorization and access restrictions (6/6 passed)

| ID  | Developer-confirmed observation                                | Result |
| --- | -------------------------------------------------------------- | ------ |
| G01 | Avishka can access authorized Colombo StockItems.              | PASS   |
| G02 | Vismal's listing does not expose Colombo Stocks.               | PASS   |
| G03 | Vismal receives 404 for direct Colombo detail access.          | PASS   |
| G04 | Nadeesha cannot view Stocks without an active zone assignment. | PASS   |
| G05 | Nadeesha receives 404 for direct Colombo detail access.        | PASS   |
| G06 | Logged-out access redirects to login.                          | PASS   |

### H. Responsive UI and read-only controls (5/5 passed)

| ID  | Developer-confirmed observation                                                 | Result |
| --- | ------------------------------------------------------------------------------- | ------ |
| H01 | Desktop table alignment, consistent row heights and separate View/Edit columns. | PASS   |
| H02 | Desktop detail page displays without overlapping or clipped content.            | PASS   |
| H03 | Tablet listing remains usable at 1024 × 768.                                    | PASS   |
| H04 | Tablet details, pagination and return navigation work.                          | PASS   |
| H05 | No item creation, editing, renumbering or deletion controls are exposed.        | PASS   |

## 7. SCRUM-31 integration conditions and limitations

- Keep production allocation inaccessible until SCRUM-31 supplies concrete worker qualification and remaining-capacity checks. Run them in the generator transaction after acquiring the relevant locks and before writing items. A no-op callback is acceptable only for isolated test fixtures.
- Reconcile the internal maximum of **1,000 StockItems** with SCRUM-29's planned quantity limit of **2,147,483,647**. Agree a production submission policy before opening allocation.
- Add full overlapping application-operation tests for same- and different-parent allocation and editing or cancellation contention. Preserve the database lock order and price snapshot guarantees.
- Define special-net fallback and replay or idempotency policies. Confirm the allocation-date rules, physical labels and reprints, corrections and parent status transitions.
- Preserve sequence state and its high-water mark during backup and recovery, including values issued before rollbacks. Prevent privileged resets or restores that could reuse issued values. An empty or restored table alone cannot establish prior issuance history.
- SCRUM-72 is recorded as **In Progress** in the approved project brief, with final EER mapping deferred. The Jira status was not queried or changed during this audit.

[Database guide and allocation contract](../../database/sql/README.md)

## 8. Completion audit

**READY FOR COMMIT on `work/avishka`.** The approved SCRUM-30 scope is complete, the full regression passes, all developer-confirmed acceptance checks are recorded and the deployed route surface is read-only for StockItems. The actual diff contains the task implementation, the approved table refinement, database and test changes, and this report. Final integrated system acceptance awaits the team's integration phase.

Suggested commit message

```text
SCRUM-30: Add unique StockItem numbering and read-only Supervisor details
```
