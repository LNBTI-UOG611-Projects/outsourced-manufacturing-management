# IOMDMS SCRUM-31 — Phase 3 allocation UI and route verification

| Attribute             | Value                                                                                            |
| --------------------- | ------------------------------------------------------------------------------------------------ |
| Task                  | SCRUM-31 / M03-T04 · Supervisor qualification and capacity allocation                            |
| Developer             | Avishka Sanduni (D2), Team H                                                                     |
| Branch and foundation | `work/avishka` · `88a5001409ebc26c90f8d39a44757a6a67e5c8a8`                                      |
| Main baseline         | `5505e7c0ff6c7042d87af9fbe57bee4ee79d4737`                                                       |
| Phase 2 baseline      | 363 tests · 2,652 assertions · 0 failures · 0 skips                                              |
| Acceptance scope      | Independent implementation and verification. D3 integration and final acceptance remain pending. |

The live GitHub tips matched local development and main before implementation. The existing 20 unstaged Phase 2 files matched the accepted scope. Phase 3 retains the confirmed schema, migrations, writer and mandatory validation. The environment settings and live development and demo records are unchanged.

## Exposure and authorization

`WEEKLY_STOCK_ALLOCATION_ENABLED` defaults to false. The middleware reads the explicit boolean setting at request time and allows access only when the application environment is `local` or `testing`. The existing isolated demo launcher uses `local`. The routes are registered for generated Wayfinder actions. Disabled or production requests cannot reach the actions. Existing authenticated, verified Supervisor middleware, Supervisor profile, staff/account state and zone rules apply. The write path repeats eligibility checks inside the allocation transaction. The separate read-only StockItems route retains its original access.

| Method       | Path                                                       | Name suffix under `supervisor.weekly-stock.allocation.` |
| ------------ | ---------------------------------------------------------- | ------------------------------------------------------- |
| `GET / HEAD` | `/supervisor/weekly-stock/{stockId}/allocate`              | `show`                                                  |
| `POST`       | `/supervisor/weekly-stock/{stockId}/allocate`              | `store`                                                 |
| `POST`       | `/supervisor/weekly-stock/{stockId}/allocate/alternatives` | `alternatives`                                          |

## UI and transport

The existing Supervisor shell, navy table header, compact rows, and red Edit button remain in use. The original worker and week filters, page, zone and View links are preserved. The list shows an Allocate link next to View only when the feature is on and the current server snapshot finds a feasible empty Planned Stock. Its local horizontal scroll container handles narrow widths. Empty Planned details provide a Review allocation options link so a Supervisor can see a blocked state without losing View access.

The dedicated page displays fixed worker, zone, status, full production-week date range and planned quantity. Its multiline form uses keyboard-accessible native selectors and shared inputs and dialogs. Each line shows catalogue rate, weekly capacity, usage and remainder, quantity, a line estimate and removal. Duplicate and exhausted options are disabled. The summary updates planned, selected and remaining units and the effective worker-wide restriction. The page uses integer minor units for estimates. Confirmation describes permanent numbers and the existing restriction on editing or cancelling a populated Stock.

JSON requests send `Accept: application/json`, use the existing session and `XSRF-TOKEN` cookie, and submit actual integer quantities. The expected header is supplied alongside type/quantity lines. A successful response leads to the generated local StockItems route with the validated return context. The client handles structured field errors, stale headers, replay, missing authorization, a disabled feature, generation failures and interrupted network requests. It preserves draft values and offers refresh or the existing item view where appropriate. Final prices come from the locked catalogue and appear on StockItems after allocation.

Alternative-worker search presents separate single-type and full-allocation results, remaining capacity and the existing-header prerequisite. The candidate links open Weekly Stock filtered to that worker and week. The action is advice only, so using a result still requires an explicit Weekly Stock action and fresh authoritative validation.

## Verification

Before running Pest, Laravel confirmed the `testing` environment, PostgreSQL driver, configured and live database names of `iomdms_test`, and the loopback PostgreSQL host. The production build completed before the final regression.

| Run                         | Passed | Assertions | Failures | Skips |
| --------------------------- | -----: | ---------: | -------: | ----: |
| Phase 2 baseline            |    363 |      2,652 |        0 |     0 |
| Phase 3 final full Pest run |    385 |      2,796 |        0 |     0 |
| Difference                  |    +22 |       +144 |        0 |     0 |

The first production-gate test received Laravel's 419 response because the simulated production request had no valid CSRF token. The final test uses a valid session token and confirms the feature gate rejects all three production actions. Coverage includes the default disabled flag, local opt-in, production flag protection, account and role authorization, cross-zone scope, fixed context, the list and read-only item links, integer payloads, validation and replay, sequence failure, alternative capacity and prerequisites. The full suite retained the Phase 2 allocation and concurrency cases along with the earlier manufacturing regression.

Laravel Pint, PHPStan, TypeScript, Vite Plus formatting and lint, the production build and Git whitespace checks passed. The build's optional `fontaine` fallback notice and plugin timing diagnostic were non-blocking.

An automated headless Edge smoke check used a temporary loopback Laravel process and synthetic data in verified `iomdms_test`. It verified the compact View/Allocate controls at desktop width, allocation layout without page-level overflow at **1280 × 900**, **1024 × 768**, and **768 × 900**, and the existing larger-screen restriction at 480 px. It also checked fractional input feedback, duplicate-choice prevention, the exact total estimate, full advice with an edit prerequisite, tablet confirmation bounds and focus, an integer JSON payload with the CSRF cookie header, and navigation to the detail page with the original filters after creating three numbered items. No browser runtime exceptions were observed. Fixture cleanup left zero test Stocks from the smoke run. This was automated smoke coverage. Developer manual acceptance and representative HTTP performance remain pending.

## Representative HTTP performance plan

Use a verified isolated PostgreSQL database with production-build assets and a loopback HTTP application. Enable the feature only in that process. Use real authenticated sessions and CSRF, representative worker/qualification and Stock volumes, and new eligible empty headers for successful samples. Run warm-ups separately and independently sample valid and capacity/availability-rejected requests at 1, 10 and 40 items. Include a representative concurrent profile. Time from HTTP submission to reading the response body, validate status and creation outcome, and record sample sizes, p50, p95 and the percentage within five seconds for each group. Use the proposal threshold of at least 95%. Existing Phase 2 service-only measurements do not establish this HTTP target.

## Proposed isolated demo work

1. During the next approved phase, verify the actual database is `iomdms_weekly_stock_demo` before any fixture operation. Inspect its existing records and preserve its sequence history and historical StockItems.
2. The previous launcher at `%TEMP%\iomdms-weekly-stock-demo\Start-WeeklyStockDemo.ps1` already sets `APP_ENV=local` and the isolated database on loopback port 8019. Opt in with the process-scoped feature flag for that launcher and verify both database identity and feature exposure. Keep normal environment files unchanged.
3. Add distinct empty Planned headers for valid single-type and multi-type allocations, a zero or low capacity limit, an approved weekly cap, approved unavailability and conflicting approvals. Use dates relative to the Sri Lanka production week and existing zone assignment coverage.
4. Add valid worker/Net Type qualification rows for new fixtures. Seed an eligible same-zone alternative without a header, one with a matching empty header and one requiring edit. Include a populated and cross-zone worker for exclusion.
5. Keep Anusha's earlier 26-item fixture and the historical Discontinued type intact. Any reuse of the old ephemeral generation procedure must supply valid qualifications and availability and call the four-argument `GenerateStockItems` writer. Use new headers for new allocations.

## Remaining work

Phase 4 should perform approved isolated demo setup and focused browser verification against the full workflow. Phase 5 should record developer acceptance, representative HTTP performance, and final integration readiness. D3 endpoint integration, any production exposure decision, and label and correction policies remain pending.

[Phase 2 technical report](scrum-31-allocation-backend-phase-2-report.md) · [Shared workforce contract](../integration/scrum-31-workforce-allocation-contract.md)
