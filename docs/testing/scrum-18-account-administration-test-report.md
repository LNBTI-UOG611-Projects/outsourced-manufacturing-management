# SCRUM-18 — Admin account administration test report

- **Date:** 10 December 2026
- **Branch:** `work/vismal`
- **Status:** Developer accepted for SCRUM-18 delivery

## Scope and business rules

The Admin User Accounts page now provides a server-paginated list (15 accounts per page), name/email search, role toggle chips and an account-status filter, verification state, creation, identity editing, and setup-link retry. The account table uses a navy header, vertically stacked actions, and pagination outside the table surface. The light-themed create/edit dialog requires an explicit confirmation checkbox before saving an edit. Account action messages appear as brief, light-themed bottom-right toasts. Account queries use deterministic name and UUID ordering and return only the six fields needed by the interface. Search is bounded to 160 characters and escapes SQL wildcard characters.

The existing `auth`, `verified`, and `role:admin` route middleware remains in place. Each account action also checks that the actor is an active, verified Admin. Manager, Supervisor, Driver, Worker, inactive Admin, and guests cannot administer accounts. Public registration remains disabled. No delete, deactivation, role-change, credential-edit, or two-factor-edit endpoint was added.

Creation accepts a name up to 160 characters, an email up to 254 characters, and exactly one existing role. The account is active and unverified. A random undisclosed initial password is hashed by the existing User cast. The existing password broker sends a one-time password-reset link for initial setup; Laravel's verification notification sends a separate verification link. Both use the configured mail transport. Notification errors are reported server-side and displayed to Admin as a retryable delivery warning without exposing the token. A saved account is not silently rolled back when a later email delivery fails.

Identity edits change name and email only. The case-insensitive database email index is checked during validation and remains the final concurrency safeguard. A changed email identity clears verification and requests a new verification email; case-only spelling changes preserve verification. Relevant non-secret identity data, actor, entity ID, and server timestamp are written to `iomdms.audit_logs` in the same database transaction as each changed account. Unchanged edits create no audit entry.

## Provisioning boundary

The confirmed SQL permits a `system_users` identity without a subtype row. SCRUM-18 creates only this minimum valid identity and never invents a staff employee code, address, zone, qualification, capacity, license, or operational assignment. The account may authenticate after password setup and email verification, but it is **not operationally eligible** merely because it has a role. D3 must attach and validate workforce and location profiles before worker or supervisor operations. D2 must continue to require the relevant operational subtype and authorized assignment before manufacturing, custody, allocation, or earnings actions. SCRUM-19/21 must define deactivation, session revocation, retention, and safe role lifecycle policy. An Admin role can be assigned as an identity role; any later dependency on `admins` subtype membership must be reconciled at integration.

## Automated verification

Tests ran only against the guarded PostgreSQL `iomdms_test` connection. The reset guard verifies the actual connected name before destructive test setup. The focused account suite passed **9 tests and 97 assertions**. It covers authorization, pagination and filters, sensitive-field exclusion, supported roles, validation boundaries, case-insensitive duplicates, notification dispatch and failure handling, actual password establishment through the existing broker, email reverification, audit persistence, rollback when audit insert fails, and absence of fabricated staff profiles.

The full regression passed **107 tests, 586 assertions, zero failures**. The accepted pre-task baseline was 98 tests and 490 assertions. Laravel Pint passed; PHPStan passed with 512 MB and zero errors; TypeScript passed; Vite Plus formatting and lint passed; production build passed; Git whitespace checks passed. The build displayed the existing optional font fallback and plugin timing notices, without failure.

## Demo preservation and manual acceptance setup

Before fixtures, a custom-format backup of `iomdms_vismal_demo` was created, catalog-checked, fully decoded, and SHA-256 checked. The local archive basename is `iomdms_vismal_demo-574f1d7b6acd.dump`; its SHA-256 is `abb896447cc61435700950bf4b41b4e01183cc10cf8e0dd7edd167cdba17c7dc`. A later file hash check matched. Keep this local backup through review. A read-only check found all five original synthetic demo accounts preserved. Two additional unverified identity-only fixtures were prepared through the account controller: one Manager and one Worker. The demo now has seven system accounts; no operational subtype rows were created for those fixtures. A separate read-only check found the original development database still has five accounts. The local log mailer was used; actual external delivery has not been verified. No credential or token is included in this report.

Start the existing demo with `powershell -NoProfile -ExecutionPolicy Bypass -File .\demo.ps1 start`. The launcher uses `http://127.0.0.1:8020`. Use the existing synthetic Admin sign-in method; do not paste credentials into this report.

| ID  | Manual check                                                                         | Expected result                                                    | Status                     |
| --- | ------------------------------------------------------------------------------------ | ------------------------------------------------------------------ | -------------------------- |
| M01 | Open `http://127.0.0.1:8020/admin/user-accounts` as active verified Admin            | Account list loads in the existing desktop/tablet shell            | PASS (developer-confirmed) |
| M02 | Search for a prepared synthetic account by partial name and email                    | Correct matching account appears; clear search restores list       | PASS (developer-confirmed) |
| M03 | Filter by Manager, Worker, Active, and Deactivated                                   | Results match selected filters; no-result state is clear           | PASS (developer-confirmed) |
| M04 | Use Next/Previous on a list with more than 15 accounts                               | Page advances and filters persist                                  | PASS (developer-confirmed) |
| M05 | Create a new synthetic account with a supported role                                 | Account appears as active and unverified; setup message appears    | PASS (developer-confirmed) |
| M06 | Try invalid role, oversized name/email, and a case-variant duplicate email           | Clear validation errors; no duplicate account                      | PASS (developer-confirmed) |
| M07 | Edit a synthetic account's name, then change its email                               | Name updates; changed email becomes unverified; role remains fixed | PASS (developer-confirmed) |
| M08 | Retry setup for an active unverified account                                         | Retry message appears; no token is shown in the UI                 | PASS (developer-confirmed) |
| M09 | Sign in as Manager, Supervisor, Driver, or Worker and request the Admin URL directly | Access denied by the server                                        | PASS (developer-confirmed) |
| M10 | Recheck the original five demo accounts and existing profile/security pages          | Existing accounts and personal settings remain available           | PASS (developer-confirmed) |

Vismal confirmed all ten checks passed on 10 December 2026, including setup-link retry and Driver cross-role access returning HTTP 403. These are developer-confirmed manual results, separate from automated test execution. No browser versions, device models, screenshots, or execution times are asserted here.

## Changed files

- `app/Http/Controllers/Admin/AccountController.php` — account queries, validation, transactional writes, audit, and notifications.
- `routes/web.php` — protected account endpoints.
- `resources/js/pages/admin/user-accounts.tsx` — account list, filters, pagination, create/edit dialog, and notices.
- `tests/Feature/AdminAccountAdministrationTest.php` — focused security and workflow regression.
- `docs/testing/scrum-18-account-administration-test-report.md` — this report.

Generated Wayfinder route/action files and build assets are ignored artifacts. No migration, confirmed SQL file, authentication page, unrelated dashboard, or dependency file changed.

## Outstanding acceptance and integration work

Developer manual checks M01–M10 are accepted. Production email transport and HTTPS behavior require deployment verification. SCRUM-19/21 own deactivation, operational responsibility reconciliation, session revocation, account deletion/retention policy, and broader profile-validation cleanup. D3 must define operational workforce registration; D2 must retain fail-closed subtype and assignment checks. No claim is made that full account lifecycle administration or the IOMDMS business modules are complete.
