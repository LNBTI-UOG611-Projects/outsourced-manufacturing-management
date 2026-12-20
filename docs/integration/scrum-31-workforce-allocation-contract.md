# IOMDMS SCRUM-31 — Workforce allocation integration contract

| Attribute         | Value                                                                                   |
| ----------------- | --------------------------------------------------------------------------------------- |
| Scope             | SCRUM-31 / M03-T04 · Phase 2                                                            |
| Development owner | Avishka Sanduni (D2)                                                                    |
| Approval          | Developer-approved for independent D2 development                                       |
| D3 integration    | Pending SCRUM-25, SCRUM-26, SCRUM-50 and SCRUM-51 implementation and joint verification |

## Shared data and business rules

The TempMain identity integration uses `system_users.account_status = active`, verified email, an established `password_set_at`, and `company_staff.onboarding_status = completed` for manufacturing eligibility. The former `company_staff.status` column is removed and must not be recreated. Shared middleware directs incomplete staff onboarding to the completion flow and denies JSON mutations; revoked account sessions return HTTP 401. Driver profiles also require their assigned zone. Existing temporal assignment, qualification, capacity, availability, custody and historical-rate rules remain in force.

- The existing Stock supplies the worker, zone, production week and planned quantity. The worker and week can change through the existing authorized empty-header edit workflow. Allocation uses an empty Planned Stock, its exact planned quantity and distinct Active Net Types. Dates use `Asia/Colombo`. The current assignment must cover the action date and the full Monday–Sunday production week without conflicts.
- A `worker_qualifications` row grants qualification for its `outside_worker_id` and `net_type_id`. The unique pair has one integer `weekly_capacity`. A missing row prohibits allocation. Zero capacity allows zero new items. There are no effective dates or separate qualification statuses.
- Count StockItems joined through the worker's Stocks for that production week. Count every item on non-cancelled Stocks regardless of progress, including Completed and Verified items. Empty headers use no capacity. Remaining per type is the maximum of zero and `weekly_capacity − counted items of that type`. Unused capacity stays with its Net Type. Historical cancelled entries are preserved. A cancelled parent with items or a parent with more items than its planned quantity blocks new allocation until reviewed.
- `availability_requests` applies to a worker and production week. Pending and rejected requests have no allocation effect. One approved `unavailable` request blocks allocation. One approved `quantity_change` sets a worker-wide ceiling. Subtract already committed units across all types and floor the result at zero. Per-type limits still apply. Any two or more approved rows are ambiguous, including identical decisions. Resolve the records before allocating.
- The common application limit is **1,000 items** for creation, editing, and generation. PostgreSQL's integer column and existing records stay intact. Older oversized empty headers can be edited down or cancelled under the existing authorization and lifecycle rules.
- Generate all items in the existing transaction. Snapshot each locked catalog rate into `stock_items.applied_unit_price`, assign the existing permanent global net number and set Planned with zero progress and null completion, verification, and earnings references. The parent remains Planned. Once populated it cannot be edited or cancelled through Weekly Stock. Retries detect an already populated parent before issuing any new number. Sequence values consumed by rolled-back operations remain issued.

## Lock order for participating writers

Use a short PostgreSQL **Read Committed** transaction. For an operation that needs both an existing Stock and worker, lock the Stock header first. The allocation writer then takes locks in this order.

1. Stock header, `FOR UPDATE`.
2. Supervisor profile, then authorized zone, `FOR UPDATE`.
3. Assignment rows touching either endpoint in assignment UUID order, `FOR SHARE`. Resolve current authorization again and check the selected week under the locks.
4. The exact `iomdms.outside_workers` row, `FOR NO KEY UPDATE`, before any shared lock on that row. Check its zone.
5. Supervisor staff and account, followed by worker staff and account, `FOR SHARE OF staff, account`. Recheck verification, roles and active account/staff state as appropriate. The worker row is already protected by step 4.
6. Selected Net Type rows in UUID order, `FOR SHARE`. Recheck status and compare each locked rate against the displayed decimal estimate submitted in `expected_rates`. Reject stale estimates before issuing numbers, then use the locked rates.
7. The worker's qualification rows in Net Type UUID order, then approved availability rows for the week in request UUID order, `FOR SHARE`.
8. Query committed item usage, validate qualification and both limits, then issue sequence numbers and insert items. Keep the locks through commit.

Use the same worker lock for qualification inserts, removals and capacity changes, and for availability inserts and approval changes that can alter effective allocation. Acquire it **before** reading commitments or changing dependent rows. Use deterministic order for multiple workers or Net Types. A stable worker row protects the missing-child case among participating writers. A foreign key or a lock on the currently matching qualification/availability rows does not provide that protocol by itself. Account, staff and assignment writers that touch multiple shared resources must follow the compatible order. If a future operation needs an existing Stock lock, taking it after the worker lock can deadlock with allocation.

Read effective data after waiting for the lock. Allocation sets Read Committed for root writes and rejects a nested transaction with a different isolation level. Advisory options and suggestions use a separate read-only Repeatable Read snapshot. Transaction retries repeat validation. Keep emailable notifications, labels, and other external effects outside the allocation transaction.

### SCRUM-56 rate revisions

The existing Manager catalog writer locks the Net Type row for update, checks the submitted previous rate and records each genuine change in the same transaction as the catalog update. It does not acquire Stock or Worker locks. Initial allocation sets the applied rate on each item. An empty Stock has no reserved rate. Audit records describe recorded changes and do not establish a complete effective-dated catalog.

Future SCRUM-57 earnings must use each eligible Verified StockItem’s stored `applied_unit_price`. The current catalog rate is used for new allocations. Ordinary custody, progress, discrepancy and verification operations leave the applied rate intact. The existing schema does not impose database-level immutability on privileged SQL updates.

## D3 mutations and existing commitments

D3's future application actions own writing qualifications, capacity and requests. Before qualification removal, capacity reduction, or approved availability changes, lock the worker and check affected committed allocation under the same policy and isolation. Reject a change that would make existing commitments invalid unless a separately authorized correction workflow exists. An earlier change committed under this protocol governs a later allocation. An earlier allocation committed under this protocol governs a later mutation.

The protocol is cooperative. Writers that bypass it, including arbitrary SQL, can defeat the missing-row and usage guarantees. D3 should demonstrate both operation orderings against the real endpoints at integration. SCRUM-23 remains responsible for compatible assignment writes. D1 remains responsible for shared session invalidation policy.

## Alternatives and caller contract

Special-net fallback is read-only advice for another eligible worker in the same authorized zone and week. The worker must meet qualification, per-type capacity and approved availability checks. A populated or non-Planned existing Stock excludes the candidate. An empty existing Stock can be used as-is for a full request at the same planned quantity, or edited through Weekly Stock when its quantity differs. A worker without a non-cancelled Stock requires setup first. Single-type advice never represents a whole multi-type allocation. A matching full request and a single-type query have separate response scopes. Advice never transfers the original Stock, creates a new Stock, or reserves capacity.

The response is limited to ten eligible workers ordered by worker UUID. It gives only worker identity, name, any usable Stock ID and next workflow step. Single-type advice on an existing header uses `review_existing` because the remainder of the allocation is unverified.

The unregistered POST action expects JSON `expected` containing `outside_worker_id`, `week_start_date` and integer `planned_quantity`, plus `lines` containing `net_type_id` and integer `quantity`. Expected fields are compared against the locked header. Return navigation accepts only the existing filter and page fields. Authorization returns 403 for ineligible accounts and 404 for missing/out-of-zone Stocks or unresolved current zones. If later mounted under existing middleware, guest and email-verification behavior comes from that middleware. Stale and already allocated responses use 409 and distinct codes. A successful write returns 201 and the existing item details URL. Structured 422 errors distinguish invalid input, qualification, capacity, availability, oversized headers, historical ambiguity and numbering conflicts. Unexpected generation/database failures return a generic 503 from the action.

## Evidence and handoff

Phase 2 tests use committed or transactional synthetic records in guarded `iomdms_test`. The concurrency harness uses independent PHP processes and verifies each PostgreSQL connection before operating. It observes blocking PIDs and exercises the D2 writer, existing application Edit/Cancel and catalog endpoints, and controlled D3 mutation participants. The latter are test-only transactions and do not establish acceptance of D3's production code. Evidence and remaining browser and performance checks are in the interim test report. Phase 2 registers neither allocation nor advice production routes.

## Phase 3 controlled application routes

The three Supervisor allocation routes are registered for Wayfinder generation and gated on each request. They are available only in `local` or `testing` when `WEEKLY_STOCK_ALLOCATION_ENABLED=true`. The isolated demo launcher uses the `local` environment. The setting defaults to disabled and production requests are rejected even when the flag is on. Existing authentication, email verification, role, profile, active staff and account, zone scope, and authoritative transaction validation still apply. Advice now includes remaining capacity by requested type and any effective overall remainder. These values remain advisory.

[Phase 3 UI and route report](../testing/scrum-31-allocation-ui-phase-3-report.md)

## M05 handover and manufacturing verification

Future M05 writers must lock affected Stock headers first. Acquire the same worker serialization lock and affected StockItem locks in stable ID order before changing evidence. Use a single transaction to write the handover header and item outcomes. Apply the same protocol to corrections to a route, assignment, visit, recipient or transfer that could affect custody. Writers touching multiple records must consistently order IDs within each lock group. M02 assignment changes must continue to lock Supervisor, zone and assignment records in the shared order.

SCRUM-34 writers lock the Stock header, Supervisor, zone and assignments, the Outside Worker, the Supervisor's staff and account records, and the item. They then check the latest custody and open discrepancies. Verification requires item-level delivery, collection at or after manufacturing completion and current company custody from a qualified completed-manufacturing receipt. SCRUM-47 supports zone-authorized Supervisor receipts and preserves valid historical Manager or Admin receipt evidence. Verification preserves the original completion, assigned number, owner, Stock status and applied rate. A resolved issue records its evidence separately and leaves verification pending.

The guarantees depend on cooperating writers. Verify both operation orderings with the real M05 application endpoints before production rollout. SCRUM-57 owns earnings eligibility for appropriately Verified items under separate approved rules.

### M05 route execution and new-stock transfers

Dispatch and delivery take the Stock header first, then the assigned Driver's delivery staff row using FOR NO KEY UPDATE. The Driver row serializes missing visits and conflicting journeys. The writer locks the route, assignment, relevant vehicle, stop rows in UUID order and visit rows in UUID order, then the Outside Worker serialization row, relevant staff and account records, and attempted StockItems in UUID order. Driver eligibility is also checked while holding the Driver boundary. Visit-only writers start at the Driver row and follow the route and visit order without acquiring any Stock header. The delivery and departure writers therefore cannot commit outside the same visit boundary. M03 writers continue to take the Stock header then their own role and worker locks. They read custody without holding route row locks.

M04 creation, activation, reassignment, route and visit materialization, and journey closure must share the Driver boundary and the route and assignment order. For multiple Drivers, lock their profile rows in UUID order before taking route locks. A custody correction that touches Stock must acquire affected Stock headers first in UUID order. Route stop order must be stable, positive and unambiguous. M04 may create Pending visits in advance. First use creates a missing visit under the Driver and assignment locks. Changes that might affect existing custody evidence must preserve the complete historical chain. Uncoordinated SQL can violate this contract.

New delivery requires a matching dispatch cycle and Driver confirmation during the Arrived stop. The cycle can be an initial dispatch, unused-stock redispatch or approved continuation with the original Worker. Earlier valid delivery chains remain readable. An unsuccessful line leaves possession unchanged. Departing a visit leaves its undistributed stock with the Driver until a valid company receipt.

### SCRUM-45 authority refinement

New routine company dispatch belongs to the verified, active Supervisor in the current authorized zone. The Supervisor is the recorded sender and audit actor. The Driver is derived from the route assignment. Managers retain company-wide read-only distribution monitoring. Existing Manager and Admin dispatch evidence remains valid under the shared custody interpreter. Existing sender and audit identities are preserved. The Supervisor's current zone is checked on each dispatch and replay. Later zone changes do not change historical custody.

Supervisor dispatch locks the Stock header first, then the Supervisor profile, zone and relevant assignment rows using the M02 protocol. It next follows the existing M05 Driver, route, route assignment, vehicle, stop and visit order, then locks the relevant Outside Worker, checks Supervisor and Worker eligibility, and locks selected item rows in ID order. Driver visit and delivery keep their existing lock order. M02 writers take the same Supervisor and zone locks before changing authorization and use a deterministic order across multiple endpoints. A reassignment that commits first prevents dispatch under stale authority. Departure, custody changes and Worker progress remain governed by the shared M05 and M03 boundaries.

### SCRUM-46 and SCRUM-47 custody reconciliation

Collect Worker-held nets after the Monday–Sunday production week in Asia/Colombo. A different authorized Driver can collect on a new Arrived visit. A zone-authorized Supervisor can record early collection for one Stock and one active assignment on the current day, or extend a Stock through an inclusive review date. The latest exception applies. The audit event records the authenticated Supervisor, Stock, Worker, zone, journey, reason and server timestamp. Exception writes and collection reads share the Stock lock. A Driver records failures independently of Supervisor exception authorization.

Receipt belongs to the current zone-authorized Supervisor after all visits on the holding Driver's active same-day journey become terminal. Company custody is independent of the individual employee who previously dispatched or received an item. Return evidence classifies completed manufacturing, incomplete manufacturing, unused stock or undelivered continuation. Explicit continuation reuses the same net and Worker with preserved progress, price and original week. Worker writes require actual redelivery. A new completed collection and company receipt are required after continuation.

Handover headers, individual outcomes and audit snapshots are atomic under Read Committed. For Supervisor mutations the order is Stock, Supervisor and zone assignment, Driver, route and assignment, vehicle, stops and visits, Worker and selected items in UUID order. Driver collection uses the same order from Stock and skips the Supervisor boundary. Worker progress and manufacturing verification acquire the same Stock lock before reading custody. Preserve historical participants, actual timestamps and structured audit data during normal writes and recovery.

M04 must use `OutstandingCustody::forAssignment()` with the full assignment scope, under the shared locking protocol, before ordinary closure. A non-empty result includes unused stock, undelivered continuation, collected incomplete or completed items, or evidence needing review. Closure must fail closed for ambiguity, including a successful header without item lines. Acquire affected Stock headers before the Driver boundary and recheck the affected Stock set under the Driver lock. If the set changed, roll back and retry with the new set before closing. Preserve the full timestamp precision and the assignment and visit history. Real M04 integration and cross-day delayed recovery require a separately approved flow.

[SCRUM-46 and SCRUM-47 technical report](../testing/scrum-46-47-collection-return-test-report.md)

### SCRUM-48 and SCRUM-49 traceability

The Supervisor and Manager stock-history workspaces use the same current Worker-zone rule as production monitoring. This rule defines viewing access. A legacy handover does not necessarily record the historical zone, and a later staffing or zone change does not rewrite valid historical actors. History, current custody and discrepancy reads share a read-only Repeatable Read snapshot. Attempted lines and validated per-item audit snapshots are the sources of the timeline. Unsuccessful lines remain visible after a retry and have no custody or financial effect. Event filters apply to the same attempted line.

Production details use the existing discrepancy reporting, resolution and separate verification workflows. A resolution records findings and removes only its own block. It cannot repair custody evidence or determine fault. Existing gates and Stock-first write ordering apply. [SCRUM-48 and SCRUM-49 technical report](../testing/scrum-48-49-traceability-discrepancy-test-report.md)

[Confirmed SQL](../../database/sql/IOMDMS_confirmed_schema.sql) · [Writer](../../app/Manufacturing/GenerateStockItems.php) · [Validator](../../app/Manufacturing/StockAllocationValidator.php) · [Advisory service](../../app/Manufacturing/StockAllocationOptions.php) · [Phase 2 testing report](../testing/scrum-31-allocation-backend-phase-2-report.md)
