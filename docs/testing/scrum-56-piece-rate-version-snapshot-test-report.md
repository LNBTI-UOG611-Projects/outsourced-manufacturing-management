# SCRUM-56 — Piece-rate revisions and applied-rate protection

Developer Avishka Sanduni (D2) · Branch `work/avishka` · Baseline `2156fa824409eb5cc937120e36bc6d42a2589690`

Planning ID M07-T01, priority P0. [SCRUM-56](https://vismal2004.atlassian.net/browse/SCRUM-56)

## Behavior and contracts

The existing Manager catalog remains the source of the current manufacturing rate. The catalog accepts zero and exact decimal values through LKR 9,999,999,999.99. Existing lifecycle and duplicate-name rules apply. The same verified Manager routes handle creating and editing catalog entries. A rate edit requires the displayed previous value, which is checked against the locked row. Role or eligibility changes are checked for rate writes. The established role-based catalog permission remains in place.

Rate changes take effect at commit. `NetTypeRates` updates the catalog and writes one JSONB record in the same transaction in `iomdms.audit_logs`. Initial establishment has a null previous value. Revisions record the previous and new normalized decimal strings, Net Type UUID, name at recording, authenticated Manager and server timestamp. Equivalent decimal values and name-only or status-only saves do not create rate records. Audit failure rolls the combined edit back.

The Manager catalog shows current LKR prices, an acknowledgement for changes and a paginated Rate history dialog served by GET `/manager/net-types/{netType}/rate-history`. The timeline uses Asia/Colombo. Legacy catalog prices may have no recorded earlier history. The audit history is neither a scheduled pricing facility nor a complete effective-dated catalog.

The existing allocation POST now requires `expected_rates`, a map of the displayed decimal string for every selected Net Type UUID. A changed rate yields HTTP 409 with `status=stale_rates`. Missing or malformed rates yield HTTP 422. The Supervisor can refresh the authoritative options while retaining draft quantities, then reviews and submits explicitly. The server uses the locked catalog values as the applied prices. The estimate is only the precondition.

Allocation uses the established Stock-first order and locks the selected Net Types with `FOR SHARE` in UUID order. Manager revisions use `FOR UPDATE` on the Net Type row and take no Stock or Worker locks. Stale rates are rejected before issuing any net numbers or inserting items. An empty Stock header carries no price reservation. The revised service contract applies to all callers, including fixtures. Advisory alternatives keep their read-only line contract.

The confirmed schema and all migrations are unchanged. Applied-rate preservation is enforced by ordinary application write paths. A privileged database writer can still change stored values. SCRUM-57 must calculate future earnings from the eligible Verified StockItem’s `applied_unit_price`. Verification and mutation gates remain in place. [Allocation integration contract](../integration/scrum-31-workforce-allocation-contract.md)

## Verification results

After the focused corrections, the full regression passed **558 tests and 4,340 assertions**, with zero failures or skips, on verified loopback PostgreSQL `iomdms_test`. The focused piece-rate tests passed 4 tests and 89 assertions. The previous SCRUM-56 checkpoint had 558 tests and 4,339 assertions. The additional assertion verifies that a deactivated Manager receives HTTP 403 from rate history. All 27 prior Distribution contention cases passed, as did 19 allocation contention cases.

Three rate-specific cases used independent PostgreSQL sessions and checked `pg_blocking_pids` before releasing the leading transaction.

| Lock winner                | Observed result                                                                                                                                                    |
| -------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Allocation first           | The Manager waited. Three items received 120.50. The Manager then recorded one revision from 120.50 to 99.95.                                                      |
| Manager first              | Allocation waited and rejected the old estimate after the rate committed. Zero items were created. An explicit retry at 99.95 created three items at the new rate. |
| First of two Manager edits | The other Manager request waited and was rejected using its stale previous value. Only the winning change appeared in the audit history.                           |

A separate PostgreSQL constraint test forced an audit insert to fail and confirmed that name, status and price rolled back. An independent functional transaction confirmed that one stale rate rejects a multi-type allocation with no header, item or sequence changes. Continuation, redispatch and verification preserved the original StockItem prices.

The final technical review changed documentation only. It retains the verified 558-test, 4,340-assertion regression without rerunning Pest. The three controlled HTTP repetitions added 240 authenticated requests with status and business-state verification. Pint, PHPStan, TypeScript, Vite Plus lint, the production build, changed-file formatting and Git whitespace checks were run again. The repository-wide format check still reports the existing SCRUM-46/47 report. Its committed contents are unchanged. The installed runtime uses PHP 8.4.27, Laravel 13.40.0, Inertia Laravel 3.7.0 and React 19.3.1.

### Authenticated local HTTP benchmark

Twenty authenticated sessions used separate loopback PHP processes. Server timestamps showed 20 overlapping requests. The synthetic dataset contained 42 Stock headers, 42 Net Types, 63 audit rows at the initial read and 83 after the rate changes. The successful allocation wave generated 800 items. Each allocation or stale rejection requested 40 items.

| Operation                         | HTTP | Samples |         P50 |         P95 |     Maximum |
| --------------------------------- | ---: | ------: | ----------: | ----------: | ----------: |
| Rate history                      |  200 |      20 | 3,155.78 ms | 3,406.00 ms | 3,432.55 ms |
| Successful catalog update         |  302 |      20 | 2,705.53 ms | 3,009.35 ms | 3,029.26 ms |
| Current-price allocation          |  201 |      20 | 3,165.23 ms | 3,550.92 ms | 3,581.71 ms |
| Stale estimate rejection          |  409 |      20 | 2,658.14 ms | 2,949.12 ms | 2,981.90 ms |
| Warm-up follow-up, history wave 1 |  200 |      20 | 3,233.34 ms | 3,456.26 ms | 3,479.21 ms |
| Warm-up follow-up, history wave 2 |  200 |      20 | 2,783.68 ms | 3,076.59 ms | 3,091.88 ms |

All successful allocations met the five-second target for this local workload. All updates and stale rejections completed within the adopted five-second engineering target. Rate history missed the three-second read target in all three runs, including both warmed waves. Six of 20 initial reads and 21 of 40 warmed reads finished within three seconds. Production-scale latency was not measured. The temporary fixtures were removed from `iomdms_test`.

#### Rate history investigation

History filters the audit table by entity type, Net Type ID and the two rate actions. It orders by timestamp and then audit UUID in descending order. Simple pagination fetches 21 rows to display 20 without a count query. One left join resolves actors by primary key. The response exposes only the action, timestamp, actor display name, previous and current amounts, plus paginator metadata. The demo's existing audit indexes cover the primary key and actor. The exact bounded query scanned 52 audit rows, matched two, sorted those results and joined the actor by primary key. PostgreSQL reported 0.426 ms planning and 0.175 ms execution. This is evidence for the representative dataset and does not establish performance for a much larger audit table.

An instrumented pre-change run recorded a median 3,498.52 ms server interval, 930.48 ms of elapsed Laravel query time and about 2,572 ms outside query calls under load. Initial autoload and application construction before handling the request took a median 569.43 ms. The request used cookie sessions, with no database session query. Its four queries loaded the signed-in user, the bound Net Type, the signed-in user again for authorization and the bounded audit result. The first query took about 894 ms in the client and can include opening the database connection. The repeat authorization query and audit query took about 3 ms and 13 ms respectively. The SQL plan and request timings point to substantial time in PHP startup, request handling and client-side database work under local process contention. The instrumentation does not isolate exact CPU scheduling or middleware costs.

The history read now checks the request's authenticated user's Manager role, active account state and verified email once, using the user retrieved by the web guard. Rate writes still recheck authorization under a shared database lock. The audit query and JSON response retain their previous behavior.

#### Revised HTTP benchmark

The first post-change run used the same fixture and process setup, with authentication before measurement and 20 observed overlapping requests. There were 20 samples per wave, and the same four operations and HTTP statuses were verified.

| Operation                 | HTTP |         P50 |         P95 |     Maximum | Previous P95 |
| ------------------------- | ---: | ----------: | ----------: | ----------: | -----------: |
| Rate history              |  200 | 2,709.93 ms | 3,099.19 ms | 3,119.76 ms |  3,406.00 ms |
| Successful catalog update |  302 | 3,691.27 ms | 4,070.34 ms | 4,090.92 ms |  3,009.35 ms |
| Current-price allocation  |  201 | 3,305.28 ms | 3,639.10 ms | 3,752.56 ms |  3,550.92 ms |
| Stale estimate rejection  |  409 | 4,370.95 ms | 4,952.12 ms | 4,986.04 ms |  2,949.12 ms |

All 80 requests completed within five seconds. The first revised history wave improved by 307 ms at P95 and 18 of 20 reads finished within three seconds. Its P95 was 99.19 ms above target. Allocation P95 increased by 88 ms. Both update and stale-rejection P95s were materially higher in this repeat. The SQL and transaction steps for those writes are the same, and the run overlapped the read-only Edge checks. The timings alone do not establish a code regression or confirm equivalent write latency.

The same HTTP workload was repeated after the demo browser checks ended. It again observed 20 concurrent requests and used 20 samples per operation. All 80 finished within five seconds. Every history request finished within three seconds in this repeat. Compared with the baseline, update and successful allocation P95 improved. Stale rejection remained about 380 ms slower at P95. The repeat shows meaningful run-to-run variation, and stale-rejection latency remains a follow-up for a representative deployment. The isolated benchmark records were cleaned up after each run.

| Operation                 | HTTP |         P50 |         P95 |     Maximum |
| ------------------------- | ---: | ----------: | ----------: | ----------: |
| Rate history              |  200 | 2,136.25 ms | 2,337.42 ms | 2,337.90 ms |
| Successful catalog update |  302 | 2,368.64 ms | 2,648.80 ms | 2,650.04 ms |
| Current-price allocation  |  201 | 2,843.47 ms | 3,320.12 ms | 3,355.23 ms |
| Stale estimate rejection  |  409 | 3,080.83 ms | 3,329.57 ms | 3,365.36 ms |

The instrumented history-only comparison used the same fixture volumes, PHP listeners, request timing hooks and warm-up procedure before and after the change. Each run warmed the endpoint with 20 staggered authenticated GETs in groups of four, then measured two waves of 20 requests with 20 observed overlapping. Every request returned HTTP 200.

| Instrumented wave |         P50 |         P95 |     Maximum | Within three seconds |
| ----------------- | ----------: | ----------: | ----------: | -------------------: |
| Before, wave 1    | 4,812.50 ms | 5,150.65 ms | 5,151.12 ms |                 0/20 |
| Before, wave 2    | 3,016.49 ms | 3,315.87 ms | 3,356.61 ms |                 9/20 |
| After, wave 1     | 2,214.78 ms | 2,435.02 ms | 2,439.65 ms |                20/20 |
| After, wave 2     | 2,175.65 ms | 2,433.32 ms | 2,437.50 ms |                20/20 |

The profiled query count dropped from four to three per request. The post-change medians were 2,143.50 ms in the server, 454.44 ms in Laravel query calls and 230.31 ms in initial PHP and application setup. Setup and connection timing also varied between runs, so the latency improvement cannot be attributed solely to the removed query. Both warmed post-change waves met the target. The first post-change wave from the mixed workload missed it, so the three-second target is not consistently verified. No index or cache was added.

### Final controlled performance investigation

The final review reran three independent repetitions on verified loopback PostgreSQL 18.3 `iomdms_test`. Each created a fresh copy of the same 42 Stock headers, 42 Net Types and 63 starting rate audit rows. Each run used 20 loopback PHP development listeners, cookie sessions and one authenticated Manager and Supervisor per listener. After login, all 20 sessions made one history GET and one allocation-form GET in groups of four. The benchmark then ran history, update, successful allocation and stale rejection in that order. The allocations generated 800 items and the updates brought the audit count to 83. Each wave sent 20 requests and server timestamps confirmed 20 overlapping. Measured durations include the response body and are in milliseconds.

The final repetitions all used the same warm-up, fixture sizes and instrumentation. The original mixed benchmark warmed through login alone. The final benchmark added route warm-up, per-request timing, a separate PostgreSQL wait sampler, and a read-only sequence and count check between successful and stale allocation waves. The final runs did not overlap browser or quality checks. These differences limit causal comparisons with the older results.

| Run | Operation            | HTTP status × count | Peak overlap | SQL queries per request |      P50 |      P95 |      Max | Original P95 |
| --- | -------------------- | ------------------- | -----------: | ----------------------: | -------: | -------: | -------: | -----------: |
| 1   | Rate history         | 200 × 20            |           20 |                       3 |   943.78 | 1,043.01 | 1,055.92 |     3,406.00 |
| 1   | Catalog update       | 302 × 20            |           20 |                       6 |   999.97 | 1,087.94 | 1,094.45 |     3,009.35 |
| 1   | 40-item allocation   | 201 × 20            |           20 |                      23 | 1,081.68 | 1,205.72 | 1,217.84 |     3,550.92 |
| 1   | Stale-rate rejection | 409 × 20            |           20 |                      18 | 1,068.52 | 1,132.95 | 1,175.57 |     2,949.12 |
| 2   | Rate history         | 200 × 20            |           20 |                       3 |   973.58 | 1,104.32 | 1,116.52 |     3,406.00 |
| 2   | Catalog update       | 302 × 20            |           20 |                       6 | 1,073.67 | 1,168.54 | 1,169.36 |     3,009.35 |
| 2   | 40-item allocation   | 201 × 20            |           20 |                      23 | 1,165.33 | 1,279.61 | 1,283.51 |     3,550.92 |
| 2   | Stale-rate rejection | 409 × 20            |           20 |                      18 | 1,125.11 | 1,244.56 | 1,252.88 |     2,949.12 |
| 3   | Rate history         | 200 × 20            |           20 |                       3 | 1,049.09 | 1,166.01 | 1,191.89 |     3,406.00 |
| 3   | Catalog update       | 302 × 20            |           20 |                       6 | 1,175.84 | 1,268.15 | 1,281.49 |     3,009.35 |
| 3   | 40-item allocation   | 201 × 20            |           20 |                      23 | 1,220.07 | 1,386.48 | 1,387.00 |     3,550.92 |
| 3   | Stale-rate rejection | 409 × 20            |           20 |                      18 | 1,183.74 | 1,308.35 | 1,318.28 |     2,949.12 |

| Operation            | Full Laravel boot median range | Route matched to authenticated median range | PDO connect median range | SQL time after connect median range | Transaction median range |
| -------------------- | -----------------------------: | ------------------------------------------: | -----------------------: | ----------------------------------: | -----------------------: |
| Rate history         |                        500–597 |                                     287–342 |                  221–261 |                               12–14 |                        — |
| Catalog update       |                        516–627 |                                     268–402 |                  193–257 |                               12–38 |                    14–16 |
| 40-item allocation   |                        511–572 |                                     322–377 |                  253–301 |                               52–72 |                    61–71 |
| Stale-rate rejection |                        519–574 |                                     313–369 |                  237–296 |                               42–54 |                    45–60 |

PHP autoload and application construction took a median 110–137 ms across waves, within the boot intervals shown above. Route-to-auth includes PDO setup, the user lookup, and middleware between the route match and authenticated-user event. It is not an isolated session timer. Query timing used Laravel's query events after explicitly establishing the PDO connection at the point of first use. Timings are elapsed intervals and include time lost to scheduling. The ranges overlap and should not be added.

The eight-logical-CPU Windows host averaged 96–100% utilization during the measured waves. Free memory at wave boundaries was 1.50–1.64 GiB out of 7.78 GiB. Peak PHP allocation was 26 MiB per request. Startup and connection time were much larger than SQL execution, and the history plan independently measured 0.175 ms of database execution. The investigation did not measure paging, per-process scheduler delay or the isolated cost of session middleware. These measurements indicate a CPU-saturated local process-per-listener workload with substantial boot and connection costs. They cannot establish the precise cause of each older outlier.

For stale rejection, the combined elapsed time for lock-taking statements had medians of 14.97–20.05 ms, including execution and any waiting. A PostgreSQL sampler polled tagged connections with a 50 ms interval between polls. It saw no `Lock` wait event during any of the 55 polls covering the three stale waves, or during the sampled update and allocation waves. The observer became available after the first history wave of each repetition. Short waits between samples could pass unobserved. The existing dedicated blocking tests remain the evidence that intentionally competing edits and allocations serialize correctly.

The stale path performs authorization, Stock and assignment checks, then compares the submitted price while the selected catalog rows are locked. Rejection precedes the allocation validator, sequence issue and StockItem row generation. All 60 stale requests returned HTTP 409, with zero sequence queries and zero item inserts. The sequence state, 800 item rows and 83 rate audit records were unchanged across each stale wave. By comparison, all 60 successful allocations reached sequence issue and item insertion. Fixture rows were removed after every run. The isolated test sequence advanced for successful allocations only.

**Performance verdict.** Every operation met its P95 target in all three controlled local repetitions. The older 3,099 ms history miss and slower stale waves remain part of the record. Stale P95 was below the original 2,949 ms in all final runs, and the earlier slowdown was not reproduced. Neither the SQL timing nor the lock evidence supports a further application change. Defer deployment-level latency and sustained or contending workload tests to final team integration, with a representative worker configuration and data volume.

### Browser checks

Headless Edge verified the Manager catalog and LKR history, the forward-only acknowledgement, tablet width at 820 px, and the office phone restriction at 390 px. The Supervisor allocation form started at 125.50 in a separate authenticated session. An actual Manager update to 150.00 produced stale rejection, an explicit refresh retained quantity 40, and a new confirmation applied 150.00. A read-only Edge inspection on the demo also confirmed the legacy empty state and Dilshan’s recorded establishment. No runtime exceptions were captured. Viewports were emulated.

The developer observed low contrast in the Rate history title and legacy empty message. The shared dialog mounts in a portal under the document body. The feature already supplied a white surface, but the application shell scoped its palette variables without setting inherited text color. The two elements inherited the document foreground, almost white under the dark root theme. The feature dialog now sets the shell's dark text color explicitly, uses navy for the title and close control, and uses a light ash surface with dark text for the empty state. The close control has a 40 px target and a navy keyboard focus ring. The shared dialog and global styles are unchanged.

The focused read-only Edge verification passed all eight combinations of populated and empty history, 1440 px desktop and 820 px tablet, and light and dark root styling. Both history rows rendered for Coastal Trawl Net and the Standard Fishing Net notice rendered without any synthetic revisions. The dialogs fit inside every viewport. Edge's computed colors gave contrast ratios of 15.71:1 for the title, revision amounts and close icon, 15.53:1 for the empty message and 5.02:1 for the notice and actor/timestamp text. All tested text exceeded the WCAG AA 4.5:1 threshold for normal text. The close control also exceeded 3:1 and showed its navy focus ring in keyboard mode. No runtime exceptions or demo business writes occurred. Eight captures named `iomdms-s56-history-<width>-<theme>-<state>.png` are in the local temporary folder.

## Isolated demo

The demo was verified at 127.0.0.1:8019 in Laravel local mode with all four mutation flags enabled. The verified PostgreSQL custom backup was written outside the repository as `iomdms_weekly_stock_demo-before-piece-rates-20261209-154207.dump` (122,479 bytes, SHA-256 `d3a2821e1f3085249fec758e578eea15b00c0f63a8ea63a2759b31688c80c633`). Its archive listing and complete decode passed.

The database used 35 domain tables. Before creating fixtures, it contained 55 Stocks, 55 StockItems, 23 handovers, 52 transfer lines, three discrepancies and 50 audit records. The fixture transaction matched fingerprints for all **401 pre-existing rows** across all 35 tables. It added one synthetic Manager, one Worker with a qualification, one catalog entry and its establishment audit, two Stock headers and one StockItem. Before guided testing, the demo held 57 Stocks, 56 StockItems and 51 audit records. Historical custody, discrepancy and original applied-rate evidence remains intact. The finance tables were empty. No historical catalog rate was changed.

| Fixture             | Starting value and link                                                                                                                                                            |
| ------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Coastal Trawl Net   | LKR 125.50, ID `01a25a4e-09ad-73d5-ab26-920c38630ca3`. [Manager catalog](http://127.0.0.1:8019/manager/net-types?search=Coastal+Trawl+Net)                                         |
| Initial allocation  | NET-000055, LKR 125.50, Shalini Fernando, week 7–13 December 2026. [Initial StockItems](http://127.0.0.1:8019/supervisor/weekly-stock/01a25a4e-09d0-7058-a216-4cff206adc94/items)  |
| Empty Stock         | One planned item, Shalini Fernando, week 14–20 December 2026. [Supervisor allocation](http://127.0.0.1:8019/supervisor/weekly-stock/01a25a4e-09d3-73b7-ace1-2206a9610f58/allocate) |
| Legacy catalog item | Standard Fishing Net, original rate and history left intact. [Manager catalog](http://127.0.0.1:8019/manager/net-types?search=Standard+Fishing+Net)                                |

Fixture preparation stopped at NET-000055. The guided checks subsequently updated the catalog and generated NET-000056.

Authenticated demo reads returned HTTP 200 for Dilshan’s filtered catalog and Avishka’s empty allocation form. The establishment audit was recorded by Dilshan Perera at 15:46:33.458216 on 9 December 2026, Asia/Colombo. It has no previous value. Standard Fishing Net has zero rate audit records.

## Guided manual acceptance

The developer confirmed **20/20 guided manual passes**. This includes all 17 original functional checks (Stage A 3/3, B 6/6, C 6/6 and D 2/2) and all three targeted dialog reacceptance checks. The original checklist below is retained as a cross-reference.

### A · Manager catalog and history

1. As Dilshan, open Coastal Trawl Net. Confirm LKR 125.50 and an initial history entry naming Dilshan and recording no previous price. Open Standard Fishing Net and check the legacy message.
2. Attempt an invalid price such as `150.001`. Expect validation and no recorded revision. Leave the catalog at 125.50.
3. As Avishka in a separate session, open the empty Stock and select Coastal Trawl Net with quantity one. Confirm a 125.50 estimate and leave the page open. Open the initial StockItems in another tab to confirm its rate.
4. As Dilshan, change the catalog to 150.00 once. Accept the forward-only acknowledgement and save. Confirm one revision from 125.50 to 150.00 with the correct actor and Asia/Colombo time.
5. Save the same normalized amount again and confirm the number of history entries stays unchanged.

### B · Stale-price recovery and applied rates

6. As Avishka, submit using the allocation page left open at 125.50. Confirm the stale-rate message and that the Stock has no generated items.
7. Use **Refresh allocation options**. Confirm quantity one remains and the new estimate is 150.00.
8. Review and confirm explicitly. Verify NET-000056 carries the rate 150.00, while NET-000055 still carries 125.50.

### C · Authorization and preservation

9. As Avishka, try to open the Manager catalog and confirm access is denied. Inspect the accepted custody history and rates as usual.
10. Inspect catalog and allocation flows at desktop and tablet widths. Confirm their controls remain usable and the existing office phone restriction applies.

### Guided results and cross-reference

| Check | Developer-confirmed result                                                                       | Original check           |
| ----- | ------------------------------------------------------------------------------------------------ | ------------------------ |
| A01   | Verified local demo database, no config cache and all four mutation flags enabled                | Environment prerequisite |
| A02   | NET-000055 showed Coastal Trawl Net, Shalini Fernando, week of 7 December and applied LKR 125.50 | 3 and 8                  |
| A03   | Unsubmitted week-of-14-December allocation for one item showed LKR 125.50                        | 3                        |
| B01   | Manager opened the Net Types catalog                                                             | 1                        |
| B02   | Initial history showed LKR 125.50, Dilshan Perera, and 15:46 on 9 December                       | 1                        |
| B03   | Negative `-50.00` and excessive precision `125.555` showed validation errors                     | 2                        |
| B04   | Manager saved LKR 150.00                                                                         | 4                        |
| B05   | History showed the LKR 125.50 to LKR 150.00 revision, Dilshan Perera and 16:09 on 9 December     | 4                        |
| B06   | Unchanged-price save left exactly two history entries                                            | 5                        |
| C01   | Submitted the stale LKR 125.50 estimate                                                          | 6                        |
| C02   | Stale warning appeared, review was disabled, and no items were generated automatically           | 6                        |
| C03   | Refresh retained the selected Net Type and quantity one                                          | 7                        |
| C04   | Refreshed estimate was LKR 150.00, with zero allocated and capacity remaining of 12              | 7                        |
| C05   | Explicit confirmation produced NET-000056 at LKR 150.00                                          | 8                        |
| C06   | NET-000055 retained LKR 125.50                                                                   | 8                        |
| D01   | Direct Supervisor access to the Manager catalog returned HTTP 403                                | 9                        |
| D02   | Standard Fishing Net showed the legacy limitation with empty history                             | 1                        |

The original 17 results are developer confirmations. The original responsive check (10) is also covered by Edge automation. The custody preservation portion of original check 9 was confirmed by the read-only backup comparison.

### Targeted dialog reacceptance

| Check | Result                                                                                        | Evidence                                       |
| ----- | --------------------------------------------------------------------------------------------- | ---------------------------------------------- |
| R01   | PASS. Coastal Trawl Net history is readable and both rate entries remain visible.             | Developer confirmation with screenshot support |
| R02   | PASS. Standard Fishing Net displays a readable title, close button and empty-history message. | Developer confirmation with screenshot support |
| R03   | PASS. Keyboard focus, keyboard dismissal and tablet layout passed.                            | Explicit developer confirmation                |

### Final read-only inspection

The live application on port 8019 returned `iomdms_weekly_stock_demo` from a PostgreSQL read-only transaction, with Laravel in local mode, config caching disabled and all four mutation flags effective. Coastal Trawl Net is active at LKR 150.00. Both recorded actions name Dilshan Perera. Timestamps below use Asia/Colombo on 9 December 2026. [Live demo connection check](http://127.0.0.1:8019/__weekly_stock_demo/connection)

| Audit ID                               | Action                   | Recorded at     | Previous | New    |
| -------------------------------------- | ------------------------ | --------------- | -------- | ------ |
| `7ea0e20f-01f5-4513-9e42-0ffd79c0ab22` | `piece_rate_established` | 15:46:33.458216 | null     | 125.50 |
| `df61f4de-9e27-4f70-8443-d3c937dff8b1` | `piece_rate_revised`     | 16:09:42.634679 | 125.50   | 150.00 |

Shalini Fernando's NET-000055 (week of 7 December) retains LKR 125.50, and NET-000056 (week of 14 December) snapshots LKR 150.00. Both are Planned at 0%. Standard Fishing Net has zero rate audit entries. Exactly one new revision and one new allocation followed fixture preparation. There are no additional rate audits or StockItems from the invalid prices, unchanged save or stale submission. The full regression covers stale rejection before sequence use.

All 401 original rows across 35 domain tables matched the verified pre-fixture backup. The schema matched as well. Fixture additions account for two system users, two staff records, one Manager, one Outside Worker, one qualification, one Net Type, its establishment audit, two Stocks and NET-000055. The two guided additions are the revision audit and NET-000056. Final counts are 57 Stocks, 57 StockItems, 23 handovers, 52 transfer lines, three discrepancies and 52 total audit records. Worker and Driver earnings and payment tables are empty. The sequence reports `last_value=56` and `is_called=true`. NET-000057 is unissued and next. No demo write or sequence call was made during reinspection.

The final technical review reverified the backup SHA-256 and repeated the complete PostgreSQL row comparison. The same 401 rows matched across 35 tables, with the same fixture and guided additions and no altered or missing baseline rows. The live connection endpoint on port 8019 again confirmed local mode, an uncached configuration and all four effective mutation flags. The accepted custody, discrepancy, verification and historical price evidence was preserved.

## Changed files and checkpoint

- Domain and routes · `app/Manufacturing/PieceRate.php`, `app/Manufacturing/NetTypeRates.php`, `app/Manufacturing/GenerateStockItems.php`, `app/Http/Controllers/Manufacturing/NetTypeController.php`, `app/Http/Controllers/Manufacturing/WeeklyStockController.php`, `app/Http/Requests/Manufacturing/SaveNetTypeRequest.php`, `app/Http/Requests/Manufacturing/AllocateWeeklyStockRequest.php`, `routes/web.php`.
- UI · `resources/js/lib/weekly-stock-allocation.ts`, `resources/js/pages/manager/net-types/index.tsx`, `resources/js/pages/manager/net-types/rate-history-dialog.tsx`, `resources/js/pages/supervisor/weekly-stock/allocate.tsx`, `resources/js/pages/supervisor/weekly-stock/items.tsx`.
- Tests · `tests/Feature/Distribution/StockCollectionReceiptTest.php`, `tests/Feature/Manufacturing/NetTypeManagementTest.php`, `tests/Feature/Manufacturing/NetTypeNameIntegrityTest.php`, `tests/Feature/Manufacturing/PieceRateTest.php`, `tests/Feature/Manufacturing/StockAllocationConcurrencyTest.php`, `tests/Feature/Manufacturing/StockAllocationRoutesTest.php`, `tests/Feature/Manufacturing/StockAllocationTest.php`, `tests/Support/StockAllocationParticipant.php`, `tests/Support/StockItemFixtures.php`.
- Documentation · `docs/integration/scrum-31-workforce-allocation-contract.md` and this report.

All 20 guided manual checks are complete. No further targeted manual checks are required for the accepted implementation. The read-only links remain available for reference. Open each catalog as the Manager and select **Rate history**.

- [Coastal Trawl Net, populated history](http://127.0.0.1:8019/manager/net-types?search=Coastal+Trawl+Net)
- [Standard Fishing Net, empty history](http://127.0.0.1:8019/manager/net-types?search=Standard+Fishing+Net)

**Final technical acceptance verdict.** Ready for developer technical review, with local latency targets met in the three controlled repetitions and deployment performance deferred to team integration. Long audit histories and deployment-grade throughput remain unmeasured. Application write paths preserve the price snapshot. Privileged SQL writes can still alter stored data, and older audit history remains limited to what the system recorded. SCRUM-57 must use the eligible Verified StockItem's `applied_unit_price` when calculating earnings. Earnings workflows remain outside this change.
