# IOMDMS SCRUM-32 and SCRUM-33 — Worker manufacturing verification

| Attribute             | Value                                                                                     |
| --------------------- | ----------------------------------------------------------------------------------------- |
| Developer             | Avishka Sanduni (D2), Team H                                                              |
| Branch and foundation | `work/avishka` · `7045aba28bab2ae56a084d32d10fdd817c906556`                               |
| SCRUM-32              | M03-T05 · Outside Worker weekly assignment view                                           |
| SCRUM-33              | M03-T06 · Individual item progress and completion                                         |
| Acceptance state      | SCRUM-32 and SCRUM-33 passed independent D2 acceptance. Team integration remains pending. |

## SCRUM-32 · Weekly assignments

The Worker Stock tab opens the authenticated worker's own confirmed items. The current Sri Lanka production week is the default. Monday–Sunday navigation, net-number search, status filters and 20-row pagination keep the list manageable. Assigned, completed and remaining totals apply to the whole Stock. Empty and cancelled headers are excluded. Completed and Verified items and the stored Net Type names remain readable after catalog retirement.

## SCRUM-33 · Five-section reporting

The request sends integer `sections` from 0 to 5 and `expected_progress_percent` from the last loaded item. The server maps the sections to 0%, 20%, 40%, 60%, 80% or 100%. Workers can skip stages or explicitly confirm completion from zero. Section five and the direct completion action use the same write service. Old percentages are shown as stored, and only a later valid stage may replace them.

A stale or backward change is rejected. Identical submissions leave the record and audit trail unchanged, including the first completion time. Verified items are protected. The server records completion with an explicit time-zone offset. Item ownership, number, catalog reference, applied rate, verification and earnings fields are preserved. A progress update and its focused audit entry commit with the parent status, or all roll back.

The parent stays Planned while its items remain Planned. The first real update changes it to In Progress while any item remains unfinished. When the item count equals the planned quantity and all items are Completed or Verified, it becomes Completed. An inconsistent quantity and a cancelled or conflicting terminal parent are protected. Manufacturing completion is distinct from physical collection, verification and payment.

## Authorization, custody and future integration

The list uses a read-only Repeatable Read snapshot. Both routes require a signed-in, verified Outside Worker with an active account and staff record. Reads and writes resolve ownership from the session and the Stock record. The progress route requires `WORKER_MANUFACTURING_PROGRESS_ENABLED=true` in `local` or `testing`. The flag defaults off and production blocks progress even with the flag set. SCRUM-31 exposure is unchanged.

| Method  | Route                                          | Behavior                                                                          |
| ------- | ---------------------------------------------- | --------------------------------------------------------------------------------- |
| `GET`   | `/worker/weekly-stock`                         | Own weekly assignments under the existing Worker middleware                       |
| `PATCH` | `/worker/weekly-stock/items/{itemId}/progress` | Controlled manufacturing update through the same middleware and the progress gate |

A delivery requires an item-level `transferred` outcome on a completed or partial `driver_to_worker` handover for the exact Stock and its owner. The sender must be the assigned Driver, the route approved and the active or completed trip and worker stop visit valid. Transfer time must be within the recorded trip and visit and on the scheduled Sri Lanka date. A partial handover authorizes its transferred lines only. A legitimate `not_transferred` outcome leaves custody unchanged. A successful outbound transfer removes progress access. Contradictions, duplicate transfers, tied transfer times, mismatched relationships, future transfer evidence and later unscoped successful outbound headers block progress. Legacy completed items with missing delivery records remain readable.

Writes use Read Committed with a Stock header lock first, then the Outside Worker serialization lock, staff and account eligibility locks, and the target item's lock. After acquiring those locks, the writer rechecks custody and synchronizes the parent. M05 writers must take the same header and worker locks, lock affected item IDs deterministically, and write all custody headers and item outcomes atomically. Edits or invalidations of route, visit or transfer evidence must follow the same serialization contract for affected Stocks. Uncoordinated SQL writes are outside that guarantee. SCRUM-34 must retain worker completion timestamps and own verification transitions. This implementation does not ship the M05 or verification endpoints. [SCRUM-31 workforce lock contract](../integration/scrum-31-workforce-allocation-contract.md)

## Automated evidence

The full Pest regression passed on verified PostgreSQL `iomdms_test` after the production build. **438 tests passed, 3,138 assertions, zero failures or skips.** The prior baseline was 385 tests and 2,796 assertions. Four new independent PostgreSQL contention cases verified actual blocking PIDs and post-commit behavior for stale lower progress, duplicate completion, different items in one Stock, and a cooperating collection transaction. The collection participant was test-only. Earlier manufacturing suites, including SCRUM-31 concurrency coverage, remained in the regression.

Laravel Pint, PHPStan, TypeScript, Vite Plus formatting and lint, production build and Git whitespace checks passed. The optional `fontaine` optimization notice and plugin timing diagnostic were non-blocking.

After the Clear filters and branded error alert refinements, the focused Worker manufacturing suites passed on verified PostgreSQL `iomdms_test` with **53 tests and 343 assertions**, zero failures or skips. TypeScript, formatting, lint and the production build passed for the UI refinements. An additional Edge check verified that clearing filters restores results, resets pagination and retains the selected production week, including at phone width.

## Authenticated HTTP and browser verification

The benchmark ran serially on loopback against verified PostgreSQL `iomdms_test`, with a real Worker session and CSRF token. One warm-up per group was excluded. Each successful request advanced a separate delivered item from 0% to 40%. Each rejected request targeted a separate undelivered item. Timing covered sending the request through decoding its JSON response. An additional request without a CSRF token returned HTTP 419.

| Scenario                  | Samples | HTTP |       P50 |       P95 |   Maximum | Within five seconds |
| ------------------------- | ------: | ---: | --------: | --------: | --------: | ------------------: |
| Delivered item, 0% to 40% |      20 |  200 | 253.15 ms | 362.09 ms | 364.52 ms |        20/20 (100%) |
| Undelivered item rejected |      20 |  422 | 246.11 ms | 354.75 ms | 357.81 ms |        20/20 (100%) |

The measured success group satisfied the 95% within five seconds proposal target for this local workload. Production throughput remains unmeasured. Database verification found all successful updates and no changes to the rejected items. The benchmark and browser fixtures were removed from `iomdms_test` afterward.

Automated Edge smoke checks passed at **360×800, 390×844, 480×900, 1024×768 and 1280×900**. The verification covered the five section controls, a 0% to 60% update and direct completion from zero. No viewport overflow or browser runtime errors were observed.

## Isolated demo preparation before manual acceptance

The server on port 8019 reported PostgreSQL `iomdms_weekly_stock_demo` on its live connection check. Preparation used a loopback database guard, a fresh custom PostgreSQL backup and a single fixture transaction. Both the backup catalog and full archive decoding passed. Row fingerprints across all 34 application tables matched the pre-change state after excluding only the newly inserted rows.

The existing allocation `bc831392-9dae-46c8-826c-cea1f15dce38` retains all six Planned items at 0%, their applied rates and original numbers. It received one partial handover with five transferred lines and one unsuccessful line. The other 26 Anusha nets and the legacy StockItem were preserved. Saman received two synthetic archive items under **Standard Fishing Net** with historical, non-sequence identifiers. Synthetic delivery staff and routes use ordinary manufacturing names. Totals after preparation were 49 Stocks, 35 StockItems, 2 handovers, 8 handover lines, 17 accounts, 5 Net Types and 0 progress audit entries. The numbering sequence stayed at `last_value=38, is_called=true`. The next available generated identifier is `NET-000039`, inferred without consuming it.

| Worker and production week  | Browser scenario                                                                          |
| --------------------------- | ----------------------------------------------------------------------------------------- |
| Anusha, 7–13 December 2026  | `NET-000033` through `NET-000037` can report progress. `NET-000038` is awaiting delivery. |
| Anusha, 14–20 December 2026 | The preserved assignment contains 26 items, enough to verify pagination.                  |
| Saman, 7–13 December 2026   | Searching for Anusha's `NET-000033` returns no matches.                                   |
| Saman, 16–22 November 2026  | `SF-241019` is Completed and `SF-241020` is Verified. Both are read-only.                 |

## Developer manual acceptance

Avishka Sanduni confirmed **15 of 15 checks passed, with zero failures and zero pending checks**. SCRUM-32 and SCRUM-33 each passed independent D2 acceptance.

| Check | Task                  | Developer-confirmed result                                                    |
| ----- | --------------------- | ----------------------------------------------------------------------------- |
| A01   | SCRUM-32              | PASS · The mobile assignment view showed the correct totals.                  |
| A02   | SCRUM-32              | PASS · Net number search and status filtering worked together.                |
| A03   | SCRUM-32              | PASS · Production week navigation and pagination worked.                      |
| A04   | SCRUM-33              | PASS · The undelivered item offered no progress controls.                     |
| B01   | SCRUM-33              | PASS · The five-section interface fit the mobile screen.                      |
| B02   | SCRUM-33              | PASS · 20% persisted after reloading.                                         |
| B03   | SCRUM-33              | PASS · Progress advanced directly from 20% to 80%.                            |
| B04   | SCRUM-33              | PASS · Dismissing completion preserved 80%.                                   |
| B05   | SCRUM-33              | PASS · Confirming section five completed the net.                             |
| B06   | SCRUM-33              | PASS · Direct completion advanced a net from 0% to 100%.                      |
| C01   | SCRUM-33              | PASS · A stale 20% submission was rejected and the newer 60% remained.        |
| C02   | SCRUM-32              | PASS · The Completed filter displayed both nets completed at that checkpoint. |
| D01   | SCRUM-32              | PASS · Saman could not see Anusha's assigned nets.                            |
| D02   | SCRUM-32 and SCRUM-33 | PASS · Historical Completed and Verified items were read-only.                |
| D03   | SCRUM-32              | PASS · An unauthenticated request redirected to sign-in.                      |

## Final read-only demo inspection

The live server on port 8019 and the read-only PostgreSQL inspection both reported `iomdms_weekly_stock_demo`. The inspection found 6 assigned, 3 completed and 3 remaining. The parent Stock is In Progress. Completion times below are from 7 December 2026 in Sri Lanka time and match their corresponding audit timestamps.

| Net          | Status                     | Progress | Completion time |
| ------------ | -------------------------- | -------: | --------------- |
| `NET-000033` | Completed                  |     100% | 18:21:02        |
| `NET-000034` | Completed                  |     100% | 18:21:21        |
| `NET-000035` | In Progress                |      60% | —               |
| `NET-000036` | Completed                  |     100% | 18:26:36        |
| `NET-000037` | In Progress                |      80% | —               |
| `NET-000038` | Planned, awaiting delivery |       0% | —               |

After the 15 checklist cases, Avishka confirmed two additional intentional manual interactions under Anusha's account. At 18:26:36, `NET-000036` advanced from 0% to Completed at 100%. At 18:26:56, `NET-000037` advanced from 0% to In Progress at 80%. Both interactions appear in the audit history and explain the final batch totals.

All seven audit rows identify Anusha and record the before and after item and parent states. There are no verification or earnings references on the six current items. Comparison with the pre-fixture backup showed all 27 previously existing historical StockItems unchanged, including the legacy item and Anusha's other 26 nets. All original fields outside manufacturing progress, including applied prices, matched on the six current items. Saman's Completed and Verified archive items matched their prepared status, dates and prices. The sequence remained at `last_value=38, is_called=true`. `NET-000039` is the next available number and has no issued item. The inspection made no changes.

The automated tests cover parent completion for a fully delivered assignment, including a batch containing Verified items. Anusha's demo batch contains an undelivered net. Production progress stays gated pending real M05 delivery and collection integration and the SCRUM-34 verification handoff.
