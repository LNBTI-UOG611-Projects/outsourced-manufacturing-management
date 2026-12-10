# SCRUM-19 — Staff profile and account lifecycle test report

- **Date:** 10 December 2026
- **Branch:** `work/vismal`
- **Starting commit:** `1934c760deff6b655ee36a64f973a75eb6251d6b`
- **Status:** Accepted for local technical delivery; M01–M10 and final concurrency verification passed

## Scope and business rules

The Admin account list now displays identity, role, login account status, email verification, and a separate staff profile state. A profile is structurally complete only when `company_staff` and the role's required subtype row exist. Staff marked inactive are shown separately. The Admin identity needs no `company_staff` row. Employee code, contact number, Worker zone, and Driver licence appear only when stored. A recorded profile is **not** a statement of operational eligibility. No staff record or operational registration is created by this work.

An active, verified Admin may activate or deactivate an account with explicit confirmation and a 10–1000 character reason. The request includes the status the Admin saw; a stale or repeated request fails. Self-deactivation is rejected. A PostgreSQL transaction advisory lock serializes Admin status changes. After acquiring it, the controller reloads and locks the acting Admin to recheck active, verified Admin authorization, then locks the target and checks the active Admin count. Status and the non-secret audit record commit or roll back together. Deactivation rotates the remember token; activation does not change staff status, assignments, UUIDs, or historical records. Accounts with operational commitments can still be deactivated.

The self-service physical profile deletion route, controller action, and UI were removed. Personal profile editing and security settings remain available. There is no account purge or role-change endpoint.

## UI and provisioning boundary

The account page follows the pinned D2 examples `26f93095a30d818dd34937954daaedb04e89356f`: brand-blue heading, navy table header, rounded container, semantic profile/account badges, light confirmation dialog, existing controls, and bottom-right notices. Pagination remains outside the table. Desktop and tablet application shells are unchanged; the office phone restriction remains in their shared layout. The new account column scrolls within the table container if the available tablet width is narrow.

The pinned D3 reference `b480bba5e4ceeaee74e2f101f0929d10bf4797fc` does not contain the workforce registration implementation. The confirmed SQL currently requires `company_staff` for Manager, Supervisor, Driver, and Worker subtype rows; the Worker subtype also requires a zone and address. D3 remains responsible for provisioning and validating workforce registration, qualifications, capacity, locations, and availability. D2's manufacturing contracts require the correct role, active account and staff, appropriate subtype, and authorized zone/assignment. This implementation reads profile rows but does not duplicate D2 or D3 operations.

## Responsibilities and session enforcement

The confirmation dialog counts scheduled or in-progress Driver routes, scheduled or active Supervisor/Manager zone assignments, and planned or in-progress Worker stock headers. It does not disclose GPS traces or earnings. Driver handover/discrepancy custody and individual Worker stock-item custody are explicitly marked **unknown** pending authorized operational review. Deactivation never cancels or reassigns work, transfers stock, or resolves custody. A failed responsibility lookup is presented as unavailable rather than clear.

The existing Fortify active-account login gate remains. New middleware also checks account status and a session fingerprint on every web request, including the session-status endpoint and after a login or two-factor challenge. Deactivation rotates the remember token atomically with status and audit. Old authenticated sessions fail on their next request, and their old fingerprint remains invalid after reactivation. Remember-me cookies are invalidated by token rotation; stale sessions are logged out without rotating the new token again. Existing sessions without a fingerprint are initialized only for accounts without a prior deactivation audit. The browser's existing focus and cross-tab revalidation uses the session-status response; an already rendered page may remain visible until its next request or focus check. The check uses Laravel's session API and is storage-driver independent. The repository's confirmed SQL does not provision a persistent `sessions` table, so database-backed session storage was not exercised; a supported shared session store and deployment behavior remain for SCRUM-21 review. No schema was changed.

## Automated and quality verification

Tests use only the guarded PostgreSQL `iomdms_test` database. The test reset guard checks the actual connected database name before rebuilding its schema. The accepted pre-task baseline was **107 tests and 586 assertions**; the developer-accepted pre-correction SCRUM-19 result was **115 tests and 629 assertions**. After the focused stale-actor correction and new session tests, the full regression passed **118 tests and 647 assertions**. The lifecycle tests cover profile states, authorization and input validation, deactivation/reactivation, stale and opposing Admin requests, audit content and rollback, active/revoked session denial, stock preservation, and unknown custody warnings. Existing account, session, role, and profile tests were updated for the no-delete policy and request-time session revocation.

| Check                         | Result                                          |
| ----------------------------- | ----------------------------------------------- |
| Full PHP regression           | PASS — 118 tests, 647 assertions, zero failures |
| Laravel Pint                  | PASS                                            |
| PHPStan, 512 MB               | PASS — zero errors                              |
| TypeScript                    | PASS                                            |
| Vite Plus formatting and lint | PASS — 103 formatted files, 89 linted files     |
| Production build              | PASS                                            |
| Git whitespace                | PASS                                            |

The production build reported only its existing optional font fallback and plugin timing notices. Before manual fixtures, a new verified custom-format demo archive `iomdms_vismal_demo-d278fbc4d184.dump` was created with SHA-256 `45330a0292e15a1dcc4f2b2a169d071f37d13bd96fd65c06353987f779353001`. Nine dedicated synthetic SCRUM-19 accounts were prepared in `iomdms_vismal_demo`; all eight pre-existing account rows matched their before-fixture SHA-256 fingerprint `609458aafe9b9a45ffcaaa9a1144156ff20191f89c98cbcf52cee184e5888f57` immediately after preparation. Developer manual changes were then accepted and preserved. Final read-only inspection found 17 demo accounts, including the five original `demo.*` accounts and nine SCRUM-19 fixtures. The ordinary `iomdms` database still has five users, no SCRUM-19 fixtures and seven migration entries. No development or demo writes were made during the final concurrency experiment.

## Developer manual acceptance checklist

Vismal confirmed **all ten checks passed on 10 December 2026**. These are developer-confirmed manual outcomes, separate from automated execution. The Manager in M02 displayed **“Profile recorded”** with employee code `S19-M-001`, which is accepted. M05 included self-deactivation protection. Profile photo and additional personal information are outside this acceptance scope. Synthetic fixtures remain in `iomdms_vismal_demo`; the pre-fixture backup was verified before fixture creation, and the original demo accounts were preserved.

| ID  | Check                                                                                        | Expected result                                                               | Status                     |
| --- | -------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------- | -------------------------- |
| M01 | Open the account list as an active verified Admin on desktop/tablet                          | Profile states and styling remain readable                                    | PASS (developer-confirmed) |
| M02 | Inspect Manager, Supervisor, Driver, and Worker identities with and without staff rows       | Missing subtype is incomplete; inactive staff is distinct from account status | PASS (developer-confirmed) |
| M03 | Deactivate a synthetic non-Admin with a reason and confirmation                              | Status changes; audit and brief notice appear                                 | PASS (developer-confirmed) |
| M04 | Retry a stale deactivation request                                                           | Validation error; no second audit                                             | PASS (developer-confirmed) |
| M05 | Attempt Admin self-deactivation and opposing Admin status changes                            | No self-deactivation; at least one active Admin remains                       | PASS (developer-confirmed) |
| M06 | Use an already signed-in session and remember-me cookie after deactivation                   | Protected request is denied; old session stays denied after reactivation      | PASS (developer-confirmed) |
| M07 | Reactivate a synthetic account                                                               | Login returns with fresh authentication; staff status stays unchanged         | PASS (developer-confirmed) |
| M08 | Review a Driver/Worker with outstanding or ambiguous custody                                 | Warning is shown; operational work is not changed automatically               | PASS (developer-confirmed) |
| M09 | Visit profile/security settings and attempt the former delete URL                            | Settings work; delete request is rejected                                     | PASS (developer-confirmed) |
| M10 | Try Manager, Supervisor, Driver, Worker, unverified, and guest access to lifecycle endpoints | Only an active verified Admin succeeds                                        | PASS (developer-confirmed) |

## Final focused concurrency and session verification

The first review found a material stale-actor gap: the controller authorized the actor before waiting on the advisory lock but did not reload that actor afterward. With more than two active Admins, a request already waiting on the lock could have changed another account after its actor was deactivated. The controller now reloads and locks the actor **after** acquiring transaction advisory lock `81219001`, checks the active/verified Admin conditions again, and only then locks and changes the target. A focused HTTP test covers a stale preloaded actor and confirms HTTP 403 with no target change or lifecycle audit.

The corrected code underwent **10 independent actual contention trials** against only `iomdms_test`. Each trial created exactly two committed, active, verified synthetic Admins. Separate PHP HTTP server processes on ports 8021 and 8022 held independently authenticated sessions. A coordinator PostgreSQL connection held advisory lock `81219001`; both authenticated opposing PUT requests were launched, and `pg_stat_activity` showed **two advisory-lock waiters** before the coordinator committed. Launch order alternated. The temporary harness required a same-origin browser header to pass Laravel's CSRF check; preliminary HTTP 419 attempts were discarded before the lock and are not counted as contention trials. The successful trials did not disable application CSRF protection.

HTTP 302 denotes the successful status-change redirect; HTTP 401 denotes the revoked actor's denied request. In **every** row below, two requests waited on the lock, exactly one Admin remained active, and exactly one deactivation audit committed. No partial status/audit write, HTTP 500, deadlock, transport error, or unhandled exception occurred.

| Trial | First launched | Admin A HTTP | Admin B HTTP | Active Admins | Deactivation audits |
| ----- | -------------- | ------------ | ------------ | ------------- | ------------------- |
| 1     | A              | 401          | 302          | 1             | 1                   |
| 2     | B              | 401          | 302          | 1             | 1                   |
| 3     | A              | 302          | 401          | 1             | 1                   |
| 4     | B              | 401          | 302          | 1             | 1                   |
| 5     | A              | 302          | 401          | 1             | 1                   |
| 6     | B              | 401          | 302          | 1             | 1                   |
| 7     | A              | 401          | 302          | 1             | 1                   |
| 8     | B              | 302          | 401          | 1             | 1                   |
| 9     | A              | 401          | 302          | 1             | 1                   |
| 10    | B              | 302          | 401          | 1             | 1                   |

Session review confirmed the lifecycle path rotates the target's remember token in the status transaction, compares a session fingerprint on each web request, and denies a mismatched session after any deactivation audit. New focused tests cover reactivation **before** the old session's next request, old remember-me cookie rejection, and fresh authentication after reactivation. Existing guest and unverified restrictions remain in the accepted suite and manual checks. The current implementation has not been verified against a production shared session store. The middleware also permits fingerprint rebinding when no deactivation audit exists; logout-driven token rotation and other non-lifecycle session invalidation remain for SCRUM-21 review.

After the final regression, read-only inspection confirmed `iomdms_test` was restored to its empty domain baseline: 35 domain tables, seven migrations, zero users, audits, discrepancy rows and stock items, and `iomdms.stock_item_net_no_seq` at `last_value=1`, `is_called=false`. No other test-database connection remained. The race fixtures were removed after each trial, and both temporary HTTP workers stopped. The temporary harness was deleted after verification.

The final focused verification changed only `app/Http/Controllers/Admin/AccountLifecycleController.php`, `tests/Feature/AccountLifecycleTest.php`, and this report. Other uncommitted SCRUM-19 implementation files were retained as they stood. The temporary race harness was outside the repository and was removed.

## Changed files

- `app/Http/Controllers/Admin/AccountController.php` — safe staff-profile projection.
- `app/Http/Controllers/Admin/AccountLifecycleController.php` — lifecycle API, audit, and responsibility warnings.
- `app/Http/Controllers/Settings/ProfileController.php` — removes physical deletion action.
- `app/Http/Middleware/EnforceActiveAccountSession.php` — request-time lifecycle enforcement.
- `app/Models/User.php` — session fingerprint.
- `app/Providers/AppServiceProvider.php` — fingerprint on successful login.
- `bootstrap/app.php` — web middleware registration.
- `routes/web.php` and `routes/settings.php` — protected lifecycle routes and removal of self-delete route.
- `resources/js/pages/admin/user-accounts.tsx` — profile states and lifecycle dialog.
- `resources/js/pages/settings/profile.tsx` and `resources/js/components/delete-user.tsx` — removal of self-delete UI.
- `tests/Feature/AccountLifecycleTest.php` — focused lifecycle coverage.
- `tests/Feature/AdminAccountAdministrationTest.php`, `tests/Feature/RoleAuthorizationTest.php`, and `tests/Feature/Settings/ProfileUpdateTest.php` — updated regression expectations.
- `docs/testing/scrum-19-staff-profile-account-state-test-report.md` — this report.

## Remaining integration work

SCRUM-21 should verify session handling with the intended production shared session backend and deployment settings, including non-lifecycle fingerprint rebinding and other in-flight authenticated writes. D3 workforce registration and D2 operational reconciliation must be integrated before profile completion can be treated as operational eligibility. Production mail delivery and HTTPS remain unverified. No schema, confirmed SQL, migration, dependency, main branch, or ordinary development record was changed.
