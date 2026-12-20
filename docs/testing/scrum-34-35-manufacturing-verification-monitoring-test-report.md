# IOMDMS SCRUM-34 and SCRUM-35 — Manufacturing verification and production monitoring

| Attribute             | Value                                                                                         |
| --------------------- | --------------------------------------------------------------------------------------------- |
| Developer             | Avishka Sanduni (D2), Team H                                                                  |
| Branch and foundation | `work/avishka` · `f1e18bcfee86af2f4eb2e1baec5abd25c39dd0a8`                                   |
| SCRUM-34              | M03-T07 · Individual manufacturing verification and discrepancies                             |
| SCRUM-35              | M03-T08 · Supervisor and Manager production dashboards and search                             |
| Acceptance            | SCRUM-34 and SCRUM-35 passed independent D2 acceptance. Full M05 integration remains pending. |

## SCRUM-34 · Individual verification and discrepancy history

A Supervisor can inspect an individual StockItem from the dashboard or Weekly StockItems. The server checks the current unambiguous assignment, active Supervisor and staff records, and the item's current worker zone. Historical production weeks remain eligible. The item must be Completed at 100%, have a valid original completion timestamp and a consistent non-cancelled parent, and have current company receipt without an open discrepancy. Verification requires explicit confirmation. It preserves completion time, price, number, Net Type, worker, earnings references and the parent manufacturing state. It records the verifier and server time with one transactional audit event. A repeated authorized verification leaves the original state and audit intact.

The shared Worker custody interpreter validates line outcomes, Stock and item relationships, trip and visit times, participants and chronological possession. A successful collection must be at or after completion. Current company receipt requires a later transfer from the Driver holding the item to a user with an Admin or Manager profile. Failed transfers, unsuccessful partial lines and ambiguous or unscoped evidence cannot establish eligibility. Historical Completed and Verified items remain readable. The Worker-facing custody labels and progress rules are preserved.

Each discrepancy has a category and nonblank description. A new report UUID identifies one submission. Repeating the same payload with that UUID is harmless. Separate reports may describe distinct issues on the same item. An open issue blocks verification. Resolution requires evidence in a note, retains the original report and records a separate audit event. Every open issue must be resolved before verification is reconsidered. Resolution leaves manufacturing, custody and financial records unchanged. The ordinary workflow blocks new issues for Verified items.

| Method | Path                                                                  | Access                                                                          |
| ------ | --------------------------------------------------------------------- | ------------------------------------------------------------------------------- |
| GET    | `/supervisor/dashboard`, `/supervisor/production/items/{itemId}`      | Active verified Supervisor, current zone only                                   |
| GET    | `/manager/dashboard`, `/manager/production/items/{itemId}`            | Active verified Manager with a Manager profile and read-only company visibility |
| POST   | `/supervisor/production/items/{itemId}/verify`                        | Supervisor with explicit confirmation                                           |
| POST   | `/supervisor/production/items/{itemId}/discrepancies`                 | Supervisor, with a submission UUID                                              |
| PATCH  | `/supervisor/production/items/{itemId}/discrepancies/{discrepancyId}` | Supervisor, with a meaningful note                                              |

Writes require `MANUFACTURING_VERIFICATION_ENABLED=true` in `local` or `testing`. The default is off and production stays blocked even with the flag enabled. The SCRUM-31 allocation and SCRUM-33 progress gates retain their existing settings. Before a database receives the new table, the dashboard reports that the database update is required.

The write lock order starts at the Stock header, followed by Supervisor profile, zone and assignments, worker serialization, Supervisor staff/account eligibility and the StockItem. Resolution locks the matching discrepancy row. Writes recheck authorization and the latest evidence after locking. Verification and discrepancy audit events commit atomically with their changes. The real M05 writers must share the header, worker and item locking protocol, including corrections to related custody evidence. Protection relies on cooperating transactions. SCRUM-57 owns future earnings eligibility for appropriately Verified items. [Shared integration contract](../integration/scrum-31-workforce-allocation-contract.md)

## SCRUM-35 · Production monitoring and search

Both dashboards use Monday–Sunday production weeks in `Asia/Colombo`. Supervisor reads are confined to one current authorized zone, with no data exposed when assignments are missing or overlap. Manager access requires an active verified Manager profile and supports authorized cross-zone comparison, a zone filter, worker summaries and read-only issue details. Both retain the existing office layout and mobile restriction.

| Metric                            | Calculation                                                                                       |
| --------------------------------- | ------------------------------------------------------------------------------------------------- |
| Planned                           | Sum of non-cancelled Stock quantities                                                             |
| Allocated                         | Actual StockItem count                                                                            |
| Manufactured and verified         | Completed plus Verified for manufactured, and only Verified for verification                      |
| Remaining                         | Allocated minus manufactured                                                                      |
| Completion and verification rates | Manufactured ÷ allocated, and Verified ÷ manufactured                                             |
| Average progress                  | Total recorded item percentages ÷ allocated                                                       |
| Unallocated                       | Planned quantity on empty Planned batches, since allocation must populate a whole batch           |
| Issues                            | Counts for inconsistent batches, custody review, open records and affected items shown separately |

Rates aggregate raw counts and progress before rounding. Zero denominators display a dash. Custody indicators can overlap manufacturing counts. Returned Completed items awaiting verification include items separately blocked by open issues. Cancelled Stocks contribute to none of the metrics. Production records use the worker's current zone because Stock has no historical zone snapshot.

Dashboard reads use a read-only Repeatable Read snapshot. Week navigation and the Manager's quick zone links determine summary scope. In StockItems, the week and any selected zone are read-only. In the Manager's All zones view, the StockItems zone dropdown narrows only the results. Net number, worker, historical Net Type, manufacturing status, custody and discrepancy filters also apply to results. StockItem results, worker summaries, zone comparisons and discrepancy history show at most 20 rows per page. Scope-wide metrics and custody filters use 250-row scans with batched evidence reads. Company-wide cost therefore grows with the selected week's records and transfer history. No indexes were added to existing tables.

## Database upgrade and integrity

`database/migrations/2026_12_07_000000_create_stock_item_discrepancies_table.php` adds the dedicated table and two indexes for item history and open issues. The same objects are defined in the confirmed SQL. The targeted migration recognizes the fresh installation schema and records it in Laravel's ledger. An isolated PostgreSQL upgrade test recreated the table with a populated Stock and verified that its existing data was preserved. SQL constraints reject invalid categories and statuses, blank descriptions, incomplete or chronologically invalid resolutions and invalid references.

The ordinary development database has not received the migration. After separate approval for that database, verify its target and use the targeted command below.

```cmd
php artisan migrate --path=database/migrations/2026_12_07_000000_create_stock_item_discrepancies_table.php
```

## Automated and browser evidence

The final full Pest regression passed on verified PostgreSQL `iomdms_test` after the production build. **477 tests passed, with 3,472 assertions and zero failures or skips.** This adds 39 tests and 334 assertions to the SCRUM-33 baseline. Two existing authentication test setups now use Repeatable Read when opening the data-backed dashboards. Their authentication assertions are unchanged.

Six contention tests use independent PostgreSQL connections and verify blocking PIDs. Cases cover repeated verification, discrepancy creation before verification, resolution before verification, conflicting resolution, a cooperating custody change, and an assignment change. The custody change is a test-only participant. These tests do not implement M05 application endpoints.

On verified `iomdms_test`, Edge passed Supervisor and Manager smoke checks at 1440×900, 1024×768 and 820×1180. The existing 390×844 office restriction displayed correctly. Test actions covered search and reset, current company receipt, confirmation and cancellation, reporting and resolving a discrepancy, brand-red validation feedback, an ineligible net and read-only Manager details. No runtime errors were recorded.

## Local authenticated performance

Page 10 of the Team H revised proposal calls for at least 95% of dashboard and search requests to complete within three seconds with up to 20 concurrent users. This run used 20 authenticated sessions split equally between Supervisors and Managers on verified `iomdms_test`. The dataset contained 10 zones, 10 Stocks, 1,200 StockItems and 820 transfer lines. Twenty separate local PHP server processes shared the test database. Server-side timestamps confirmed a peak of 20 overlapping requests. Timing spans request dispatch through Inertia JSON decoding. Warm-up requests were excluded.

| Request              | Samples | HTTP |         P50 |         P95 |         Max | Within 3 s |
| -------------------- | ------: | ---: | ----------: | ----------: | ----------: | ---------: |
| Supervisor dashboard |      50 |  200 | 1,162.80 ms | 1,355.79 ms | 1,361.18 ms |      50/50 |
| Supervisor search    |      50 |  200 | 1,180.60 ms | 1,668.13 ms | 1,687.61 ms |      50/50 |
| Manager dashboard    |      50 |  200 | 1,262.05 ms | 1,397.81 ms | 1,428.75 ms |      50/50 |
| Manager search       |      50 |  200 | 1,306.09 ms | 1,907.86 ms | 1,945.25 ms |      50/50 |

All 200 measured requests returned HTTP 200 within three seconds, with zero errors. The benchmark met the local proposal target. Production-scale throughput remains unmeasured. Synthetic benchmark fixtures were removed, with zero fixture Stocks remaining.

## Demo verification

Recovery confirmed that the implementation and technical checks had completed and the demo still contained the accepted baseline. On 7 December 2026, the demo was restarted to verify its connection, stopped, and backed up using PostgreSQL custom format. Both the archive catalog and full decoding passed. The targeted discrepancy migration was applied only to the demo during recovery and recorded in its Laravel ledger.

The fixture transaction preserved all pre-existing rows across 34 application tables. This includes Anusha's six accepted items and their completion times, the 26 other items, the legacy item, Saman's archive, applied rates, handover evidence and the seven existing audit records. The demo now has 35 domain tables, 51 Stocks, 39 StockItems, six handovers, 18 handover lines, eight audit records and one open discrepancy. Its sequence remains at `last_value=38, is_called=true`. The next serial `NET-000039` is unissued. The new Gampaha and Kaluthara items use synthetic imported identifiers outside that sequence.

Anusha's current allocation still has 6 allocated, 3 manufactured and 3 remaining, with 0 Verified, 50% completion and 73.33% average progress. Kasun Jayasinghe's collection route records collection at 18:45 and company receipt at 19:00 Sri Lanka time for the transferred return lines. The primary item and discrepancy remain available for manual acceptance. The demo on port 8019 uses its isolated database and local-only flags. Authenticated live checks verified the Supervisor and Manager dashboards, current receipt evidence, the open issue and the historical Verified item. The Manager saw 11 allocated items across Colombo, Gampaha and Kaluthara. A Gampaha Supervisor received HTTP 404 on the Colombo item URL.

| Item or worker                     | Prepared scenario                                                                                                         |
| ---------------------------------- | ------------------------------------------------------------------------------------------------------------------------- |
| `NET-000033`                       | Completed at 100%, collected and returned. Eligible for individual verification.                                          |
| `NET-000034`                       | Completed at 100% and collected. The partial company return line was unsuccessful.                                        |
| `NET-000035` and `NET-000037`      | In Progress at 60% and 80%.                                                                                               |
| `NET-000036`                       | Completed at 100% and returned, with an open defect discrepancy about a frayed seam.                                      |
| `NET-000038`                       | Planned at 0%, awaiting delivery.                                                                                         |
| Saman's `SF-241020`                | Historical Verified item in Kaluthara. Verification information is read-only.                                             |
| Ruwani Fernando and Kavindi Perera | New Standard Fishing Net batches in Gampaha and Kaluthara support the Manager comparison and Supervisor isolation checks. |

## Developer manual acceptance

Record a result for each check. Begin on the isolated demo before changing verification state.

| #   | Scope                                                                             | Expected result                                                                                           |
| --- | --------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------- |
| 1   | As Avishka, open the Supervisor dashboard for 7 December 2026.                    | Colombo appears, and the existing Weekly Stock link works.                                                |
| 2   | Narrow the item results to Anusha.                                                | Six matching nets appear. The summary remains scoped to all Colombo production that week.                 |
| 3   | Check Anusha's production figures.                                                | 6 allocated, 3 manufactured, 3 remaining, 0 verified, 50% completion and 73.33% average progress.         |
| 4   | Search by net number and then by worker and Net Type.                             | Matching authorized items appear. Clearing filters restores the scoped list.                              |
| 5   | Use custody and discrepancy filters.                                              | Returned items and items with open discrepancies can be filtered separately.                              |
| 6   | Navigate to another production week.                                              | The dashboard updates Monday to Sunday and displays a clear empty state where appropriate.                |
| 7   | Open `NET-000033` from the verification queue.                                    | Manufacturing completion, collection and company receipt are shown, and verification is available.        |
| 8   | Open its verification dialog and cancel.                                          | The item stays Completed.                                                                                 |
| 9   | Confirm verification of `NET-000033`.                                             | It becomes Verified. The original completion is retained and the verification time and Supervisor appear. |
| 10  | Reload the Verified item.                                                         | The verification and report actions are absent.                                                           |
| 11  | Open `NET-000034`.                                                                | It shows Collected · With driver, and company receipt is required before verification.                    |
| 12  | Open `NET-000036`.                                                                | Company receipt is present and its open defect discrepancy blocks verification.                           |
| 13  | Attempt to resolve the issue with whitespace only.                                | The form shows a branded validation error and the issue stays open.                                       |
| 14  | Resolve it with a note based on the inspection.                                   | Reporter/history remain visible, and the item remains Completed until separately verified.                |
| 15  | Open `NET-000035` then `NET-000038`.                                              | Incomplete manufacturing and undelivered custody are visible. Neither item can be verified.               |
| 16  | Sign in as the Manager. Compare zones and drill into a StockItem.                 | Colombo, Gampaha and Kaluthara appear for the current week, with read-only issue details.                 |
| 17  | Sign in as Vismal and open a direct Colombo StockItem link.                       | The Manager's cross-zone visibility does not apply to a Supervisor. The item URL returns 404.             |
| 18  | As the Manager or Sunera, inspect Saman's `SF-241020`.                            | The historical Verified state and original verification details are readable.                             |
| 19  | Repeat a dashboard and detail check on a tablet, then open on a phone.            | Tablet controls remain usable and the larger-screen requirement remains in place on the phone.            |
| 20  | On `NET-000034`, report a distinct physical issue such as a damaged shipment tag. | The issue appears as an open record with reporter details. Progress and custody stay unchanged.           |

## Confirmed D2 acceptance

Avishka Sanduni confirmed **20 of 20 checks passed, with zero failures and zero pending**. The evidence below uses the developer's A–D identifiers. The numbered procedure above remains a reference for repeating the checks. SCRUM-34 and SCRUM-35 each passed independent D2 acceptance. Full real M05 integration remains pending.

| Check | Task                  | Confirmed result                                                                                                |
| ----- | --------------------- | --------------------------------------------------------------------------------------------------------------- |
| A01   | SCRUM-35              | PASS · Supervisor dashboard shows the authorized Colombo scope.                                                 |
| A02   | SCRUM-35              | PASS · Anusha's six manufacturing statistics are correct.                                                       |
| A03   | SCRUM-35              | PASS · Production week navigation works.                                                                        |
| A04   | SCRUM-35              | PASS · Unique net search narrows results and preserves the whole-scope summary.                                 |
| A05   | SCRUM-35              | PASS · Manufacturing status filters work and can be cleared.                                                    |
| A06   | SCRUM-35              | PASS · Weekly Stock navigation and existing details are preserved.                                              |
| B01   | SCRUM-34              | PASS · Valid collection and company receipt establish verification eligibility.                                 |
| B02   | SCRUM-34              | PASS · Cancelling verification preserves Completed status.                                                      |
| B03   | SCRUM-34 and SCRUM-35 | PASS · Verification preserves the original completion time, persists after reload and updates dashboard totals. |
| B04   | SCRUM-34              | PASS · Company receipt is required for a collected item.                                                        |
| B05   | SCRUM-34              | PASS · Incomplete and undelivered items cannot be verified.                                                     |
| C01   | SCRUM-34              | PASS · An open discrepancy blocks verification despite company receipt.                                         |
| C02   | SCRUM-34              | PASS · An additional discrepancy can be reported and is preserved.                                              |
| C03   | SCRUM-34              | PASS · A blank resolution note is rejected.                                                                     |
| C04   | SCRUM-34              | PASS · Resolving one issue leaves another open issue blocking verification.                                     |
| C05   | SCRUM-34              | PASS · Resolving all issues does not automatically verify the item.                                             |
| D01   | SCRUM-35              | PASS · Manager cross-zone monitoring and zone filtering work.                                                   |
| D02   | SCRUM-34 and SCRUM-35 | PASS · Manager manufacturing and discrepancy access is read-only.                                               |
| D03   | SCRUM-34 and SCRUM-35 | PASS · Supervisor direct access to another zone is rejected.                                                    |
| D04   | SCRUM-34              | PASS · A historical Verified item is readable and protected.                                                    |

After the Manager zone navigation refinement, a focused run on verified PostgreSQL `iomdms_test` passed **33 tests and 311 assertions**. An Edge tablet check verified the zone shortcuts, locked week and zone fields, and the item-only zone filter for the All zones view. The build, TypeScript, Pint, PHPStan, formatting and lint passed for this refinement. The earlier full regression and concurrent benchmark evidence remain recorded above.

## Final read-only demo state

The local application on port 8019 and the PostgreSQL read-only transaction both reported `iomdms_weekly_stock_demo`. Anusha's parent Stock is In Progress with 6 allocated, 3 manufactured, 3 remaining, 1 Verified, 50% completion and 73.33% average recorded progress.

| Item         | Recorded state                                                                                               |
| ------------ | ------------------------------------------------------------------------------------------------------------ |
| `NET-000033` | Verified at 100% by Avishka at 21:04:06. Original completion at 18:21:02 was preserved.                      |
| `NET-000034` | Completed at 100%. Collected, still with the driver. Verification remains blocked.                           |
| `NET-000035` | In Progress at 60%.                                                                                          |
| `NET-000036` | Completed at 100% and returned to the company. Both issues are resolved. Eligible for explicit verification. |
| `NET-000037` | In Progress at 80%.                                                                                          |
| `NET-000038` | Planned at 0%, awaiting delivery.                                                                            |

All times are on 7 December 2026 in Sri Lanka time. Avishka reported and resolved both manufacturing defect records. The prepared frayed-seam issue was reported at 20:48:57 and resolved at 21:12:23 after correction and a repeat inspection. The developer reported loose outer-edge knots at 21:09:58 and resolved the issue at 21:10:58 after securing the knots and inspecting them. Both original reporting descriptions, identities and timestamps matched their audit entries. Both resolution notes and timestamps matched the resolution audit entries.

The manual run added exactly four audited changes. The audit contains one `stock_item_verified`, one `stock_item_discrepancy_reported` and two `stock_item_discrepancy_resolved`. The cancelled confirmation and invalid blank resolution generated no successful mutation entries. The demo has 12 audit rows, including the seven original Worker progress entries and the prepared discrepancy report.

A read-only comparison with the pre-migration backup covered 35 StockItems, 49 Stocks, seven Worker audit rows, two handovers and eight handover lines. The only difference in those rows was the approved verification on `NET-000033`. All compared serials, applied rates and Saman's archive were preserved. The live demo retains all six handovers and 18 lines from fixture preparation. All six current items have empty earnings references, and the earnings and payment tables are empty. The numbering sequence remains at `38`, with `NET-000039` next and unissued.

The discrepancy DDL and both secondary indexes agree between the confirmed SQL and targeted migration. The live demo has 35 domain tables, the validated constraints and both indexes. The migration is recorded in `iomdms_test` and `iomdms_weekly_stock_demo`. A read-only check of ordinary `iomdms` found neither the table nor the migration ledger entry. Production verification remains gated pending M05, and SCRUM-57 owns financial eligibility and earnings.
