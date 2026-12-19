# SCRUM-21 — Authentication hardening and regression test report

- **Version:** 1.3, consolidated local delivery
- **Date:** 10 December 2026
- **Branch:** `work/vismal`
- **Starting commit:** `dfd6485fdaab5d6cb1370cb4e222bf5d79d3653b`
- **Scope:** IOMDMS identity settings, session revocation, Fortify recovery and sensitive account writes. This report does not claim production deployment acceptance.

## Confirmed findings and corrections

| ID     | Confirmed finding                                                                                                                                                                                      | Correction and verification                                                                                                                                                                                                                                                                                 |
| ------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| S21-01 | Profile rules accepted 255-character names and emails despite confirmed 160/254-character limits; their uniqueness check was case sensitive.                                                           | Validation now uses 160/254 limits, excludes the current UUID, and checks `LOWER(email)`. The confirmed unique index remains the final race guard; a PostgreSQL `23505` email conflict becomes a field error. Focused profile tests passed.                                                                 |
| S21-02 | The session middleware silently rebound a missing or mismatched fingerprint when no prior deactivation audit existed.                                                                                  | Fingerprints now fail closed. A legitimate Fortify login creates one; a missing or old fingerprint expires the session. Focused missing-fingerprint and stale-session tests passed.                                                                                                                         |
| S21-03 | The old fingerprint relied on `remember_token`; ordinary Fortify logout can rotate that token, invalidating unrelated signed-in sessions. Password changes did not consistently revoke other sessions. | Fingerprints now include the stored password hash and the count of committed deactivation audits, rather than the remember token. Password changes rotate the remember token and refresh only the current session fingerprint. Password resets use Fortify's token rotation. Focused tests passed.          |
| S21-04 | Profile and password writes, Admin account create/edit, and Fortify two-factor setting changes could use an actor loaded before waiting for a database row lock.                                       | These writes now recheck active state at the write boundary. Admin writes also recheck verified Admin role and acquire lifecycle's advisory lock before actor and target rows to prevent opposing edit deadlocks. Two-factor writes use a narrow locked middleware transaction. Focused regressions passed. |
| S21-05 | A deactivated account could attempt a valid password reset, and a pending two-factor challenge could continue after account deactivation.                                                              | Reset action rechecks and locks the account before changing its password. The session middleware rejects an inactive challenged account before Fortify consumes a code and checks the final authenticated response again. Focused tests passed.                                                             |

Profile email identity changes clear verification and request a new verification email. Case-only email changes preserve verification. Profile identity and Admin identity edits remain constrained by the existing PostgreSQL case-insensitive unique index. No profile photo, unrelated personal fields, schema change, or alternative authentication system was added.

## Session invalidation contract

An active account must present a session fingerprint created at a successful login. The fingerprint derives from its UUID, current password hash, and committed deactivation-audit count. A missing or mismatched value logs out the current device, invalidates that session, and regenerates its CSRF token. Deactivation rotates the remember token and writes the audit in one transaction. Reactivation does not restore earlier sessions. Password changes and resets invalidate older sessions; a password change refreshes only the requesting session. Ordinary logout invalidates its own session and Fortify expires its remember cookie; other active sessions keep their fingerprint. Fortify's remember-token rotation also invalidates earlier remember cookies. Fresh login remains available to active accounts.

This change intentionally expires sessions created before deployment of the new fingerprint format. The audit count query runs on each authenticated request and the confirmed schema has no entity/action index on `audit_logs`; production scale and retention behavior need review before deployment. Audit history must remain append-only for this contract. A shared session backend is still required across application nodes.

## Authentication and concurrency review

Existing tests cover login rejection and throttling, signed email verification, password confirmation for two-factor settings, two-factor code and recovery login, role protection, and session fixation rotation. Fortify configuration retains five login attempts per minute, five two-factor attempts per minute, 60-second reset-link throttling and a 60-minute reset-token lifetime. New tests cover reset expiry, single use, deactivated reset denial, password-related session revocation and deactivation during a two-factor challenge. Standard web middleware remains responsible for CSRF; no exception or bypass was added. User secrets remain hidden from serialization, and lifecycle audits contain no credential values.

The ten genuine concurrent lifecycle HTTP trials accepted in SCRUM-19 remain evidence for the advisory-lock path. SCRUM-21 also ran four independent, genuine concurrent HTTP trials against `iomdms_test`. Two PHP servers on ports 8021 and 8022 processed separate authenticated request-worker processes. A coordinator PostgreSQL transaction held the affected user row; an authorized Admin deactivation request reached the row lock first, then the affected user's sensitive write reached its lock. `pg_stat_activity` showed two lock waiters before the coordinator released the row. All requests used normal CSRF protection. The results were:

| Trial                                                     | Lock waiters | Deactivation HTTP | Sensitive write HTTP | Final state                                             |
| --------------------------------------------------------- | -----------: | ----------------: | -------------------: | ------------------------------------------------------- |
| Admin identity edit after its actor was deactivated       |            2 |               302 |                  401 | Target unchanged; no edit audit; one deactivation audit |
| Personal profile update after its account was deactivated |            2 |               302 |                  401 | Profile unchanged; one deactivation audit               |
| Password update after its account was deactivated         |            2 |               302 |                  401 | Password hash unchanged; one deactivation audit         |
| Two-factor enable after its account was deactivated       |            2 |               302 |                  401 | Two-factor secret unchanged; one deactivation audit     |

Each trial was independent and completed without an application HTTP 500. A preliminary harness request used the wrong password route and returned HTTP 405; it was excluded, the test fixtures were cleaned, and the corrected four-trial run passed. The temporary harness initially encountered a cleanup foreign-key restriction, which was resolved by deleting its own audit rows before its own users. Neither harness issue was an application authorization failure. All final test fixtures, their audit rows and temporary HTTP servers were removed. These four trials cover distinct sensitive write paths; further repetitions were not needed because the same ordering and recheck mechanism was observed. All authenticated D2/D3 operational writes should recheck actor account state after acquiring their own locks and use an ordering compatible with lifecycle's advisory lock, actor row, then target row. No teammate module was changed.

## Automated and environment evidence

| Check                                                        | Result                                                                |
| ------------------------------------------------------------ | --------------------------------------------------------------------- |
| Focused authentication, profile, lifecycle and account tests | PASS — 51 tests, 313 assertions; additional conflict test passed      |
| Complete regression                                          | PASS — 130 tests, 698 assertions; zero failures or skips              |
| Laravel Pint                                                 | PASS — dirty PHP files formatted                                      |
| PHPStan                                                      | PASS — zero errors, 512 MB limit                                      |
| Vite Plus formatting and lint                                | PASS — 103 formatted files, 89 linted files                           |
| TypeScript                                                   | PASS — `tsc --noEmit`                                                 |
| Production build                                             | PASS — existing optional font-fallback and plugin timing notices only |
| Git whitespace                                               | PASS — `git diff --check`                                             |

The test configuration targets PostgreSQL `iomdms_test`; its reset guard checks both configured and actual database identity before destructive setup. The concurrency harness independently checked the live database identity and initial empty user/audit baseline before creating its synthetic fixtures. After all four trials, read-only `db:show --counts` again showed 35 domain tables, seven migration rows, zero users, zero audits and zero discrepancies in `iomdms_test`. The ordinary `iomdms` database retained its accepted five-user baseline and was never written.

Before demo fixture changes, `demo.ps1 verify` identified `iomdms_vismal_demo` with 35 domain tables, seven migrations, 17 existing users and nine audits. A new custom-format backup, `iomdms_vismal_demo-e3c019810c91.dump`, passed archive listing and restore-file validation; its independently rechecked SHA-256 is `725144490df46d17eb6ff5240206d99dbf3563bc76b86b4b6a68cf0c99708a2b`. Nine dedicated `scrum21.*` synthetic accounts were added in one guarded transaction. The 17 pre-existing user rows retained their before/after SHA-256 fingerprint `a4edc42b3189aca843f22b6440de6bff42cf45bee273bc6bea392041952a5fe4`; the nine existing audit rows retained fingerprint `ac104c5b87880719ed5446050f0e4f2fb9840454e8f5da68ab1b1c58cb78c3da`. The demo now has 26 users. Its PHP server was restarted on port 8020; `/login` returned HTTP 200, and a dedicated Admin fixture completed login with a non-null session identity. No credentials or reset tokens are recorded in this report. The confirmed schema and migration ledger were not changed. The final read-only sequence verification is recorded below.

The local session driver is `file`, which does not prove cross-node invalidation. Local inspection found no Redis or Memcached PHP extension, no local Redis or Memcached executable, and no listener on ports 6379 or 11211. The confirmed PostgreSQL schema has no sessions or cache table. A compatible shared backend is therefore unavailable in this environment; no new service or migration was installed. Recommend a managed Redis service with an approved `phpredis` extension for production. SCRUM-82 should configure `SESSION_DRIVER=redis`, a shared `SESSION_CONNECTION`, `REDIS_CLIENT=phpredis`, the same Redis host/port/authentication and key prefix on every node, the same `APP_KEY` and session cookie settings, HTTPS, `SESSION_SECURE_COOKIE=true`, `SESSION_HTTP_ONLY=true`, an appropriate `SESSION_SAME_SITE`, `APP_DEBUG=false`, protected secrets and a real mail transport. Use a separate Redis database or prefix for acceptance testing.

For cross-process acceptance, start two application processes using the same isolated Redis store and application key, sign in on process A, send the same session cookie to process B and confirm the identity, then deactivate and reactivate the account while B holds the old session. Confirm B is denied; repeat for password change, password reset, remember cookie and ordinary logout, checking that only the intended sessions are revoked. Capture actual HTTP and Redis evidence. The successful file-session contention tests above are **not** shared-session or production deployment verification.

## Developer manual acceptance

The demo is running at `http://127.0.0.1:8020`; each path below is relative to that base URL. Dedicated fixture labels and their credentials are supplied separately, outside this file. The verified backup predates these fixture changes. Vismal confirmed all ten browser checks passed on 10 December 2026.

### M01 — Valid profile name

1. Sign in as the **Profile** fixture at `/login` and open `/settings/profile`.
2. Change only the name to a value of at most 160 characters and press **Save**.
3. Refresh the page. Expect the name to persist and the email to remain verified.

### M02 — Profile limits and case-insensitive uniqueness

1. As **Profile**, open `/settings/profile` and submit a name with 161 characters. Expect an inline name error and no persisted change.
2. Submit an email over 254 characters. Expect an inline email error and no persisted change.
3. Submit another SCRUM-21 fixture's email with different letter case. Expect an inline email conflict and no persisted change.

### M03 — Email reverification

1. As **Profile**, change the email at `/settings/profile` to an unused synthetic address and save.
2. Expect verification status to clear and `/dashboard` to direct the account to the verification prompt.
3. Find the new verification message in the local mail log, open its link and expect protected workspace access to resume. Keep the link outside project documentation.

### M04 — Case-only email edit

1. After **Profile** is verified, change only the casing of its current email at `/settings/profile` and save.
2. Expect the account to remain verified and no additional verification message to be generated.

### M05 — Password change revokes other sessions

1. Sign in as **Password** in two separate browser profiles at `/login`.
2. In the first profile, open `/settings/security`, enter the current password and a new strong synthetic password, then press **Save**.
3. Expect the first session to remain usable. Refresh the second profile; expect a login redirect. Sign in with the new password and expect success; the old password must fail.

### M06 — Password reset is single use

1. Sign in as **Reset** in a browser profile, including **Remember me**, then use a separate profile to open `/login` and its **Forgot password?** dialog.
2. Request a reset for **Reset**. Obtain the local mail-log link and set a new strong synthetic password.
3. Expect the earlier session and remember cookie to fail on the next request. Reopen the same reset link and expect rejection. Sign in with the new password and expect success. Keep the link outside project documentation.

### M07 — Deactivate, reactivate, then revisit an old session

1. Sign in as **Lifecycle** with **Remember me** at `/login`. In another browser profile, sign in as **Admin Operator** and open `/admin/user-accounts`.
2. Deactivate **Lifecycle** with a reason, then reactivate it before refreshing the old **Lifecycle** browser.
3. Expect its old session and remember cookie to remain denied. A fresh login should succeed after reactivation.

### M08 — Deactivation during two-factor challenge

1. Submit **Two Factor** credentials at `/login` and pause at `/two-factor-challenge` without entering a code.
2. As **Admin Operator**, deactivate **Two Factor** at `/admin/user-accounts` with a reason.
3. Enter the separately supplied synthetic recovery code in the pending challenge. Expect no authenticated session. The code must not be consumed by this denied attempt.

### M09 — One-device logout and history

1. Sign in as **Session** in two separate browser profiles at `/login`.
2. Log out in the first profile. Expect `/session-status` there to return `identity: null`; browser Back must not restore protected content.
3. Refresh the second profile. Expect it to remain signed in.

### M10 — Denied stale-actor actions and visible audit behavior

1. Sign in as **Race Admin** in one profile and prepare an identity edit of **Race User** at `/admin/user-accounts`, including the edit confirmation checkbox, without submitting it. Sign in as **Admin Operator** in another profile and deactivate **Race Admin**.
2. Submit the stale edit. Expect denial and no target identity change or account-edit audit.
3. Repeat with **Race User** preparing a profile edit at `/settings/profile` and a password edit at `/settings/security`, then have **Admin Operator** deactivate the account before submission. Expect denial with no profile or password change. The four actual concurrent HTTP trials above separately verify the lock-wait race; these browser steps check the user-facing result.

## Changed files and checkpoint

- Application: `app/Actions/Fortify/ResetUserPassword.php`, `app/Actions/LockAdministratorForAccountWrite.php`, `app/Concerns/ProfileValidationRules.php`, `app/Http/Controllers/Admin/AccountController.php`, `app/Http/Controllers/Admin/AccountLifecycleController.php`, `app/Http/Controllers/Settings/ProfileController.php`, `app/Http/Controllers/Settings/SecurityController.php`, `app/Http/Middleware/EnforceActiveAccountSession.php`, `app/Http/Requests/Settings/ProfileUpdateRequest.php`, `app/Models/User.php`, `app/Providers/AppServiceProvider.php`, `app/Providers/FortifyServiceProvider.php`.
- Tests: `tests/Feature/AccountLifecycleTest.php`, `tests/Feature/AdminAccountAdministrationTest.php`, `tests/Feature/Auth/EmailVerificationTest.php`, `tests/Feature/Auth/PasswordResetTest.php`, `tests/Feature/AuthenticationSessionTest.php`, `tests/Feature/Settings/ProfileUpdateTest.php`, `tests/Feature/Settings/SecurityTest.php`, `tests/TestCase.php`.
- Documentation: this report.

## Final acceptance evidence

| Check                                                | Result  | Evidence                                                                                                                                                                                                                                                                                                                                                                                                  |
| ---------------------------------------------------- | ------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| M01 — Valid profile name                             | PASS    | Developer-confirmed browser check.                                                                                                                                                                                                                                                                                                                                                                        |
| M02 — Profile limits and case-insensitive uniqueness | PASS    | Developer-confirmed browser check.                                                                                                                                                                                                                                                                                                                                                                        |
| M03 — Email reverification                           | PASS    | Developer-confirmed browser check using the local mail flow.                                                                                                                                                                                                                                                                                                                                              |
| M04 — Case-only email edit                           | PASS    | Developer-confirmed browser check.                                                                                                                                                                                                                                                                                                                                                                        |
| M05 — Password change and session revocation         | PASS    | Developer-confirmed browser check.                                                                                                                                                                                                                                                                                                                                                                        |
| M06 — Single-use password reset                      | PASS    | Developer-confirmed browser check.                                                                                                                                                                                                                                                                                                                                                                        |
| M07 — Deactivation and reactivation                  | PASS    | Developer-confirmed browser check.                                                                                                                                                                                                                                                                                                                                                                        |
| M08 — Pending two-factor challenge                   | PASS    | Developer confirmed the sign-in denial. A read-only comparison confirmed that the originally issued synthetic recovery code remains stored.                                                                                                                                                                                                                                                               |
| M09 — One-device logout and browser history          | PASS    | Developer-confirmed browser check.                                                                                                                                                                                                                                                                                                                                                                        |
| M10 — Stale Admin, profile and password writes       | PASS    | Developer confirmed the browser denials. No identity-edit audit by Race Admin was recorded at or after its deactivation. The two earlier audited edits reconcile with each other and with Race User's current identity. Race User's password still verifies against its original synthetic value. Both race fixtures are deactivated.                                                                     |
| Regression, concurrency and quality                  | PASS    | Retained 130 tests and 698 assertions, four concurrent HTTP trials with two lock waiters each, one committed deactivation audit per trial, denied writes and unchanged protected data. Established quality checks passed.                                                                                                                                                                                 |
| Database preservation and net-number state           | PASS    | Live data comparison against checksum-verified archives found no differences in original development domain records or demo operational tables. Demo's original 17 user rows and nine audit rows match their recorded fingerprints. All three databases have 35 domain tables and seven migration entries. Test domain tables are empty. Every net-number sequence read last_value=1 and is_called=false. |
| Production-compatible shared-session verification    | BLOCKED | Redis and Memcached services and PHP extensions are unavailable locally. The confirmed schema has no sessions table. The SCRUM-82 shared Redis procedure above remains the proposed deployment verification.                                                                                                                                                                                              |

The database captures current values and committed audits. It cannot independently reconstruct the order of browser clicks, HTTP responses, token or cookie behavior, or an unaudited profile change that was later reverted. Those observations remain supported by developer acceptance and the recorded automated and concurrent HTTP evidence. The two earlier fixture edits occurred while Race Admin was still active and are accounted for in the final identity comparison. Recovery code and password checks returned only boolean outcomes.

Vismal approved local technical delivery on the recorded evidence and explicitly approved deferring production-compatible shared-session verification to SCRUM-82. The Redis verification procedure above remains pending. The session fingerprint still depends on append-only deactivation audits, and query cost and retention behavior remain deployment review items.

### Findings from the previous commit review

| Finding                                      | Review outcome                                                                                                                                                                                                                                                                                                                                                                                                                                                                                     |
| -------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Revocation during a sensitive write          | **FAIL — code review.** Admin account creation and editing, personal profile updates, and password updates do not compare the request's session fingerprint with the current fingerprint under the write lock. An already admitted request can pass the active-account check after a revocation if the account is active at write time. Middleware checks after the response cannot reverse a committed write. The accepted contention trials tested deactivation with the account still inactive. |
| Revocation during a pending two-factor login | **FAIL — code review.** The pending challenge checks active status without binding the password step to the account's session fingerprint. Reactivation or a password change between authentication steps can leave the pending challenge usable. M08 verified denial while the account remained inactive.                                                                                                                                                                                         |

**Release recommendation:** Hold the commit until the application checks the session fingerprint under the affected write locks and binds pending two-factor challenges to the security state established at password verification. Add focused coverage for those cases before refreshing the regression evidence. These findings are based on source review. The previously recorded browser, contention and regression results remain valid within their tested scope.

The full SCRUM-21 inventory above consists of twelve application files, eight test files and this report. The progress audit remains untracked and excluded.

### Corrections and final verification

The write transactions checked role, verification and account status but did not verify that the session admitted to the request was still current. Admin account creation and identity editing, lifecycle changes, profile edits, password changes and Fortify two-factor settings writes now check the session fingerprint against the locked account before mutation. Admin writes keep the advisory-lock, actor-row and target-row order. Password updates compute the current device's replacement fingerprint while holding the account lock. Password reset retains its separate token-based flow.

Fortify now captures the pending challenge fingerprint when it verifies the password under the user row lock. The fingerprint includes the session security state and the current two-factor configuration and recovery set. The challenge acquires the same row lock and checks the saved fingerprint before Fortify validates or consumes a recovery code or signs the user in. Invalid challenge state is cleared. The regression covers deactivation and reactivation, password changes and resets, recovery-code preservation, fresh sign-in and ordinary one-device logout.

| Verification                                           | Result                                                                                                                                                                                                                                                                                                                                                                  |
| ------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Focused authentication and sensitive writes            | PASS — 63 tests, 408 assertions                                                                                                                                                                                                                                                                                                                                         |
| Full guarded regression                                | PASS — 135 tests, 749 assertions                                                                                                                                                                                                                                                                                                                                        |
| Real overlapping password and Admin edit requests      | PASS — separate authenticated sessions and PHP processes. PostgreSQL showed one Admin edit waiting on the coordinator advisory lock. The password update returned 302 and committed while the edit waited. After release, the edit returned 401, the target identity was unchanged, and no edit audit or partial write was committed.                                   |
| HTTP Admin edit with coordinated deactivate/reactivate | PASS — PostgreSQL showed one advisory-lock waiter. The coordinator committed the two lifecycle transitions and their audit records before releasing the stale HTTP edit, which returned 401. The actor was active, the target was unchanged and no edit audit was committed. The lifecycle transitions in this trial were coordinated SQL writes on synthetic fixtures. |

The full regression passed before a final challenge cleanup adjustment prompted by PHPStan. The adjustment clears pending state when Fortify establishes the authenticated user. The focused authentication suite then passed again with 18 tests and 146 assertions. Pint, PHPStan, TypeScript, Vite Plus formatting and lint, production build, report formatting and Git whitespace checks passed.

The temporary HTTP servers were stopped and test fixtures were removed. Read-only inspection confirmed 35 empty domain tables, seven migration entries, zero reset tokens and an unused net-number sequence in `iomdms_test`. Development and demo databases were outside all write and test operations.

The historical M01–M10 and four HTTP trial results remain valid for their original scenarios. The new contention results cover the Admin identity edit path. Production-compatible shared Redis verification remains deferred to SCRUM-82 with developer approval. Review query cost and the dependency on append-only deactivation audits before deployment.

The targeted retest procedure was limited to the affected manual checks:

- **M05** — Change a password with two browser sessions. Confirm the current session stays signed in and the other loses access.
- **M08** — Start a two-factor sign-in, then deactivate and reactivate the account before completing the challenge. Repeat after a password change or reset. Confirm the old challenge requires a fresh password step and a previously unconsumed recovery code still works on a fresh challenge.
- **M10** — Recheck stale Admin identity and personal settings submissions after revocation. Confirm the denied changes are absent. Use the contention results above for the write-lock ordering evidence.

### Developer acceptance and final checkpoint

Vismal Kethmika confirmed all six scenarios below on the corrected demo. The original ten developer-confirmed checks remain accepted.

| Scenario                                                                                | Result |
| --------------------------------------------------------------------------------------- | ------ |
| M05 — Password change revokes the other session                                         | PASS   |
| M08-A — Pending challenge rejected after deactivation and reactivation                  | PASS   |
| M08-B — Pending challenge rejected after password reset. Fresh authentication succeeded | PASS   |
| M10-A — Stale Admin identity edit denied                                                | PASS   |
| M10-B — Stale personal profile edit denied                                              | PASS   |
| M10-C — Stale password change denied                                                    | PASS   |

The final full regression ran after the challenge-cleanup adjustment on verified PostgreSQL `iomdms_test` and passed **135 tests and 749 assertions**. The preceding focused authentication result was **18 tests and 146 assertions**. Pint, PHPStan at 512 MB, TypeScript, Vite Plus formatting (104 files) and lint (89 files), production build, Markdown formatting and Git whitespace checks passed. The earlier build notices about optional font fallbacks and plugin timings remain non-blocking. The six HTTP contention trials remain recorded above. Five used a second HTTP request for revocation. One used a PostgreSQL coordinator for revocation with the stale HTTP request waiting on its lock.

Read-only demo inspection confirmed that the original synthetic recovery code was replaced, consistent with the developer-confirmed successful fresh challenge. Race User's identity matches its last accepted audit state, its password still verifies against the original synthetic value, and no new targeted account-edit audit appeared during the retest period. Database state alone cannot establish which browser submission consumed the recovery code. The original 17 demo users and nine audits still match their recorded fingerprints. Development records and demo operational records match verified archives. All three databases have 35 domain tables, seven migration entries and unused net-number sequences (`last_value=1`, `is_called=false`). The test database contains zero domain rows and reset tokens.

The review confirmed write-lock fingerprint enforcement for account creation and identity editing, lifecycle, profile, password and two-factor settings writes. It also confirmed that the pending two-factor challenge checks the security state captured at password verification under the user row lock before Fortify proceeds. The focused tests confirmed that rejected challenges preserve recovery codes and leave the session unauthenticated.

**Prior release blocker, corrected below.** Admin setup-link resend is a separate authenticated write. It checks the cached actor and target, then invokes the password broker without reacquiring those rows or rechecking the acting session's fingerprint. The broker writes a reset token before returning the response. A request admitted before the Admin's revocation can therefore reach token issuance after revocation. The post-response session check cannot undo the token write or notification. This finding is based on source review and was outside the six browser retest scenarios. Before delivery, guard setup-link issuance using the established lock order and current actor and target state, and verify with focused coverage that revocation prevents token persistence and notification.

### Consolidated mutation review and delivery

| Routes reviewed                                                          | Final authorization or security boundary                                                                                                                                                                                                                                                                                                                  |
| ------------------------------------------------------------------------ | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Admin account create, identity edit, setup-link resend, lifecycle status | A shared authorization check takes the established advisory lock, reloads and locks the acting Admin, and checks current role, verification, status, and the original session fingerprint. Resend also locks and reloads the target before issuing setup credentials or dispatching notifications. Account creation uses the same guarded setup issuance. |
| Personal profile and password update                                     | The account row is locked before the original session fingerprint is checked. Email and password changes invalidate outstanding reset links. Deactivation also invalidates reset links.                                                                                                                                                                   |
| Forgot password and reset password                                       | Fortify uses the current active account. The account row lock covers token issuance or validation through token consumption, preventing two competing reset requests from both succeeding.                                                                                                                                                                |
| Email verify, verification resend and password confirmation              | The session check and account refresh run under a row lock before Fortify verifies the signed address, dispatches a verification message or confirms the password.                                                                                                                                                                                        |
| Password sign-in, two-factor challenge and logout                        | Session binding uses the security state captured during the password check. The challenge is checked under lock before recovery or sign-in. Remembered sign-in checks the current token under lock when binding the session. Logout preserves the accepted one-device session behavior.                                                                   |
| Two-factor enable, confirmation, disable and recovery-code regeneration  | The account row lock covers the session check and Fortify's write.                                                                                                                                                                                                                                                                                        |

The revoked-Admin feature test confirmed no reset token and no setup notifications. The stale-address verification test confirmed the old signed link could not verify the changed address. The deactivation and password-change regressions confirmed earlier reset links were invalidated.

| Additional contention trial                                 | Result                                                                                                                                                                                                  |
| ----------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Admin setup resend versus password-based session revocation | PASS. PostgreSQL showed one advisory-lock waiter. The password update on the second PHP server returned 302 and committed first. The resend returned 401 with zero target reset tokens and zero audits. |
| Two reset requests against one token                        | PASS. Two account-row lock waiters were observed. One request returned 200, one returned 422, only the winner's password was stored, and the token was consumed.                                        |

The original ten manual checks, six targeted browser scenarios and six prior contention trials remain accepted. The two additional trials used only the guarded test database and synthetic sessions. The normal user interface and accepted manual flows are unchanged.

Production shared Redis verification remains deferred to SCRUM-82 with developer approval. Retain the planned cross-process procedure and review audit retention and the fingerprint query cost before deployment.

**Final regression and quality:** 138 tests and 758 assertions passed on verified PostgreSQL `iomdms_test`. Pint, PHPStan at 512 MB, TypeScript, Vite Plus formatting and lint, the production build, Markdown formatting and Git whitespace checks passed.

**Delivery checkpoint:** The approved candidate contains 21 files. All application edits are PHP and preserve the confirmed schema. Final testing used only `iomdms_test`. The temporary HTTP workers and fixtures were removed.
