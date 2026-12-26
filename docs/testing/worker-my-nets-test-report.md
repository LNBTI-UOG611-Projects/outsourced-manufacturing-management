# Worker My NETs — implementation and focused testing

## Scope

Implemented on `work/avishka`, preserving the existing uncommitted manufacturing foundation. Worker navigation is Home, Stock Custody and My NETs. Stock Custody retains independent receipt verification; My NETs provides manufacturing only. Driver and Supervisor navigation are unchanged.

My NETs defaults to the current delivery week using the Worker's zone delivery day, Asia/Colombo business date and existing guarded simulated clock. Compact week/status dropdowns and NET-number search filter only that Worker's independently received NETs. Actual Worker custody is mandatory for manufacturing mutations. After legitimate collection/return, the Worker's previously received NETs remain visible as read-only history with custody-derived next steps. A single week summary stays independent of list status/search filters. Company shortages, NETs never independently received by this Worker, unverified legacy receipts and other Workers' NETs are excluded. The progress summary averages received NETs; it does not count Company shortages as manufactured.

## Persistence and integrity

Migration `2026_12_25_000002_create_stock_item_sections.php` is migration 19 in the existing initializer manifest. It adds one table, `iomdms.stock_item_sections`, with a restrictive NET foreign key, five bounded integer percentages, owning Worker reference, revision, unique submission identifier and real update timestamp. The revised business rule is strictly sequential: Top, Left side, Back, Right side, Bottom. There is no front section. Migration 20, `2026_12_25_000003_enforce_sequential_net_stages.php`, adds a binary/prefix CHECK so each stage stores only 0 or 100, with no skipped earlier stage.

`RecordWorkerProgress::recordSections()` is the shared transactional writer. It authenticates ownership, independently confirmed current custody and onboarding eligibility; locks the parent/NET/section records; checks baseline progress and revision; rejects decreases and open defects; and updates the saved sections, aggregate and audit together. Last-submission retries are idempotent; stale conflicting requests are rejected. The older aggregate-only writer cannot overwrite a NET once section storage exists.

Overall progress is completed stage count multiplied by 20: only 0, 20, 40, 60, 80 and 100 are accepted for new updates. A saved 20% can move directly to 60% in one atomic save by completing stages 2 and 3 together. The existing aggregate constraints remain consistent for these binary values. Database guards prevent section deletion, invalid revisions, decreases, non-owner updates and terminal-state edits. Deferred constraints reject section/aggregate mismatches at transaction completion. The legacy percentage writer also rejects arbitrary percentages.

No section breakdown is invented for legacy nonzero progress. Such records show their existing aggregate and unknown breakdown; partial section editing is unavailable. Incompatible fractional or non-sequential saved sections are also preserved and shown read-only for ordinary updates. Migration 20 stops for explicit review if such rows exist, instead of rounding or converting them. Explicitly confirmed full physical completion may record all five stages as completed without pretending to recover historical work.

## Completion and problems

The light-theme manufacturing modal preserves the open-front box arrangement. Clicking a target stage includes all earlier stages; a + button advances one unsaved stage at a time. Saved stages are green, newly selected stages navy and unfinished stages neutral. Selection makes no database requests. One Save persists the whole target. Sliders, numeric percentage inputs and independent section editing have been removed. Saved progress cannot decrease; unsaved selections can be reset.

Complete NET requires confirmation, atomically sets all five stages and overall progress to 100, sets `completed`, and records a real `completed_at`. Selecting the fifth stage changes Save to Complete NET and uses the same confirmation. Cancellation performs no write. Completed NETs remain with the Worker awaiting Driver collection; completion creates no earnings, no Supervisor verification and no custody or handover changes.

## Completion, collection readiness and verification correction

The Worker card and progress modal now show **Manufacturing Completed — Awaiting Driver Collection** for a completed Worker-held NET. Home counts Awaiting Driver Collection independently instead of calling every completed NET awaiting verification. The legacy Worker list uses Manufacturing Completed without implying immediate verification.

Next steps come from the canonical item-level custody evidence. Independently confirmed collection changes the read-only completed NET label to **In Transit to Company**; independently confirmed current Company return changes it to **Awaiting Supervisor Verification**. Verified NETs show **Manufacturing Verified**; unfinished Worker-held NETs show **Continue Manufacturing**; inspected not-manufactured NETs show **Not Manufactured — Awaiting Return/Disposition**; cancelled NETs show **Cancelled**. Ambiguous or unconfirmed return evidence is flagged for review. The read model batches receipt, custody and reporter queries and does not create collection/return records.

Open defects show **Manufacturing Problem Reported — Awaiting Supervisor Inspection** and expose the actual description, reporter name/role, reporting time and Open resolution status. Actual section/overall progress and custody remain untouched. A usable resolution restores manufacturing eligibility; not-manufactured and cancelled decisions remain terminal.

Supervisor verification already required completed manufacturing, authorization and qualified Company custody. It now additionally requires independent receiver evidence for both collection and Company receipt. Bare legacy transfer rows no longer qualify. Evidence can be native header-and-item receiver confirmation or the existing validated, receiver-authenticated collection/receipt audit and snapshot. Current Company custody, chronology, original completion, open discrepancies and parent integrity are rechecked within the existing locked transaction. The same reason disables the Supervisor UI and drives the Awaiting Verification summary. No collection or warehouse-return workflow, route, migration or schema was added.

Focused correction run: **109 tests passed / 1,454 assertions**, including native confirmation requirements, full/partial existing return compatibility, Worker/Driver-held verification rejection, Company-return eligibility, preserved completion timestamp, zero automatic earnings, 60% defect preservation/resolution, cancelled rejection and receiver custody. **7 frontend tests passed**. TypeScript, PHPStan, changed-file Pint, frontend formatting/lint, production build and whitespace checks passed. Existing optional font/chunk build notices remain. These focused runs overlap earlier evidence and are not cumulative totals.

Read-only inspection of the actual isolated demo confirmed NET-000001 remains completed at 100%, with its original completion timestamp and no verification; its next step is Awaiting Driver Collection. NET-000002 remains in progress at 60%, with the existing OPEN defect, original report time and Kusum as reporter; its next step is Awaiting Supervisor Inspection. No demo progress, receipt, custody, discrepancy, account or verification data was adjusted.

Live local browser verification also passed: Kusum's actual card labels, expandable reason/reporter/time/status, completed read-only modal and 25-NET total were checked with all manufacturing/custody submissions blocked. There were no browser exceptions or business mutations.

Files touched by this completion/verification correction:

- Backend: `app/Manufacturing/WorkerMyNets.php`, `WorkerManufacturingAccess.php`, `WorkerItemCustody.php`, `ManufacturingVerification.php`, `ProductionMonitoring.php`, and `app/Http/Controllers/Manufacturing/WorkerMyNetsController.php`.
- UI: `resources/js/lib/worker-manufacturing.ts`, `resources/js/pages/worker/my-nets.tsx`, `dashboard.tsx`, `weekly-stock.tsx`, and `resources/js/components/manufacturing/net-manufacturing-dialog.tsx`.
- Tests: `tests/Feature/Manufacturing/WorkerMyNetsTest.php`, `ManufacturingVerificationTest.php`, `tests/Support/WorkerManufacturingFixtures.php`, `ManufacturingVerificationFixtures.php`, and `tests/frontend/worker-manufacturing.test.mjs`.
- Documentation: this report. All pre-existing uncommitted implementation files were preserved.

Report Manufacturing Problem reuses the foundation's OPEN manufacturing-defect service. A meaningful reason is mandatory. The Worker sees the reason, original reporting time and Awaiting Supervisor Inspection state; progress/completion is blocked. Duplicate open reports are prevented. Supervisor usable resolution restores eligibility, not-manufactured/cancelled resolutions finalize it, and investigation keeps it blocked. No fault attribution is fabricated.

Worker Home retains Stock Custody access and adds a compact current-week manufacturing summary with Continue Manufacturing.

## Focused verification

- Verified test target: PostgreSQL `127.0.0.1:5432/iomdms_test`. The test schema now has 20 migrations and 36 domain tables. Tests use existing-schema rollback fixtures; no schema reset was performed.
- Earlier independent-section baseline: **185 tests passed, 2,617 assertions**, plus **29 frontend tests**. Those totals describe the earlier design, not the current sequential-stage acceptance.
- Sequential correction compatibility run: **133 tests passed, 1,578 assertions**, covering Worker My NETs, manufacturing foundation, legacy Worker progress, receiver-verified custody and stage arithmetic. No failures or skips.
- Resumed final focused run on 26 December 2026: **39 tests passed, 467 assertions** for Worker My NETs and stage arithmetic. This overlaps the 133-test run; the totals must not be added. Covers sequential 20% increments, 20% to 60% in one revision, direct/confirmed completion, gaps/arbitrary values, backward/stale submissions, reload, legacy preservation, defect resolution and Worker custody authorization.
- Current focused frontend run: **5 tests passed**, covering sequential targets, binary/prefix validity, saved/selected/unfinished visual states and legacy read-only handling.
- PHPStan, TypeScript, changed-file Pint, frontend formatting/lint, production build and Git whitespace checks passed. The build retained the existing optional fontaine and large-chunk notices.
- Resumed mocked Edge smoke checks passed at mobile (390 px) and desktop (1280 px): two cards per row on mobile, three navigation tabs, compact filters, no sliders/numeric inputs, + increments, selecting Back includes Left, green saved/navy selected/neutral unfinished states, 20% to 60% with one save, reopen persistence, fifth-stage confirmation/cancel, defect blocking, status filtering and Home shortcuts. All business requests were intercepted; this is UI evidence, not saved progress against live demo data.
- Live local Kusum login and My NETs check passed on port 8019 after restarting the existing private demo launcher and localhost Vite. The page reported `available=true`, `enabled=true`, current simulated delivery week 28 December 2026 and 25 received NETs over two pages (20 + 5). The five-stage modal opened; selecting Back previewed 60%, then Cancel closed it. No manufacturing or custody requests were submitted. All 25 NETs remained planned at zero with no section rows.

Revision/locking tests exercise stale-write handling and database constraints; no independent-process contention or production-scale performance is claimed. The full application suite was not run.

## Browser-demo state and outstanding constraint migration

Following separate earlier approval, the isolated journey demo received migrations 17–19 and its private manufacturing flag was enabled. Its original 35 domain tables' data was verified unchanged. Kusum's 25 NETs remained planned at zero with independent Worker custody. A live browser check verified 25 received NETs across two pages and opening/cancelling the manufacturing modal without saving.

Before implementing the sequential correction, read-only inspection confirmed the demo still had zero section rows and zero nonstandard aggregate percentages. No progress was converted. Migration 20 was applied only to local `iomdms_test` during this correction. It remains pending on the browser demo and requires separate approval and verified backup/connection before execution:

```powershell
php artisan --env=journey-demo.local migrate --database=pgsql --path=database/migrations/2026_12_25_000003_enforce_sequential_net_stages.php
```

This command is documented for later execution, not performed on the demo. The backend already rejects invalid new stage updates; migration 20 adds database-level enforcement. Preserve the simulated-clock database allowlist and production mutation gates. Do not run missing-NET reconciliation as part of this preparation.

Suggested manual acceptance after approval:

1. Log in as each existing Worker. Confirm only their independently received NETs appear; Rupawathi's Company-held shortage is excluded. Compare current/past delivery weeks, status filters and NET search.
2. Save Top (20%), reopen and select Back. Confirm Top stays green, Left and Back become navy, preview is 60%, and one Save persists all three stages. Reopen to confirm all three are green. Use + and Reset selection without saving and confirm no persistent change.
3. Select Bottom or use + until 100%, cancel completion once, then confirm only when physically complete. Verify five 100 values, Manufacturing Completed/Awaiting Driver Collection and unchanged custody. Also test direct Complete NET. Supervisor verification must remain blocked until independently confirmed collection and Company return.
4. Report a genuine synthetic manufacturing problem on a different unfinished NET. Confirm reason/time, blocked edits and unchanged custody. Exercise authorized Supervisor resolutions separately without fabricating verification.
5. Check Home and Stock Custody, mobile modal scrolling, terminal read-only records and legacy unknown-breakdown display.

No commits or pushes were performed. Existing schema exports and historical migrations remain unchanged; ordered versioned migrations are authoritative.

## Final reviewed scope and pre-commit verification

The completed scope includes the backend foundation, sequential Worker My NETs, receiver-proven missing reports, Supervisor inspection/verification restrictions and the simplified weekly Worker Stock Custody page. Stock Custody has one card per original stock week, unchanged week controls, incoming receipt verification, manufacturing/inspection summaries and actual outgoing collection history where available. Pending outgoing offers do not transfer custody. Previous-week stock with a collection record in the selected current week remains visible under its original week. Worker-created collection offers remain Coming Soon: no collection/return endpoint or fabricated handover was added.

The final combined focused backend run passed **209 tests / 2,924 assertions**, with no failures or skips, on verified `127.0.0.1:5432/iomdms_test`. Coverage includes manufacturing lifecycle, sequential progress/completion, discrepancies and inspection, authorization, receiver-verified custody, stock-cycle filtering, existing collection compatibility and Driver journey/start/arrival/stop/finish compatibility. Tests used the existing 20-migration test schema and rollback fixtures; no deployment migration or reset was run. Reconciliation behavior was exercised only against isolated automated test fixtures; the local demo command was not executed.

All **62 frontend tests** passed. Pint, PHPStan, TypeScript, changed-file formatting/lint and production build passed. Existing optional fontaine and large-chunk notices remain. These are focused integration checks, not a claim that the full application suite or independent-process concurrency testing was run.

The reviewed change set excludes private environment files, database credentials/API keys, generated credentials, backups, exports, uploads and temporary/generated artifacts. Historical SQL bootstrap/reference snapshots and dependency manifests remain unchanged. New versioned migrations 17–20 must be applied separately to an explicitly verified deployment target after approval; a Git push does not apply them. The production manufacturing gate remains unchanged. Final branch integration and publishing are a separately authorized Git operation and do not imply deployment or completed Previous Stock Collection acceptance.
