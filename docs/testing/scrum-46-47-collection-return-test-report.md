# SCRUM-46 and SCRUM-47 — Collection and company receipt

**Developer** Avishka Sanduni (D2) · **Branch** `work/avishka` · **Business date** 8 December 2026, Asia/Colombo

## Scope and authorization

SCRUM-46, originally worded as completed-stock collection, covers all legitimately Worker-held allocated nets after the production week under the developer-approved refinement. SCRUM-47 authorizes zone-scoped Supervisors to receive stock physically held by the relevant Driver. Managers have company-wide read-only access. Outside Workers can update progress only with valid current Worker custody. [SCRUM-46](https://vismal2004.atlassian.net/browse/SCRUM-46) · [SCRUM-47](https://vismal2004.atlassian.net/browse/SCRUM-47)

| Operation                     | Physical transfer | Authenticated actor        | Authorization boundary                                                     |
| ----------------------------- | ----------------- | -------------------------- | -------------------------------------------------------------------------- |
| Dispatch or unused redispatch | Company → Driver  | Zone-authorized Supervisor | Active same-day journey and open Worker stop                               |
| Delivery or redelivery        | Driver → Worker   | Assigned Driver            | Correct Arrived stop and active dispatch cycle                             |
| Collection                    | Worker → Driver   | Assigned collecting Driver | Correct Arrived stop, genuine Worker custody and an open collection window |
| Receipt                       | Driver → company  | Zone-authorized Supervisor | Holding Driver's active same-day journey with every stop terminal          |
| Continuation dispatch         | Company → Driver  | Zone-authorized Supervisor | Explicit decision and reason for the original net and Worker               |

Normal collection opens on the Monday after the production week. The workspace distinguishes due and overdue collection for Worker-held nets. Early approval applies to one Stock, assignment and Sri Lanka business day. An extension applies through the review date, inclusive. A later authorization replaces the effective earlier one and preserves its audit history. Actual custody changes only after a successful transfer line. A partial or failed submission requires an operational reason. The same authorized submission can be replayed without writing another transfer or audit event.

## Custody, integrity and schema

The existing four directions, nullable company-level visit, item outcomes and audit JSONB support the implementation. No migration or SQL change was needed. Under the shared Stock-first lock the application records manufacturing status, progress, completion time and server-derived classification for every attempted item. Company receipt may classify a completed manufactured net, an incomplete manufactured net, unused stock, or an undelivered continuation. Unused stock stays at 0%. A continuation that never reached the Worker keeps the earlier progress. These physically returned nets remain ineligible for verification.

Only a valid completed collection followed by qualified company receipt allows a separate manufacturing verification. An incomplete return followed by later completion requires a new completed collection and receipt. Open quality discrepancies continue to block verification even when physical recovery is valid. Net numbers, applied rates, original progress, qualifications, allocation, and financial records are preserved by custody transfers.

Valid historical Manager and Admin events and first-event legacy Worker delivery remain readable. Unclassifiable incomplete or unscoped history requires review. A historical completed collection with a valid historical Manager or Admin receipt can qualify as legacy evidence. New Supervisor receipt requires structured evidence of the manufacturing collection or active undelivered dispatch cycle. Audit evidence is protected by the application's transaction boundary. Privileged writers and backup or recovery tools must preserve the complete evidence and chronology.

See the shared contract for Stock-first locks, M02 and M04 integration, and the read-only outstanding-custody query. [Integration contract](../integration/scrum-31-workforce-allocation-contract.md)

## Technical verification

The final consolidated regression passed **546 tests and 4,023 assertions**, with zero skipped or failing tests, up from 525 tests and 3,800 assertions. The latest focused Distribution run passed 69 tests and 532 assertions. The new tests exercise the two role-scoped endpoints, attempt outcomes, same-stop collection, a different collecting Driver, past-week collection, window approval and expiration, scoped receipt, continuation, unused redispatch, undelivered continuation return, tampered or missing evidence, replay, and verification without financial effects. The final consolidated suite used PostgreSQL after checking the actual Laravel database name and loopback address.

The Distribution harness passed **26 independent-session cases**, including 14 new cases. It asserts that PostgreSQL reports the expected blocker in `pg_blocking_pids` before the leading transaction commits. The new cases cover duplicate and competing collection, completion versus collection in both orders, collection and departure in both orders, collection before receipt while a stop remains open, receipt before verification, duplicate receipt, zone revocation before receipt, unused receipt versus delivery, unused redispatch versus receipt replay and continuation redelivery versus Worker writes in both orders. The M02 revocation case uses a cooperating test participant that follows the shared lock protocol. The Worker denial before redelivery is observed while the leading test transaction holds the Stock lock.

Pint, PHPStan, TypeScript, Vite Plus formatting and lint, and the production build passed. Edge exercised collection at 360, 390 and 480 pixels, checked the white confirmation dialog, completed the stop, received stock at an 820-pixel office viewport and verified Manager read-only monitoring at 1,280 pixels. No runtime exceptions were captured. The synthetic benchmarking and browser Stocks were removed from the verified test database after each run.

### Authenticated local HTTP timings

Twenty separate loopback PHP processes used authenticated sessions on PostgreSQL `iomdms_test`. Server-side request timestamps verified 20 overlapping requests. The dataset comprised 21 Stocks and 630 nets including the separate browser fixture. Each timed mutation attempted 15 nets. Timing spans request dispatch through JSON decoding.

| Operation            | HTTP 200 samples |         P50 |         P95 |         Max |
| -------------------- | ---------------: | ----------: | ----------: | ----------: |
| Driver workspace     |               40 | 1,186.65 ms | 1,318.03 ms | 1,360.80 ms |
| Supervisor workspace |               40 | 1,230.04 ms | 1,334.69 ms | 1,349.29 ms |
| Collection           |               40 | 1,180.40 ms | 1,280.14 ms | 1,346.32 ms |
| Receipt              |               40 | 1,335.32 ms | 1,477.86 ms | 1,540.04 ms |
| Continuation         |               40 | 1,348.90 ms | 1,491.64 ms | 1,510.60 ms |

All 80 measured reads met the proposal's three-second threshold for this 20-session local workload. All 120 measured mutations met the adopted five-second engineering target. Production-scale performance remains unmeasured. [Earlier report citing proposal page 10](scrum-34-35-manufacturing-verification-monitoring-test-report.md)

## Isolated demo

The live loopback process was verified against `iomdms_weekly_stock_demo`. The verified custom backup was saved outside the repository as `iomdms_weekly_stock_demo-before-collection-receipt-20261208-104725.dump` (117,731 bytes, SHA-256 `1740e9e1382c2ef6a5f0b58780342eefbb5884a22a8995f785d7ca2de1514253`). The backup catalog and its complete decode were checked without restoring into a database.

The preservation check matched all pre-existing rows in all 35 domain tables after excluding the exact fixture insertions. At the fixture preparation checkpoint the demo had 55 Stocks, 55 StockItems, 16 handovers, 41 handover lines, 33 audit records and two discrepancies. The net number sequence is at 54, called. The next unused number is `NET-000055`. Normal application operations created the four new items, dispatched and delivered them, and recorded the initial manufacturing states. The demo setup ended before collection and receipt.

Colombo's new Stock is `21bf32f7-acde-485b-8733-96a11011a7ab` for the week of 7–13 December. All four Standard Fishing Nets have an applied rate of 125.50.

| Net        | Starting position                | Acceptance use                                                        |
| ---------- | -------------------------------- | --------------------------------------------------------------------- |
| NET-000051 | Kavindi Fernando, Completed 100% | Completed collection, company receipt and separate verification       |
| NET-000052 | Kavindi, In Progress 40%         | Failed retry, incomplete receipt, continuation and later completion   |
| NET-000053 | Kavindi, Planned 0%              | Delivered and not started, unattempted, failed and retried collection |
| NET-000054 | Suresh Fernando, Planned 0%      | Unused return and redispatch                                          |

- First active assignment `63b458c6-1ab5-4039-9418-94cf05b92079`, Suresh Fernando, with visit `3cadb0dc-d2e0-4d69-b697-ed967b6a195e` Arrived. [Driver route](http://127.0.0.1:8019/driver/stock-route?assignment=63b458c6-1ab5-4039-9418-94cf05b92079&stock=21bf32f7-acde-485b-8733-96a11011a7ab) · [Supervisor office](http://127.0.0.1:8019/supervisor/stock-dispatch?assignment=63b458c6-1ab5-4039-9418-94cf05b92079&stock=21bf32f7-acde-485b-8733-96a11011a7ab)
- Second active assignment `26d6687b-f420-48e2-8e08-923d814fe833`, Kasun Silva, with the same Worker stop pending. [Continuation and redispatch](http://127.0.0.1:8019/supervisor/stock-dispatch?assignment=26d6687b-f420-48e2-8e08-923d814fe833&stock=21bf32f7-acde-485b-8733-96a11011a7ab)
- Colombo Supervisor `avishka@example.com`, Gampaha Supervisor `vismal@example.com`, Driver `suresh.fernando@example.com`, Driver `kasun.silva@example.com` and Worker `kavindi.fernando@example.com`. New synthetic passwords are supplied separately in the implementation response. [Demo connection](http://127.0.0.1:8019/__weekly_stock_demo/connection)
- Authenticated demo verification returned HTTP 200 for Suresh and Avishka and HTTP 404 for Vismal's cross-zone request. [Manager read-only workspace](http://127.0.0.1:8019/manager/stock-dispatch?assignment=63b458c6-1ab5-4039-9418-94cf05b92079&stock=21bf32f7-acde-485b-8733-96a11011a7ab) · [Worker week](http://127.0.0.1:8019/worker/weekly-stock?week=2026-12-07) · [NET-000051 verification detail](http://127.0.0.1:8019/supervisor/production/items/a92f6559-a729-4e1a-9bcb-b469ce9959ea) · [NET-000052 verification detail](http://127.0.0.1:8019/supervisor/production/items/6775d5ba-edd2-4df0-ac32-2e9d11460d1a)

## Manual acceptance

**28/28 developer-confirmed guided checks passed.** This records the actual sequence. The original fixture checklist also proposed scenarios that were outside the guided run.

| Stage                          | Checks passed | Actual evidence                                                                                                                                                                                                                                                                                                                                     |
| ------------------------------ | ------------: | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| A · Supervisor authorization   |           4/4 | A01 verified the isolated connection. A02 opened the Supervisor collection workspace. A03 authorized early collection. A04 confirmed it persisted after reload.                                                                                                                                                                                     |
| B · Driver collection          |           5/5 | B01 confirmed all three manufacturing states were eligible. B02 recorded partial collection and verified reason validation. B03 retried the unsuccessful item. B04 confirmed custody and progress. B05 completed the visit while preserving Driver custody.                                                                                         |
| C · Company receipt            |           6/6 | C01 confirmed Supervisor receipt eligibility. C02 received three attempted items, preserved the unattempted item and verified blank-reason rejection. C03.1 recorded a failed receipt without moving custody. C03.2 retried successfully. C04 confirmed progress preservation. C05 confirmed HTTP 404 for an out-of-zone Supervisor workspace.      |
| D · Manufacturing verification |           4/4 | D01 confirmed NET-000051 became eligible. D02 confirmed NET-000052 and NET-000053 were blocked. D03 confirmed NET-000054 was blocked with no Worker delivery or collection. D04 separately verified NET-000051 as Avishka.                                                                                                                          |
| E · Continuation               |           7/7 | E01 confirmed company custody blocked Worker updates. E02 confirmed continuation eligibility. E03 dispatched NET-000052 at 40%. E04 confirmed progress was blocked before redelivery. E05 redelivered it through Kasun to Kavindi. E06 advanced it to 60%. E07 completed it at 100% and confirmed the old receipt could not establish verification. |
| F · Monitoring                 |           2/2 | F01 completed Kasun's visit with zero outstanding custody and NET-000052 still with Kavindi. F02 confirmed the Manager could read both assignments and their history without write controls.                                                                                                                                                        |

C02 transferred NET-000051, NET-000052 and NET-000054. NET-000053 was unattempted and had no line for that receipt. The result was Completed because all attempted items transferred. The developer confirmed blank-reason rejection. A separate Failed receipt and successful retry for NET-000053 are documented in the audit below. The collection itself was Partial with NET-000051 and NET-000052 transferred and NET-000053 unsuccessful, followed by a retry of NET-000053. The guided sequence stopped after renewed completion of NET-000052, before another collection and receipt.

### Scenarios outside manual acceptance

| Scenario                                                  | Automated coverage or limitation                                                                                                                           |
| --------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Manufacturing extension                                   | The current-week test covers authorization, blocking collection during the extension, the inclusive expiration boundary and replacement by early approval. |
| Actual unused redispatch                                  | The multi-Driver functional test executes unused receipt and regular redispatch. An independent-session case pairs unused redispatch with receipt replay.  |
| Mixed-outcome partial company receipt                     | The mixed collection and receipt test submits transferred and unsuccessful items together, asserts Partial and checks exact replay and later receipt.      |
| Direct crafted cross-zone receipt mutation                | The mixed test posts to the receipt route as another zone's Supervisor and asserts HTTP 404.                                                               |
| Undelivered continuation return                           | The dedicated test requires an operational reason, preserves 60% progress and blocks verification.                                                         |
| Fresh completed collection and receipt after continuation | The multi-cycle functional test completes the net, checks verification is blocked, records the new collection and receipt and verifies it separately.      |
| Delayed cross-day recovery                                | Outside the approved workflow. Existing date guards reject past-day journeys. A separate recovery procedure remains pending.                               |

[Functional tests](../../tests/Feature/Distribution/StockCollectionReceiptTest.php) · [Contention tests](../../tests/Feature/Distribution/RouteDeliveryConcurrencyTest.php) · [Journey authorization tests](../../tests/Feature/Distribution/RouteDeliveryTest.php)

### Demo runtime interruption and UI observations

After a workstation restart, the temporary launcher reused a PHP listener that had inherited none of the four mutation flags. Laravel had no configuration cache and resolved the handover flag to false. The workspace correctly entered read-only mode while Kasun's assignment remained valid. The temporary launcher and diagnostic were updated outside the repository. The new localhost process verified Laravel local mode, the demo database and all four flags enabled. Authenticated HTTP confirmed the continuation workspace and NET-000052 at 40% before E02 resumed. Database fingerprints matched before and after the runtime correction.

Both assignment links show the same route name and scheduled date. The selected assignment detail identifies its Driver. Including the Driver on the route selector would improve clarity. Edge normal scrolling at 1440×900 and 820×900 for Supervisor, and 390×844 for Driver, showed no obstruction of workspace sections. The Driver's navy header stayed at the top of the viewport, including after scrolling 502 px. A navy band across the middle of a stitched capture is consistent with the sticky header being captured more than once. The original screenshot capture process was not observed. No UI code changes were needed for acceptance.

## Final read-only demo inspection

Verified at the live loopback application on port 8019 and in a PostgreSQL read-only transaction on 8 December 2026 in Asia/Colombo. Kavindi's Stock remains In Progress for 7–13 December. Four nets are allocated, two are manufactured, two remain and one is Verified. The average progress is 50% across all four nets. The manufacturing completion rate is 2/4 or 50%, and the verification rate among manufactured nets is 1/2 or 50%.

| Net        | Final state and disposition              | Verified evidence                                                                                                                                                                                                                                                                                                                                                   |
| ---------- | ---------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| NET-000051 | Verified 100%, company custody           | Original completion 10:48:32, collected 16:13:26, received 16:33:39, verified by Avishka 16:54:09.                                                                                                                                                                                                                                                                  |
| NET-000052 | Completed 100%, with Kavindi, unverified | Original collection and receipt snapshots remain In Progress at 40% with a null completion timestamp. Avishka dispatched continuation at 20:57:58 and Kasun redelivered at 21:03:02, both at 40%. Kavindi recorded exactly two post-redelivery updates, 40% → 60% at 21:06:45 and 60% → 100% at 21:10:40. The latest cycle has no collection or qualifying receipt. |
| NET-000053 | Planned 0%, company custody              | Unsuccessful collection 16:13:26, retry 16:20:02, unattempted in first receipt, failed receipt 16:36:41 and successful retry 16:39:28. No continuation.                                                                                                                                                                                                             |
| NET-000054 | Planned 0%, company custody              | Unused stock received 16:33:39. No Worker delivery, Worker collection or unused redispatch. Verification remains blocked.                                                                                                                                                                                                                                           |

NET-000052 retained item ID `6775d5ba-edd2-4df0-ac32-2e9d11460d1a`, net number, original Worker and Stock, production week, Standard Fishing Net type and applied price of 125.50. The other three fixture nets also retained their allocations and applied rates.

Suresh completed Kavindi's visit at 16:21:43. Kasun recorded arrival at 21:02:07 and completed the visit at 22:04:04 after redelivery and manufacturing updates. Both journeys had zero outstanding custody on inspection. Their route assignments remain In Progress with no finish timestamp. Journey closure belongs to M04.

### Handover and audit reconciliation

All times below are Asia/Colombo on 8 December. The physical parties, authenticated actor, timestamp, assignment, Worker, visit or null company visit, outcomes and per-item snapshot keys matched the headers and lines for all seven manual handovers. The canonical replay payload was checked against saved evidence without sending a mutation.

| Time     | Actor and operation             | Result and reason evidence                                                                                                    |
| -------- | ------------------------------- | ----------------------------------------------------------------------------------------------------------------------------- |
| 16:13:26 | Suresh, Worker collection       | Partial. NET-000051 and NET-000052 transferred. NET-000053 could not be located and was unsuccessful.                         |
| 16:20:02 | Suresh, Worker collection retry | Completed. NET-000053 transferred.                                                                                            |
| 16:33:39 | Avishka, company receipt        | Completed. NET-000051, NET-000052 and NET-000054 transferred. NET-000053 was left unattempted pending package identification. |
| 16:36:41 | Avishka, company receipt        | Failed. NET-000053 was unsuccessful while package identification was pending.                                                 |
| 16:39:28 | Avishka, company receipt retry  | Completed. NET-000053 transferred.                                                                                            |
| 20:57:58 | Avishka, continuation dispatch  | Completed. NET-000052 transferred to Kasun, with a reason specifying the original Worker and retained 40% progress.           |
| 21:03:02 | Kasun, Worker redelivery        | Completed. NET-000052 transferred to Kavindi, with a 40% snapshot.                                                            |

The guided run added seven handovers and 11 attempted lines, nine transferred and two unsuccessful. The fixture has 19 audit rows in all, five from preparation and 14 from manual acceptance. The manual rows comprise seven handovers, early authorization by Avishka at 16:01:57, two visit completions, Kasun's arrival, separate verification and the two Worker progress updates.

### Historical and financial preservation

The custom backup's SHA-256 matched. Comparing its decoded COPY records with a current read-only dump matched all 328 original rows across 35 domain tables. Schema definitions also matched. This includes existing Manager handovers, Anusha and Saman manufacturing history, Malini and Dilrukshi delivery, original rates and net numbers and both discrepancy records. The demo contains two historical Manager dispatches and one Manager receipt. Historical Admin compatibility remains covered by the existing automated tests. There are no Admin handover rows in this demo.

The five original NET-000042 through NET-000046 remain with Nuwan, and NET-000050 remains with Chaminda. NET-000039 with Malini and NET-000049 with Ishani remain at 20%. The demo totals are 35 domain tables, 55 Stocks, 55 StockItems, 23 handovers, 52 attempted-item lines, 47 audit rows and two discrepancies. The sequence remains at 54 with `is_called=true`. NET-000055 is unissued and was checked without advancing the sequence. Monthly earnings, Driver earnings, payments and Driver payments each have zero rows. The four fixture items have null monthly earnings links. The final inspection made no business-record changes.

## Routes and changed files

New gated POST routes use the existing `STOCK_HANDOVER_ENABLED` gate for explicitly enabled local and testing environments.

| Route                                                            | Role       |
| ---------------------------------------------------------------- | ---------- |
| `/driver/stock-route/{assignmentId}/visits/{visitId}/collection` | Driver     |
| `/supervisor/stock-dispatch/{assignmentId}/receipt`              | Supervisor |
| `/supervisor/stock-dispatch/{assignmentId}/continuation`         | Supervisor |
| `/supervisor/stock-dispatch/{assignmentId}/collection-window`    | Supervisor |

Existing Driver, Supervisor and Manager workspace GETs show the new read model. Existing dispatch and delivery POSTs retain their URLs and use explicit operation semantics. The Manager workspace has no write routes.

- Distribution domain and routes — `app/Distribution/CollectionWindow.php`, `app/Distribution/OutstandingCustody.php`, `app/Distribution/RouteExecution.php`, `app/Distribution/StockHandover.php`, `app/Distribution/TransferEligibility.php`, `app/Distribution/TransferOperation.php`, `app/Http/Controllers/Distribution/StockHandoverController.php`, `routes/web.php`.
- Manufacturing and Stock — `app/Manufacturing/HandoverManufacturing.php`, `app/Manufacturing/ManufacturingVerification.php`, `app/Manufacturing/ProductionMetrics.php`, `app/Manufacturing/ProductionMonitoring.php`, `app/Manufacturing/WorkerItemCustody.php`, `app/Models/Stock.php`.
- Shared UI — `resources/js/components/manufacturing/distribution-workspace.tsx`.
- Tests — `tests/Feature/Distribution/RouteDeliveryConcurrencyTest.php`, `tests/Feature/Distribution/StockCollectionReceiptTest.php`, `tests/Support/RouteDeliveryParticipant.php`.
- Documentation — this technical report and `docs/integration/scrum-31-workforce-allocation-contract.md`.

## Recovery checkpoint and remaining integration

D2 guided acceptance is complete. The implementation and its evidence are finalized for the independent work/avishka branch. No schema changes, production exposure, M04 journey closure, comprehensive SCRUM-48 search or financial writes are included. Cross-day unreceived stock is visible as outstanding or needing review. Recovery for an expired journey needs a separately approved procedure. The ordinary same-day receipt rule cannot be bypassed by reopening a terminal visit. Final team acceptance depends on M02 and M04 writers honoring the shared locking and evidence contract.
