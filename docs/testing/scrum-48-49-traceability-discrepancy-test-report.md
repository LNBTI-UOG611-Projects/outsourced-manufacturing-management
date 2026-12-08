# SCRUM-48 and SCRUM-49 — Stock traceability and discrepancy investigation

Developer Avishka Sanduni (D2) · Branch `work/avishka` · Baseline `95575efee0add95725d94a65e8466e1700e91494`

## Scope and permissions

The project proposal calls for traceable handovers and evidence to investigate missing or incorrect stock. Failed attempts inform investigation and do not determine fault. The approved Supervisor authority, weekly collection exceptions, same-Worker continuation and company-wide Manager monitoring are project refinements. This change adds a shared Stock History workspace and extends the established production detail. [SCRUM-48](https://vismal2004.atlassian.net/browse/SCRUM-48) · [SCRUM-49](https://vismal2004.atlassian.net/browse/SCRUM-49)

| Route                                                    | Access                                                                    |
| -------------------------------------------------------- | ------------------------------------------------------------------------- |
| GET `/supervisor/stock-history`                          | Verified, active Supervisor with an unambiguous current zone              |
| GET `/manager/stock-history`                             | Verified, active Manager with a valid staff profile                       |
| GET `/{supervisor or manager}/production/items/{itemId}` | Existing scoped production detail with the new paginated custody timeline |

Supervisor results use the Worker’s current zone. Direct access to another zone’s item returns 404. Missing or conflicting zone authority returns 403. Manager access spans all zones and is read-only. Driver, Worker and Admin have no new history access. The recorded parties in valid legacy events remain historical facts, even if their authorized zones change.

## Search and timeline

- Net number, Worker, Net Type and assigned Driver use case-insensitive substring matching. Supplying the full net number finds the net when it is the only match.
- Production week filters the Stock’s Monday date. The handover date range filters actual event dates in Asia/Colombo, inclusive at both ends. Manufacturing status, authoritative custody and discrepancies describe the current item.
- Direction, line outcome, Driver, assignment and event dates must match the same attempted line. An unattempted item creates no event. Stock and assignment links scope the search and can be cleared.
- Open and resolved filters mean at least one issue of that status. An item with both appears in both filters. None means zero recorded discrepancies.
- Results use a stable item ID order, 20 per page. Most searches page in SQL and interpret custody for only the page. A custody filter scans SQL-filtered candidates in blocks of 200 to calculate an accurate total and page without retaining all results.
- The item timeline shows 20 attempts at a time ordered by saved timestamp and handover ID. A UUID breaks ties for display and does not establish physical order. Current cycle is shown when the evidence can support it. Use the production detail to open custody evidence alongside existing discrepancy records and verification status.
- Each timeline row separates the item outcome from the overall handover status. Only validated structured evidence supplies the historical manufacturing values and classification. Legacy rows can lack a snapshot or a reliably identified recording actor. Inconsistent evidence is flagged and unvalidated reasons and snapshots are omitted. The UI exposes allowlisted business evidence and references. The role policy does not imply a full historical zone snapshot.
- The distribution selector includes the Driver’s name. Supervisors and Managers can open history from assignments, outstanding custody, selected Stocks and individual nets. The operational workspace still shows at most twenty recent handovers.

## Discrepancies and data integrity

The existing SCRUM-34 report and resolution actions, categories, authorization, validation and audit replay remain in use. Open discrepancies block verification. Recovery can still proceed under normal custody rules. Resolving one issue removes only its own block, and later retries do not resolve issues automatically. Separate verification still requires valid completed manufacturing and current qualifying company receipt. The application never infers employee fault, changes transfer evidence, creates earnings or issues payments from these actions.

The 35-table schema and both read/write lock contracts are unchanged. All history reads use the established read-only Repeatable Read snapshot. The new independent PostgreSQL case used an actual receipt writer and a separate history reader. The reader saw the previously committed Driver custody and timeline while the new receipt was uncommitted, and both reads inside its snapshot agreed after the receipt committed. A fresh snapshot saw company custody and the new line. The harness observed the session coordination barrier through PostgreSQL and uses that barrier only to control timing. Established contention tests still verify actual writer blocking.

## Technical verification

The guarded PostgreSQL suite passed **553 tests and 4,233 assertions**, with zero failures or skips, from 546 tests and 4,023 assertions. The Distribution suite now includes 27 independent PostgreSQL cases, 26 retained and one new history snapshot case. Existing manufacturing contention coverage includes report versus verification, resolution versus verification and conflicting resolutions. The integrated coverage allocates through the real application service, transfers through authorized operations, retries a partial collection, resolves two independently blocking issues, verifies separately, and confirms financial tables stay empty. The continuation test proves that subsequent completion does not rewrite earlier snapshots or reuse the earlier receipt. Resolution after contradictory evidence leaves verification blocked.

Pint, PHPStan, TypeScript, Vite Plus lint, formatting on the changed frontend files and the production build passed. Repository-wide formatting flagged the already accepted SCRUM-46/47 report on the baseline. That report’s contents were preserved.

### Authenticated HTTP performance and PostgreSQL plan

Twenty authenticated local sessions used separate PHP listeners and reached 20 overlapping HTTP requests. The guarded test database contained 21 Stocks, 630 items, 148 handovers, 1,408 item lines, 42 discrepancies and 337 audit rows. Test history included multiple cycles and unsuccessful attempts. Timings span request dispatch through response-body processing.

| Endpoint                               | HTTP | Samples |         P50 |         P95 |     Maximum |
| -------------------------------------- | ---: | ------: | ----------: | ----------: | ----------: |
| Supervisor historical event search     |  200 |      20 | 1,296.60 ms | 1,516.47 ms | 1,731.60 ms |
| Manager company-wide custody search    |  200 |      20 | 1,361.85 ms | 2,094.24 ms | 2,546.21 ms |
| Production detail and custody timeline |  200 |      40 | 1,240.95 ms | 1,342.73 ms | 1,348.98 ms |
| Open-discrepancy search                |  200 |      40 | 1,235.20 ms | 1,315.30 ms | 1,326.00 ms |
| Out-of-zone item detail                |  404 |      20 |   562.55 ms |   618.05 ms |   631.95 ms |

All 120 successful reads met the proposal’s three-second target in this local workload. All 20 out-of-zone requests returned the expected 404. Repeated `EXPLAIN (ANALYZE, BUFFERS)` probes of the timeline page query took 2.026–30.662 ms. PostgreSQL used existing handover, transfer-line and participant indexes and scanned the small audit table. This workload does not justify an index migration. The fixture cleanup left zero test Stocks. Production-scale latency remains unmeasured.

### Browser

Headless Edge verified Supervisor search at 1,440 px, pagination and return-to-search filter retention, long timeline paging, both open and resolved discrepancies, and required fields in the existing report and resolution dialogs. At an 820 px tablet viewport the history fit the page width and the long detail scrolled normally. Manager search and read-only discrepancy details passed at 1,280 px. The office phone restriction appeared at 390 px. No runtime exceptions were captured. These were emulated viewports.

## Isolated demo preparation checkpoint

Verified the localhost process on port 8019 and PostgreSQL `iomdms_weekly_stock_demo`. The demo uses the corrected launcher with all four local mutation flags. The read-only inspection found **55 Stocks, 55 StockItems, 23 handovers, 52 lines, 47 audit rows and two discrepancies**. All 328 pre-SCRUM-46/47 domain rows and the schema match the existing verified backup. No new demo data was needed. The live sequence remains at 54, called, with NET-000055 unissued. The finance tables remain empty.

NET-000051 remains Verified with the company. NET-000052 remains at 100% with Kavindi, and the prior collection and receipt each still record 40%. NET-000053 still retains the unsuccessful collection and receipt attempts and the successful retries. NET-000054 remains an unused company return with no Worker delivery or collection. Suresh’s and Kasun’s visits remain Completed, with no outstanding custody and their route assignments still In Progress. Nuwan’s five previously recorded nets and Chaminda’s NET-000050 remain with their original Drivers.

Initially, NET-000036 had two resolved discrepancies and was eligible for separate verification. It was selected for the guided investigation.

Authenticated demo reads returned HTTP 200 and the correct NET-000052 history for Avishka. Vismal’s scoped search returned zero items and the same direct item URL returned HTTP 404. Avishka’s detail for NET-000036 returned two resolved issues and no verification block.

| Net        | Item ID                                | Supervisor detail                                                                                                                        |
| ---------- | -------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------- |
| NET-000036 | `1c51afd4-9282-4146-8820-07542409312c` | [Investigation and verification evidence](http://127.0.0.1:8019/supervisor/production/items/1c51afd4-9282-4146-8820-07542409312c)        |
| NET-000051 | `a92f6559-a729-4e1a-9bcb-b469ce9959ea` | [Verified historical transfer](http://127.0.0.1:8019/supervisor/production/items/a92f6559-a729-4e1a-9bcb-b469ce9959ea#custody-history)   |
| NET-000052 | `6775d5ba-edd2-4df0-ac32-2e9d11460d1a` | [Continuation and 40% snapshots](http://127.0.0.1:8019/supervisor/production/items/6775d5ba-edd2-4df0-ac32-2e9d11460d1a#custody-history) |
| NET-000053 | `3ab7e802-7c84-4d00-b40d-71aeec86e8b2` | [Failed attempts and retries](http://127.0.0.1:8019/supervisor/production/items/3ab7e802-7c84-4d00-b40d-71aeec86e8b2#custody-history)    |
| NET-000054 | `8b4f1608-f319-43a4-9d2f-ff930ff5a7d8` | [Unused return](http://127.0.0.1:8019/supervisor/production/items/8b4f1608-f319-43a4-9d2f-ff930ff5a7d8#custody-history)                  |

Use the existing local demo accounts for Avishka (`avishka@example.com`), Vismal (`vismal@example.com`) and the Manager (`weekly.manager@example.com`). [Supervisor history](http://127.0.0.1:8019/supervisor/stock-history) · [Manager history](http://127.0.0.1:8019/manager/stock-history) · [Demo database verification](http://127.0.0.1:8019/__weekly_stock_demo/connection)

## Final guided manual acceptance

**18/18 developer-confirmed guided checks passed.** Screenshots were unavailable during final review. The reviewer separately reproduced search results and inspected stored evidence. Blank-field feedback and the observed UI controls are developer-confirmed.

| Stage                            | Result | Confirmed checks                                                                                                                                                                                                                                                                                                                                                                      |
| -------------------------------- | -----: | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| A · History and search           |    6/6 | A01 verified the demo and flags. A02 opened the Supervisor list with 49 Colombo nets and 20 items per page. A03 found NET-000052 by exact number. A04 inspected its custody cycles and preserved 40% snapshots at 100% current progress. A05 combined Worker, week, manufacturing status and current custody. A06 checked page ranges 1–20, 21–40 and 41–49 of 49.                    |
| B · Historical transfers         |    3/3 | B01 inspected NET-000053’s failed attempts and successful retries, with no line at 16:33. B02 inspected NET-000054’s two physical transfers without Worker delivery or collection. B03 combined Worker to Driver with Not transferred, yielding one match for NET-000053 and zero for NET-000052.                                                                                     |
| C · Discrepancy investigation    |    5/5 | C01 confirmed NET-000036 was Completed at 100%, in company custody, with two resolved issues and eligible for verification. C02 confirmed blank-description rejection and reported a handover inconsistency. C03 confirmed the open issue blocked verification. C04 confirmed blank-note rejection and resolved the issue, restoring eligibility. C05 separately verified NET-000036. |
| D · Authorization and monitoring |    4/4 | D01 confirmed Vismal could not find Colombo NET-000052. D02 confirmed HTTP 404 on the direct URL. D03 confirmed 55 company-wide nets, found NET-000052 exactly and filtered Gampaha to two rows. D04 inspected NET-000036’s three resolved issues and three original transfers without mutation controls.                                                                             |

The Gampaha results were Ruwani Fernando’s RF-261207-02 (In Progress) and RF-261207-01 (Completed), both With Worker. Read-only service queries reproduced the three page ranges, the B03 counts, cross-zone search exclusion and the Manager totals.

### Mapping to the original 14-step checklist

| Original steps                                 | Expanded guided evidence                                                                                                                                                                                                                                                                                   |
| ---------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1–3 · Search, combinations and paging          | A02, A03, A05, A06 and B03 cover exact search, current-state combinations, paging and same-event direction/outcome. Partial-number search and historical Driver/date combinations were covered by automation. Filter retention was checked in Edge. Clearing filters was not recorded in the expanded run. |
| 4 · Scope                                      | D01–D02 cover search exclusion and direct-URL rejection.                                                                                                                                                                                                                                                   |
| 5–7 · NET-000052 through NET-000054            | A04 and B01–B02 cover the intended custody and evidence checks.                                                                                                                                                                                                                                            |
| 8 · NET-000051                                 | Final read-only inspection confirms verified custody. No separate manual detail review or new discrepancy attempt was recorded for this net. Existing tests cover the Verified-item restriction.                                                                                                           |
| 9–10 · Eligibility and report                  | C01–C03 cover initial eligibility, reporting and the verification block.                                                                                                                                                                                                                                   |
| 11 · Both discrepancy filters on the same item | The integrated test covers an item matching both Open and Resolved filters. The guided run did not record both searches during the open issue.                                                                                                                                                             |
| 12–13 · Resolve and verify                     | C04–C05 cover the separate actions. Database reconciliation confirms that transfer evidence and allocation were preserved.                                                                                                                                                                                 |
| 14 · Manager inspection                        | D03–D04 cover company-wide search, zone filtering, detail and read-only access.                                                                                                                                                                                                                            |

The compressed guided run did not replace automated checks of malformed evidence, unauthorized mutations, invalid custody after resolution, or a receipt committing during a history snapshot.

## Final read-only database reconciliation

Port 8019 served PostgreSQL `iomdms_weekly_stock_demo` with Laravel in `local`, no configuration cache and all four mutation flags enabled. The database has **35 domain tables, 55 Stocks, 55 StockItems, 23 handovers, 52 transfer lines, three discrepancies and 50 audit rows**. The sequence is still at 54 with `is_called=true`; NET-000055 remains unissued.

NET-000036 (`1c51afd4-9282-4146-8820-07542409312c`) is Verified at 100% with the company. All three discrepancies are resolved. The net’s original completion is **7 December 2026 at 18:26:36 +05:30**. Anusha, Colombo, the item and its parent Stock and week, the Demo Weekly Net type, and the applied rate of **125.50** are preserved.

### Discrepancy and separate verification

Avishka reported and resolved handover inconsistency `edc1c7c3-aa22-4360-b1b6-f4f99f453466`. The saved report describes reconciling the physical label with recorded handover evidence before verification. The saved resolution confirms NET-000036 against the original delivery, collection and receipt.

| Audit event                       | Stored timestamp, Asia/Colombo   | Audit ID                               |
| --------------------------------- | -------------------------------- | -------------------------------------- |
| `stock_item_discrepancy_reported` | 8 December 2026, 23:33:52 +05:30 | `a69ade7b-b143-4e87-a6d6-946e4906e93e` |
| `stock_item_discrepancy_resolved` | 8 December 2026, 23:34:56 +05:30 | `cc7d52ce-3c24-4126-aff2-999aa6c38cdb` |
| `stock_item_verified`             | 8 December 2026, 23:36:17 +05:30 | `b2ce7bc6-b5a3-4eb3-99cb-3fadb7d4190a` |

Avishka is the actor in all three audit rows. The first two refer to the same discrepancy. The third independently changes Completed to Verified. Exactly one issue and one resolution audit were added. The two original manufacturing-defect records matched their pre-acceptance evidence.

### Physical custody and preservation

| NET-000036 transfer | Stored timestamp, Asia/Colombo   | Item outcome | Overall handover |
| ------------------- | -------------------------------- | ------------ | ---------------- |
| Driver to Worker    | 7 December 2026, 17:41:05 +05:30 | Transferred  | Partial          |
| Worker to Driver    | 7 December 2026, 18:45:00 +05:30 | Transferred  | Completed        |
| Driver to company   | 7 December 2026, 19:00:00 +05:30 | Transferred  | Partial          |

The receipt names Demo Manager as the physical recipient. All three entries are legacy evidence with no known recording actor or historical snapshot. There is no company-dispatch line. The original header and line fingerprints matched, including participants, outcomes and timestamps.

Of 328 rows in the earlier verified backup, 327 matched directly. A field-by-field comparison of the remaining NET-000036 row found changes only to `status`, `verified_at` and `verified_by`. After accounting for those fields and excluding the single new discrepancy and three audit rows, all eight pre-acceptance fingerprints matched. No other existing timestamps changed.

The SCRUM-46/47 fixtures retain their accepted state. NET-000051 is Verified at 100% with the company. NET-000052 is Completed at 100% with Kavindi and lacks a qualifying current receipt. Its collection, receipt, continuation and redelivery snapshots remain at 40%, and its allocation and 125.50 rate match. NET-000053 is Planned at 0% with the company, with failed attempts and successful retries, and no receipt line at 16:33. NET-000054 is Planned at 0% with the company, with only dispatch and unused receipt. Suresh’s and Kasun’s visits are Completed with zero outstanding custody and In Progress assignments. Nuwan’s five nets and Chaminda’s NET-000050 remain with their original Drivers.

The live domain schema matched the backup. The guided run introduced no new allocation, StockItem, handover, transfer line, reassignment or financial adjustment. Monthly earnings, Driver earnings, payments and Driver payments each contain zero rows. The final inspection was read-only.

## Recovery checkpoint and remaining integration

Independent D2 guided acceptance is complete. Final team integration and production write approval remain pending. M04 journey closure and delayed cross-day recovery require separate integration. Legacy records do not always identify the recording actor or contain historical manufacturing snapshots. If audit evidence is missing entirely, some old and newer dispatch or delivery rows are indistinguishable at the database level. The viewer never fabricates missing evidence and the existing qualified-receipt rule still applies.

## Changed files

- Backend and routes · `app/Http/Controllers/Manufacturing/ManufacturingProductionController.php`, `app/Manufacturing/ProductionMonitoring.php`, `app/Manufacturing/StockHistory.php`, `app/Manufacturing/WorkerItemCustody.php`, `routes/web.php`.
- UI · `resources/js/components/application/manager-navigation.ts`, `resources/js/components/application/supervisor-navigation.ts`, `resources/js/components/manufacturing/distribution-workspace.tsx`, `resources/js/components/manufacturing/production-item-details.tsx`, `resources/js/components/manufacturing/stock-history.tsx`, `resources/js/pages/manager/stock-history.tsx`, `resources/js/pages/supervisor/stock-history.tsx`.
- Tests · `tests/Feature/Distribution/RouteDeliveryConcurrencyTest.php`, `tests/Feature/Distribution/StockCollectionReceiptTest.php`, `tests/Feature/Distribution/StockHistoryTest.php`, `tests/Support/RouteDeliveryParticipant.php`.
- Evidence · `docs/integration/scrum-31-workforce-allocation-contract.md` and this report.
