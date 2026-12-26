# NET manufacturing and discrepancy backend foundation

This report records the initial backend/API foundation: the existing 16-migration installation was extended to 18. The completed Worker UI, sequential-stage follow-up migrations 19–20 and current verification results are documented in [Worker My NETs](worker-my-nets-test-report.md). No collection workflow or earnings module is introduced by this work. Historical migrations and custody integrity triggers are unchanged.

## Manufacturing lifecycle

| Status              | Progress              | Completion / verification                                     | Entry rule                                                                           |
| ------------------- | --------------------- | ------------------------------------------------------------- | ------------------------------------------------------------------------------------ |
| planned             | 0                     | None                                                          | Allocation; Company receipt and missing NETs stay planned.                           |
| in_progress         | 0–99                  | None                                                          | Independently accepted Driver-to-Worker receipt starts accepted NETs at zero.        |
| completed           | 100                   | completed_at set                                              | Worker completion; await Driver collection, then Company return before verification. |
| partially_completed | 0–99                  | None                                                          | Reserved for future collection; current transitions denied.                          |
| not_manufactured    | 0–99                  | None                                                          | Supervisor resolves a manufacturing_defect with this decision.                       |
| cancelled           | Actual prior progress | Preserve prior completed_at if already at 100; never verified | Documented Supervisor discrepancy cancellation.                                      |
| verified            | 100                   | Preserve completed_at; set verified_at/by                     | Existing Supervisor verification and return prerequisites.                           |

The legacy stage-count progress API remains supported with monotonic progress and expected-current-progress validation. The final sequential workflow accepts only 0, 20, 40, 60, 80 and 100 percent; My NETs persists the five binary stage states. Terminal states cannot reopen. Only verified NETs may have an earnings link; no earnings records are generated. Parent Stock becomes in_progress after genuine Worker acceptance and completed only when all NETs are completed/verified. Terminal unfinished NETs never count as manufactured. Historical rows are not automatically relabelled.

## Reporting and inspection

The existing discrepancy table serves both active categories, missing_item and manufacturing_defect. Historical categories remain readable. Reporters reference system_users; resolvers remain restricted to supervisors. Actor IDs come from authenticated and authorized application context.

Partial/failed Company-to-Driver and Driver-to-Worker confirmation requires missing_description: 10–2,000 characters of meaningful text, plus explicit not-received acknowledgment. The existing confirmation popup includes this field. Every missing line creates one OPEN report linked to its exact immutable handover item. Report time equals receiver confirmation time. Missing NETs retain their previous custodian and manufacturing status. Receipt outcomes, reports, accepted manufacturing starts and audits are atomic.

POST /worker/items/{itemId}/defects accepts only submission_id and description behind the existing Worker manufacturing gate. It checks active eligibility, owned Stock, independently verified current custody, unfinished state, meaningful text and submission replay. An open defect blocks additional progress. Reporting does not mark a NET not_manufactured. No new report screen is added.

The existing Supervisor resolution endpoint additionally accepts resolution_outcome:

- resolved_without_change: resolve with explanation, preserving manufacturing and custody.
- usable: reject a defect after inspection and allow manufacturing to resume.
- not_manufactured: confirm manufacturing impossible, retaining actual unfinished progress.
- cancelled: justified cancellation, retaining progress, prior completion evidence and custody history.
- investigating: audit the inspection note and real time; leave the discrepancy OPEN and the defect blocking progress.

Current non-conflicting zone authority, locks and audit records are required. Resolved rows cannot be edited/deleted; identical resolutions are harmless. Historical outcomes may remain null. Existing forms omitting an outcome resolve without changing manufacturing; terminal decisions require an explicit API outcome. No new resolution UI is introduced.

## Migrations and deployment

1. 2026_12_25_000000_extend_net_manufacturing_workflow.php: extended workflow constraint and verified-only earnings protection; stop on unverified earnings links requiring review.
2. 2026_12_25_000001_extend_net_discrepancy_provenance.php: reporter FK, handover-item FK, source/recording time, structured outcome, uniqueness, immutable discrepancy history and terminal-state guards.

Use the existing safe environment selector, verify the intended target and follow the approved backup procedure. These commands require separate deployment approval for shared/manual environments:

```powershell
php artisan migrate --path=database/migrations/2026_12_25_000000_extend_net_manufacturing_workflow.php
php artisan migrate --path=database/migrations/2026_12_25_000001_extend_net_discrepancy_provenance.php
```

Both migrations must precede deployment of the updated receipt service. Fresh initialization uses the unchanged historical bootstrap plus the complete 18-entry manifest. No backfill runs in migrations/startup/test initialization. Baseline SQL reference exports remain unchanged; migrations are authoritative for this increment. Never import a reference snapshot over an existing database.

Only verified local iomdms_test was migrated during implementation. No Neon, ordinary development, manual or journey-demo migration/write was performed.

## Explicit legacy reconciliation

The command never switches database configuration. It verifies driver, hostname, port and actual database identity before querying. CLI use requires an explicit isolated journey-demo target on 127.0.0.1:5432. Service tests permit iomdms_test only in testing; the CLI refuses that target. Credentials are never printed.

Read-only preview using the existing ignored profile:

```powershell
php artisan --env=journey-demo.local iomdms:reconcile-missing-nets --database=iomdms_avishka_journey_demo
```

Only after separate approval and both migrations on the isolated demo:

```powershell
php artisan --env=journey-demo.local iomdms:reconcile-missing-nets --database=iomdms_avishka_journey_demo --execute
```

The read-only preview identified one historical Company-to-Driver shortage with an original receiver confirmation. Only the dry run was performed. Demo-specific record identifiers are deliberately omitted. The original preview preceded the separately approved demo migration upgrade; no reconciliation execution was performed as part of that upgrade.

Reconciliation checks original receiver identity, finalized header/line evidence, verification timestamps and the unique receiver audit. Existing linked reports are skipped; ambiguous evidence or unlinked prior reports require review. Reports remain OPEN, preserve original reported_at and record later recorded_at with legacy_reconciliation provenance. A separate system audit has no current actor and identifies the historical receiver explicitly. It does not pretend a new receiver report or Supervisor inspection occurred. Unique linkage and transaction locking make reruns idempotent; immutable handovers are never rewritten.

## Remaining boundaries

This report records the earlier backend foundation increment. The subsequent [Worker My NETs implementation](worker-my-nets-test-report.md) adds the manufacturing UI and migration 19; its current verification and deployment requirements are recorded separately below that report's scope.

- New statuses display in existing Worker/Supervisor views. Open defects are reflected in existing progress eligibility. No new manufacturing UI is built.
- Cancellation does not transfer custody or settle a Driver's journey responsibility. Unresolved physical responsibility still needs a legitimate future custody/return process.
- Recovery requires legitimate receiver-confirmed custody. Resolving discrepancies does not fabricate receipt; Company-shortage re-offer restrictions remain.
- Supervisor verification retains existing company receipt/return prerequisites. Collection, warehouse return and payments remain outside scope.
- Only new Worker confirmations start manufacturing; baseline historical receipts are not automatically backfilled.
- Focused tests use only iomdms_test with existing-schema rollback fixtures. No independent multi-process contention or production-scale performance is claimed.

## Verification results

The focused compatibility run passed 159 tests / 2,273 assertions across the new foundation, existing Worker progress, Supervisor verification, full/partial custody, journey start/arrival/stop/finish and collection compatibility tests. After strengthening reconciliation checks, a final foundation/safety rerun passed 23 tests / 349 assertions (overlapping foundation coverage plus four pre-connection database guard cases). The three focused frontend modules passed 25 tests.

TypeScript, PHPStan using configured project paths, Pint on changed PHP/test files, changed-file frontend formatting/lint, production build and Git whitespace checks passed. Existing optional fontaine and large-chunk build notices remain. The full application suite and independent-process concurrency tests were not run.

Only iomdms_test received the two targeted migrations: actual loopback identity was verified, with 18 migrations, 35 domain tables, validated reporter/resolver/linkage FKs, valid missing-item uniqueness and enabled history triggers. Historical migrations, confirmed/bootstrap/current SQL exports, environment files and protected branches were not modified. No staging, commit or push was performed.
