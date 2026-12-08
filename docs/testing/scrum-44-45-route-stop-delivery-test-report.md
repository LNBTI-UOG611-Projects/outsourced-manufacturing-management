# IOMDMS SCRUM-44 and SCRUM-45 — Route-stop execution and stock delivery

Avishka Sanduni (D2), Team H. Implementation branch `work/avishka`, foundation `439ee2c37b759e9254008737a156dbd383674569`. Both tasks passed independent D2 acceptance. Real M04 integration remains pending.

## SCRUM-44 · Route-stop execution

The verified Driver must own a valid in-progress assignment on the Sri Lanka business date. The route must be approved, and the vehicle must belong to that Driver. The server rejects conflicting journeys and visits. A Driver may arrive at the next Pending stop, depart an Arrived stop, or skip the next Pending stop with a reason. A visit may be materialized on first use. Arrival and departure use server time. Departure without an attempted handover requires an explanation. Terminal visits are preserved, and retries preserve original timestamps.

## SCRUM-45 · Company dispatch and delivery

A verified, active Manager records individual dispatch outcomes to the assigned Driver. Only an eligible Planned net at 0% can be dispatched. For new delivery, the authenticated Driver must hold the net through a valid dispatch on the same assignment, and the correct Worker's visit must be Arrived. The Driver confirms physical receipt for transferred items. This is a Driver attestation.

A submission covers one Stock and may contain up to 1,000 distinct item IDs. The outcome is Completed when all attempted lines transfer, Partial when some transfer, and Failed when none transfer. Partial and Failed attempts require a reason. Unattempted items remain untouched. Unsuccessful attempted items retain their original holder. Completing the visit does not return unused stock. No operation changes manufacturing progress, applied prices, verification or earnings.

The same authoritative custody interpreter serves manufacturing, verification and route delivery. Successful new delivery unlocks manufacturing under the existing Worker gate. Legacy valid delivery remains readable and continues to authorize Worker progress where custody remains with that Worker. The workflow stores a transfer ID supplied by the client, normalizes line order and records the exact outcomes and reason in the transactional audit. Replaying an identical authenticated submission returns its original result, including after departure. A different payload cannot reuse that ID.

## Access and integration

The routes use existing verified role middleware. Manager reads and dispatch are under `/manager/stock-dispatch`. Driver reads, confirmed visit actions and confirmed deliveries are under `/driver/stock-route`. Supervisor and Manager StockItem details show dispatch and delivery visit evidence within existing read scopes. All new mutations require `STOCK_HANDOVER_ENABLED=true` in `local` or `testing`. Production rejects mutations even when the flag is enabled. Existing manufacturing gates remain intact.

No schema, migration, production flag or development database change is required. M04 still owns real journey and assignment authoring, route approval and coordinated journey closure. Unused new Stock remains with the Driver until a separately approved workflow exists. Collection, company return and financial workflows are outside this implementation. [Shared locking and integration contract](../integration/scrum-31-workforce-allocation-contract.md)

## Recovery checkpoint

Implementation, automated verification, demo preparation and all 20 developer manual checks are complete. The authenticated benchmark was completed before the browser navigation fix. The rebuild, focused regression and final Edge smoke passed after that fix. Avishka confirmed the actual item selection in the failed Dilrukshi handover and lifted the acceptance hold. Existing demo records and audit history were preserved. Real M04 integration remains pending.

## Technical verification

- Full Pest regression: **512 passed, 3,723 assertions, zero failures or skips**. After the navigation fix, the focused Distribution suites passed **35 tests and 232 assertions**, zero failures or skips.
- Ten independent PostgreSQL contention cases passed. The harness verified distinct backend PIDs and used `pg_blocking_pids` to observe waits. It tested duplicate arrival, two stops, duplicate dispatch, competing Drivers, duplicate delivery, both delivery/departure orderings, both delivery/Worker progress orderings, and an assignment change. The assignment change was a cooperating test participant.
- Production build, Laravel Pint, PHPStan, TypeScript, Vite Plus formatting and lint, and Git whitespace verification passed. Vite reported its existing optional font optimization notice.
- Edge emulation passed at 360, 390, 480 and 820 px for Driver and 1280 and 820 px for Manager. The smoke recorded complete dispatch, arrival, complete and partial delivery, a failed attempt, red validation feedback, departure, skip, and two remaining Driver-held nets. Worker progress was blocked before receipt and available after successful delivery. Feature-disabled rendering was checked in the focused test suite. Physical Android and iOS devices were not tested.

## Authenticated local HTTP benchmark

The benchmark used 20 separate local PHP processes and verified up to 20 overlapping requests on the server. The dataset contained 21 assignments and Stocks, 630 StockItems and a separate browser fixture. Each timed dispatch and delivery attempted 12 nets. Timings span HTTP dispatch through JSON decoding. The read target comes from the proposal. Five seconds for mutation requests was used as the practical engineering target.

| Scenario                    | Samples | HTTP |         P50 |         P95 |     Maximum |    Within target |
| --------------------------- | ------: | ---: | ----------: | ----------: | ----------: | ---------------: |
| Driver workspace            |      30 |  200 | 1,098.17 ms | 1,162.15 ms | 1,399.18 ms | 30/30 within 3 s |
| Manager workspace           |      30 |  200 | 1,067.39 ms | 1,141.37 ms | 1,175.48 ms | 30/30 within 3 s |
| Arrival                     |      20 |  200 |   996.01 ms | 1,073.92 ms | 1,078.33 ms | 20/20 within 5 s |
| Dispatch                    |      20 |  200 | 1,117.36 ms | 1,175.10 ms | 1,183.40 ms | 20/20 within 5 s |
| Delivery                    |      20 |  200 | 1,071.38 ms | 1,156.51 ms | 1,180.65 ms | 20/20 within 5 s |
| Duplicate delivery rejected |      20 |  422 | 1,022.84 ms | 1,165.92 ms | 1,168.11 ms | 20/20 within 5 s |

All 140 requests returned their expected statuses. No unexpected HTTP errors occurred. No fixture Stocks remained after cleanup. This benchmark measures local behavior with isolated synthetic data.

## Isolated demo preparation

The server on port 8019 reports PostgreSQL `iomdms_weekly_stock_demo` on loopback. The pre-change PostgreSQL custom dump `iomdms_weekly_stock_demo-before-route-delivery-20261208-074349.dump` passed catalog verification and full decoding. Row fingerprints matched across all 35 existing domain tables after excluding only the inserted fixtures. This preserved accepted M03 progress and verification, handovers, discrepancies, applied rates and audit history.

Nuwan Jayasinghe's Colombo Southern Delivery Route uses vehicle WP CAB-5174. The assignment for 8 December 2026 is In Progress. Malini Fernando, Dilrukshi Silva and Nirmala Perera are the three Pending stops. Chaminda Perera is the unrelated Driver for access checks. The primary arrival, dispatch and delivery scenarios remain untouched. The route and assignment are controlled demo fixtures for external M04 integration.

Malini has `NET-000039` through `NET-000044`. Dilrukshi has `NET-000045` through `NET-000048`. Nirmala has no Stock. The existing allocation service generated all ten nets for the production week starting 7 December at the Standard Fishing Net rate of 125.50. The demo contains 53 Stocks and 49 StockItems. The sequence is at `48`, called. `NET-000049` is next.

## Developer manual acceptance

Run on 8 December 2026 Sri Lanka time. Later business dates require a new authorized dated journey. Start before any mutations on the prepared assignment. The outcomes below are expected results.

| #   | Check                                                                                                  | Expected result                                                                                             |
| --- | ------------------------------------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------- |
| 1   | Open the Manager dispatch view for Nuwan's assignment.                                                 | The route is active and both new batches are available.                                                     |
| 2   | Open Nuwan's direct journey link as Chaminda.                                                          | The request returns 404.                                                                                    |
| 3   | Sign in as Nuwan on a phone-width view.                                                                | Malini is the next stop. Dilrukshi and Nirmala remain Pending without arrival controls.                     |
| 4   | Open the Malini arrival confirmation and cancel.                                                       | Malini stays Pending.                                                                                       |
| 5   | Check Malini's Worker view before dispatch.                                                            | All six nets are awaiting delivery and have no progress controls.                                           |
| 6   | As Manager, dispatch all six Malini nets.                                                              | The attempt is Completed and six nets are held by Nuwan.                                                    |
| 7   | Dispatch Dilrukshi's 045 and 046, mark 047 not transferred, leave 048 unattempted, and enter a reason. | The attempt is Partial and two more nets are held by Nuwan.                                                 |
| 8   | Recheck Malini's Worker view before delivery.                                                          | All six are still awaiting delivery.                                                                        |
| 9   | As Nuwan, select Malini's batch and confirm arrival.                                                   | The visit becomes Arrived and the selected batch stays open.                                                |
| 10  | Transfer only 039.                                                                                     | The delivery is Completed and outstanding falls from eight to seven.                                        |
| 11  | Transfer 040 and mark 041 not transferred. Try a blank reason, then give a meaningful reason.          | The first submission is rejected. The valid attempt is Partial and outstanding falls to six.                |
| 12  | Attempt 042 as not transferred with a reason.                                                          | A Failed delivery appears and outstanding remains six.                                                      |
| 13  | Retry 041 and transfer it successfully.                                                                | The previous partial record remains. Outstanding falls to five.                                             |
| 14  | Complete Malini's visit.                                                                               | It becomes Completed. Outstanding remains five and no further delivery is offered at this stop.             |
| 15  | Open Malini's Worker view and report one section for 039.                                              | Progress is available on 039–041 only. Saving one section changes 039 to 20% and the parent to In Progress. |
| 16  | Arrive at Dilrukshi's stop and try closing without a handover or reason. Then submit a reason.         | Closure requires the reason. Successful departure keeps 045 and 046 with Nuwan.                             |
| 17  | Skip Nirmala's stop with a reason.                                                                     | The visit is Skipped with no arrival or departure timestamps.                                               |
| 18  | As the Colombo Supervisor, inspect 039 and 042 in production details.                                  | 039 shows dispatch, delivery and the Completed visit. 042 shows dispatch and no successful Worker receipt.  |
| 19  | Return to the Manager workspace.                                                                       | The history includes the failed and partial attempts. Five undelivered nets remain with Nuwan.              |
| 20  | Inspect the existing accepted M03 history.                                                             | Anusha's Verified net, resolved discrepancies and Saman's archive remain readable.                          |

## Confirmed D2 manual acceptance

Avishka Sanduni confirmed **20 of 20 checks passed, zero failed and zero pending**. The A–E results below record the procedures the developer performed. The numbered demo checklist above remains a reference procedure. SCRUM-44 and SCRUM-45 each passed independent D2 acceptance. Real M04 integration and full M05 production readiness remain pending.

| Check | Task                  | Developer-confirmed result                                                      |
| ----- | --------------------- | ------------------------------------------------------------------------------- |
| A01   | SCRUM-45              | PASS · Manager dispatch workspace and initial eligibility.                      |
| A02   | SCRUM-45              | PASS · All six Malini nets dispatched.                                          |
| A03   | SCRUM-45              | PASS · Two Dilrukshi nets dispatched and two unchanged.                         |
| A04   | SCRUM-45              | PASS · Dispatch alone leaves Worker progress blocked.                           |
| B01   | SCRUM-44              | PASS · Unrelated Driver receives HTTP 404.                                      |
| B02   | SCRUM-44 and SCRUM-45 | PASS · Driver sees eight nets in their custody.                                 |
| B03   | SCRUM-44 and SCRUM-45 | PASS · Approved stop order and arrival prerequisite enforced.                   |
| B04   | SCRUM-44              | PASS · Arrival persists and enables delivery for the active visit.              |
| C01   | SCRUM-45              | PASS · Individual delivery of `NET-000039` is Completed.                        |
| C02   | SCRUM-45              | PASS · Delivered custody persists and duplicates are prevented.                 |
| C03   | SCRUM-45              | PASS · A partial delivery requires an operational reason.                       |
| C04   | SCRUM-45              | PASS · Only the successful line changes custody in a partial delivery.          |
| C05   | SCRUM-45              | PASS · A successful retry retains the earlier unsuccessful line.                |
| D01   | SCRUM-44 and SCRUM-45 | PASS · Malini's visit closes while outstanding custody is retained.             |
| D02   | SCRUM-44 and SCRUM-45 | PASS · The next authorized stop can arrive and shows the dispatched stock.      |
| D03   | SCRUM-44 and SCRUM-45 | PASS · A failed delivery preserves custody and allows visit closure.            |
| D04   | SCRUM-44              | PASS · Skipping requires a reason and creates a terminal visit state.           |
| E01   | SCRUM-45              | PASS · Only the delivered Malini nets unlock Worker progress.                   |
| E02   | SCRUM-45              | PASS · A genuine Worker progress update persists and advances the parent Stock. |
| E03   | SCRUM-45              | PASS · Failed and undispatched nets remain blocked.                             |

## Final read-only demo inspection

The live application on port 8019 and the read-only PostgreSQL snapshot confirmed `iomdms_weekly_stock_demo`. The Colombo Southern Delivery Route assignment `eb122f0b-4bad-4696-8f40-b67c4e1bcf2e`, dated 8 December 2026, remains In Progress under Nuwan Jayasinghe, with no journey finish timestamp. All times below are Sri Lanka time. Visit timestamps match each original audit event.

| Stop            | State     | Arrival         | Departure       |
| --------------- | --------- | --------------- | --------------- |
| Malini Fernando | Completed | 08:28:31.671819 | 08:43:17.221771 |
| Dilrukshi Silva | Completed | 08:45:03.172939 | 08:48:14.992506 |
| Nirmala Perera  | Skipped   | —               | —               |

The skip audit records that the Worker was unavailable and no handover was required. The shared custody interpreter found three nets with Malini (039–041), five with Nuwan (042–046), two undispatched (047–048) and zero ambiguous custody states. Only 039–041 qualify under the delivery prerequisite for Worker progress. `NET-000039` advanced to 20% through Malini's Worker update at 08:53:04.645277. All other nets remain Planned at 0%. Malini's parent is In Progress with six allocated, zero manufactured, six remaining and 3.33% average progress. Dilrukshi's parent remains Planned with four allocated, zero manufactured, four remaining and 0% average progress. Both have zero Verified items. All new nets retain their original Worker, number, rate of 125.50 and empty verification and earnings fields.

The six handover headers had matching senders, recipients, Stocks, route assignment and audit evidence. Dispatches had no visit ID. Each delivery attempt fell inside the correct Worker visit, after its dispatch.

| Time     | Handover                                         | Outcome                                                                   |
| -------- | ------------------------------------------------ | ------------------------------------------------------------------------- |
| 08:18:50 | Manager dispatched Malini's 039–044 to Nuwan.    | Completed, six transferred.                                               |
| 08:20:59 | Manager dispatched Dilrukshi's 045–046 to Nuwan. | Completed, two transferred.                                               |
| 08:31:54 | Nuwan delivered 039 to Malini.                   | Completed.                                                                |
| 08:37:54 | Nuwan attempted 040 and 041 at Malini's visit.   | Partial. 040 transferred and 041 stayed with Nuwan pending a label check. |
| 08:39:09 | Nuwan retried 041 at Malini's visit.             | Completed. The partial record remains.                                    |
| 08:47:10 | Nuwan attempted 046 at Dilrukshi's visit.        | Failed. 046 stayed with Nuwan because the Worker was unavailable.         |

For check D03, Avishka confirmed that `NET-000046` was intentionally selected as Not transferred and `NET-000045` was intentionally left as Not attempted. The handover is Failed and its audit records only the attempt on `NET-000046`. `NET-000045` has no delivery outcome line. Both nets remain with Nuwan. The accepted final history contains **six handovers and 13 item lines**, with **11 transferred and two not transferred**. Developer confirmation resolved the hold without changing the demo records.

The 12 new audit entries consist of two `stock_company_to_driver`, two `route_stop_arrived`, four `stock_driver_to_worker`, two `route_stop_completed`, one `route_stop_skipped` and one `worker_manufacturing_progress`. Each successful mutation had one event. Rejected blank-reason submissions added no successful audit event.

A row-by-row comparison with the pre-SCRUM-44/45 custom backup matched **238 original rows across all 35 domain tables**. It preserved all 39 original StockItems, 51 original Stocks, 12 original audit records, six original handovers, 18 original handover lines and two original discrepancies. The final demo contains 53 Stocks and 49 StockItems. Earnings and payment tables remain empty. The sequence is still 48 and called, with `NET-000049` next and unissued. The inspection made no demo writes.
