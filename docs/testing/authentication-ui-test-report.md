# IOMDMS Authentication and Responsive UI Foundation — Technical Testing Report

| Document attribute                | Value                                                                                |
| --------------------------------- | ------------------------------------------------------------------------------------ |
| Report version                    | 1.1                                                                                  |
| Report date                       | 4 December 2026                                                                      |
| Time zone                         | Asia/Colombo                                                                         |
| Development branch                | `work/vismal`                                                                        |
| Baseline                          | Pre-integration evidence retained; post-integration verification added in Section 14 |
| Automated result                  | 97 tests passed; 483 assertions                                                      |
| Developer-confirmed manual result | 22 pre-integration checks and 14 post-integration smoke checks passed                |
| Integration status                | Upstream integrated and conflicts resolved; local merge remains in progress          |
| Readiness                         | READY FOR PULL REQUEST, subject to final Git review; not production acceptance       |

## 1. Purpose and scope

This report records testing of the IOMDMS authentication, authorization, security settings, and five-role responsive UI foundation. It supports review before integrating the foundation with upstream dashboard and navigation work.

In scope:

- Password login, logout, session handling, Remember Me, and active-account login restrictions.
- Forgot-password requests, reset tokens, and password updates.
- Email verification, verification-link resending, password confirmation, two-factor authentication, and recovery-code login.
- Five-role dashboard routing and server-side authorization.
- Browser-history restoration and cross-tab authentication-state handling.
- Admin, Manager, and Supervisor desktop/tablet interfaces and larger-screen restrictions.
- Driver and Outside Worker mobile-first interfaces, account navigation, and logout.
- Existing code quality checks and targeted repository hygiene inspection.

This scope does not include completed business workflows, administrative account management, production deployment, or full system acceptance. A placeholder navigation item or empty dashboard is not evidence of a completed business feature.

## 2. Evidence and baseline control

The evidence consists of the source files, automated tests, latest pre-merge audit results, and manual results explicitly confirmed by the developer. The automated baseline was executed during the pre-merge audit, not rerun merely to produce this document.

The report date is the documentation date. Separate timestamps for each manual execution were not recorded. Browser versions, device models, execution durations, screenshots, and code coverage measurements were not supplied and are not inferred.

The branch comparison was reconfirmed while preparing this report: `origin/main...HEAD` contains three commits unique to `origin/main` and zero unique committed changes on HEAD. The foundation also includes local uncommitted work; the commit comparison alone does not describe that implementation.

### Primary source evidence

| Area                             | Relevant files                                                                                                                                           |
| -------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Identity and role representation | `app/Models/User.php`, `app/UserRole.php`                                                                                                                |
| Authentication integration       | `app/Providers/FortifyServiceProvider.php`, `config/fortify.php`, `config/auth.php`, `config/session.php`                                                |
| Dashboard dispatch and access    | `app/Http/Controllers/DashboardController.php`, `app/Http/Middleware/EnsureUserHasRole.php`, `routes/web.php`, `bootstrap/app.php`                       |
| Session/history protection       | `app/Http/Middleware/ProtectAuthenticationHistory.php`, `app/Http/Controllers/SessionStatusController.php`, `resources/js/lib/authentication-history.ts` |
| Shared authentication data       | `app/Http/Middleware/HandleInertiaRequests.php`, `resources/js/types/auth.ts`                                                                            |
| Authentication interfaces        | `resources/js/pages/auth/`, `resources/js/components/forgot-password-dialog.tsx`                                                                         |
| Security settings                | `resources/js/pages/settings/security.tsx`, `resources/js/components/two-factor-settings.tsx`, `app/Http/Controllers/Settings/SecurityController.php`    |
| Responsive application shells    | `resources/js/layouts/`, `resources/js/components/application/`, `resources/js/app.tsx`                                                                  |
| Styling and brand assets         | `resources/css/app.css`, `resources/js/assets/`, `vite.config.ts`                                                                                        |

## 3. Test environment and technology stack

| Component                        | Recorded version or configuration             |
| -------------------------------- | --------------------------------------------- |
| Operating environment            | Local Windows development environment         |
| PHP                              | 8.4.27                                        |
| Laravel                          | 13.40.0                                       |
| Laravel Fortify                  | 1.41.0                                        |
| Inertia Laravel adapter          | 3.7.0                                         |
| Inertia React adapter            | 3.11.0                                        |
| React                            | 19.3.1                                        |
| TypeScript                       | 5.9.3                                         |
| Tailwind CSS                     | 4.3.5                                         |
| Vite Plus                        | 1.4.0                                         |
| Laravel Wayfinder                | 0.1.23                                        |
| Pest / Pest Laravel plugin       | 5.3.5 / 5.0.1                                 |
| Larastan                         | 3.14.0                                        |
| Node.js                          | 22.22.2                                       |
| Database engine                  | PostgreSQL; local server version not recorded |
| Development database             | `iomdms`                                      |
| Isolated automated-test database | `iomdms_test`                                 |
| Font                             | Globally configured Inter                     |

Recorded manual platforms are Microsoft Edge and Google Chrome for desktop, touchscreen tablet interaction, Android Chrome, and iOS Safari. Specific browser versions, tablet models, and phone models were not recorded.

### Database safety

Before the latest suite execution, development configuration was verified to target `iomdms`, and a separate connection was verified to resolve to `iomdms_test`.

`phpunit.xml` forces PostgreSQL, the `iomdms_test` database, and an empty database URL override. `tests/Concerns/RefreshIomdmsDatabase.php` checks the testing environment, PostgreSQL driver, and exact database name before its schema-reset setup. That setup is destructive within the isolated test database. It was not executed against development data.

The confirmed SQL baseline and development database contents were preserved.

## 4. Testing methodology

Testing combined:

1. Source inspection of Fortify integration, middleware, routes, shared properties, frontend navigation, and responsive shells.
2. Automated feature and unit testing, including successful requests, invalid credentials, guest restrictions, cross-role denials, token validation, session transitions, and security-setting boundaries.
3. Static analysis, type checking, formatting, linting, build verification, and Git whitespace validation.
4. Developer-confirmed manual testing of browser history, account switching, multiple tabs, desktop browsers, tablet touch navigation, and smartphone interfaces.
5. Targeted repository inspection for missing assets, generated artifacts, credential candidates, debug statements, and upstream overlap.

Automated server tests establish HTTP/session contracts. They do not independently establish browser Back/Forward behavior, back-forward-cache rendering, touchscreen behavior, or visual compatibility. Those outcomes are recorded separately as developer-confirmed manual evidence.

## 5. Automated testing results

**Latest verified complete suite: PASS — 97 tests, 483 assertions.**

| Evidence                                                          | Verified coverage                                                                                                                                                                                                                              |
| ----------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `tests/Feature/Auth/AuthenticationTest.php`                       | Login rendering, valid/invalid credentials, logout, and login rate limiting                                                                                                                                                                    |
| `tests/Feature/Auth/PasswordResetTest.php`                        | Reset-link requests, reset page rendering, valid reset tokens, and invalid-token rejection                                                                                                                                                     |
| `tests/Feature/Auth/EmailVerificationTest.php`                    | Verification rendering, unverified-user restrictions, valid/invalid verification links, and post-login verification handoff                                                                                                                    |
| `tests/Feature/Auth/VerificationNotificationTest.php`             | Verification notification behavior                                                                                                                                                                                                             |
| `tests/Feature/RoleAuthorizationTest.php`                         | All five role redirects, authorized access, cross-role 403 responses, guest restrictions, unverified-user restrictions, unsupported roles, and serialized identity                                                                             |
| `tests/Feature/AuthenticationSessionTest.php`                     | Stale login submissions, intended destinations, session rotation, logout invalidation, account switching, cache/history flags, session status, refresh, Remember Me, password confirmation, authenticator login, and recovery-code replacement |
| `tests/Feature/AdminNavigationTest.php`                           | Admin destinations, other-role rejection, login/verification prerequisites, account destinations, and logout                                                                                                                                   |
| `tests/Feature/Settings/`                                         | Profile updates/deletion, password updates, Security rendering, and password-confirmation enforcement before 2FA changes                                                                                                                       |
| `tests/Feature/DashboardTest.php` and existing example/unit tests | Dashboard entry behavior and existing baseline tests                                                                                                                                                                                           |

The 97-test total is the complete suite result, including existing baseline/example tests. It must not be presented as 97 distinct authentication requirements or as a code coverage percentage.

## 6. Individual developer-confirmed manual test cases

All cases below were explicitly reported as passed by the developer. Actual results are summaries of that confirmation, not new browser executions by the report author.

| Test ID | Test description                                            | Expected result                                                                                                | Actual result — developer-confirmed                           | Status |
| ------- | ----------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------- | ------ |
| MAN-001 | Browser Back and Forward navigation                         | Navigation preserves the correct session and does not permit account replacement through a stale login screen. | Back/Forward behavior passed.                                 | PASS   |
| MAN-002 | Authenticated visit to the login URL                        | The authenticated user is redirected appropriately instead of starting another login.                          | Authenticated login URL protection passed.                    | PASS   |
| MAN-003 | Browser Back after logout                                   | The previous protected dashboard is not accessible as an authenticated workspace.                              | Back-after-logout protection passed.                          | PASS   |
| MAN-004 | Logout and switch accounts                                  | The newly authenticated account receives its corresponding dashboard and identity.                             | Account switching passed.                                     | PASS   |
| MAN-005 | Logout with multiple tabs open                              | Other tabs do not retain the previous account's authorized workspace.                                          | Multiple-tab logout behavior passed.                          | PASS   |
| MAN-006 | Switch accounts with multiple tabs open                     | Stale tabs synchronize or revalidate to the new session rather than retaining previous-user state.             | Multiple-tab account switching passed.                        | PASS   |
| MAN-007 | Direct cross-role dashboard access                          | Unauthorized role access is refused by the server.                                                             | Cross-role access restrictions passed.                        | PASS   |
| MAN-008 | Complete forgot-password and reset flow                     | A valid reset link permits a password reset through the existing workflow.                                     | Complete forgot-password/password-reset flow passed.          | PASS   |
| MAN-009 | Incorrect password input                                    | Incorrect passwords are rejected with validation feedback.                                                     | Incorrect-password validation passed.                         | PASS   |
| MAN-010 | Remember Me and logout                                      | Remember Me behaves correctly, and logout invalidates its authentication state.                                | Remember Me, cookie behavior, and logout invalidation passed. | PASS   |
| MAN-011 | 2FA and recovery login after session changes                | Authenticator codes and valid recovery codes complete the required challenge securely.                         | 2FA and recovery-code login passed after the session fix.     | PASS   |
| MAN-012 | Admin, Manager, and Supervisor in Microsoft Edge            | Desktop workspaces render and operate correctly.                                                               | All three desktop workspaces passed in Edge.                  | PASS   |
| MAN-013 | Admin, Manager, and Supervisor in Google Chrome             | Desktop workspaces render and operate correctly.                                                               | All three desktop workspaces passed in Chrome.                | PASS   |
| MAN-014 | Desktop sidebar navigation, toggle, and logout              | Navigation, expansion/collapse, and secure logout function correctly.                                          | Sidebar navigation, toggle, and logout passed.                | PASS   |
| MAN-015 | Tablet taskbar for Admin, Manager, and Supervisor           | Each role receives the appropriate bottom taskbar.                                                             | Tablet taskbar navigation passed for all three roles.         | PASS   |
| MAN-016 | Touchscreen expandable tablet menus                         | Menus open and permit navigation without requiring hover.                                                      | Touchscreen expandable-menu interaction passed.               | PASS   |
| MAN-017 | Tablet navigation overflow                                  | Taskbar navigation remains within the viewport without navigation overflow.                                    | No navigation overflow was reported.                          | PASS   |
| MAN-018 | Small-screen restriction for Admin, Manager, and Supervisor | Below 768px, the larger-screen notice replaces the normal workspace.                                           | Larger-screen restriction passed.                             | PASS   |
| MAN-019 | Driver and Worker on Android Chrome                         | Mobile-first workspaces remain usable.                                                                         | Driver and Worker compatibility passed on Android Chrome.     | PASS   |
| MAN-020 | Driver and Worker on iOS Safari                             | Mobile-first workspaces remain usable.                                                                         | Driver and Worker compatibility passed on iOS Safari.         | PASS   |
| MAN-021 | Mobile bottom navigation, More menu, and logout             | Mobile navigation and secure logout function correctly.                                                        | Bottom navigation, More menu, and logout passed.              | PASS   |
| MAN-022 | Login and authentication interface compatibility            | Authentication interfaces remain usable on mobile screens.                                                     | Login and authentication interface compatibility passed.      | PASS   |

**Manual total: 22 checks passed; no failed checks were reported in the supplied evidence.** No independent device/browser-version matrix or individual manual execution duration was recorded.

## 7. Authentication and authorization assessment

### Authentication and security settings

Fortify remains responsible for authentication. Its successful-login pipeline regenerates the session; logout invalidates the session and regenerates the CSRF token. Guest-only login protection prevents an already authenticated user from replacing the account by submitting another login form.

Existing reset, verification, confirmation, and 2FA endpoints remain in use. The Security panel's confirmation dialog submits to Fortify and retries the pending 2FA action only after successful confirmation. Error presentation does not replace server validation.

Automated regressions verify successful authenticator login, invalid-code rejection, recovery-code replacement, password confirmation, Remember Me cookie issuance/expiry, and account switching. Developer-confirmed checks cover the associated end-user flows listed above. Production session-cookie configuration and real session-expiry timing were not separately certified.

### Five-role access matrix

| Display role   | Database value   | Protected dashboard     |
| -------------- | ---------------- | ----------------------- |
| Admin          | `admin`          | `/admin/dashboard`      |
| Manager        | `manager`        | `/manager/dashboard`    |
| Supervisor     | `supervisor`     | `/supervisor/dashboard` |
| Driver         | `delivery_staff` | `/driver/dashboard`     |
| Outside Worker | `outside_worker` | `/worker/dashboard`     |

`/dashboard` dispatches to the current user's role dashboard. Dashboard routes require authentication, verified email, and matching role middleware. Unsupported roles are denied. Cross-role requests return HTTP 403, and guests are redirected to login. Hidden or disabled navigation is not the authorization boundary.

Future zone, assignment, journey, and record-level restrictions are not implemented by this role-only foundation and require their own policies and tests.

## 8. Browser history and cross-tab session security

The earlier issue combined restored Inertia login UI with an existing authenticated session and stale intended destinations. The current implementation retains server guest/auth/role middleware and clears stale intended destinations on login/challenge submission without replacing Fortify.

Current protections include:

- Inertia history-key clearing at authenticated identity transitions.
- History encryption on HTTPS and supported localhost contexts.
- Private, no-store cache-control responses.
- Identity comparison on restored history entries rather than a blanket full reload for every Back/Forward action.
- A minimal non-cached session-status endpoint used for revalidation.
- Tab-activation and back-forward-cache revalidation.
- Same-origin storage notifications following account changes, with a guarded refresh rather than continuous polling.

Ordinary authorized navigation remains available. Server-side guards continue to apply to requests from stale tabs. The client synchronization layer improves UI consistency; it does not grant authorization.

Evidence is divided deliberately:

| Evidence type                               | What it establishes                                                                          |
| ------------------------------------------- | -------------------------------------------------------------------------------------------- |
| Automated feature tests                     | Session identity, redirect, cache/header, history-flag, logout, and access-control contracts |
| Source inspection                           | Registered history/tab listeners and supported Inertia integration                           |
| Developer-confirmed MAN-001 through MAN-007 | Actual reported browser-history, account-switching, multi-tab, and cross-role behavior       |

Limits remain: plain HTTP LAN access does not receive secure-context history encryption; offline tabs cannot immediately confirm the server identity; storage restrictions can prevent immediate cross-tab notification. These conditions do not remove server authorization. Production HTTPS and post-integration browser testing remain required.

## 9. Desktop, tablet, and mobile compatibility

| Width            | Admin / Manager / Supervisor                                              | Driver / Outside Worker                                              |
| ---------------- | ------------------------------------------------------------------------- | -------------------------------------------------------------------- |
| 1280px and above | Existing desktop sidebar, icon rail, toggle, and role navigation          | Mobile-first shell remains usable within a constrained content width |
| 768–1279px       | Bottom taskbar with grouped expandable menus and reserved content spacing | Same mobile-first shell; no operational screen restriction           |
| Below 768px      | Larger-screen requirement interface with secure Logout                    | Branded header, five-item bottom navigation, and More sheet          |

Authentication interfaces remain mobile accessible. Resizing does not intentionally log users out. Safe-area padding and bottom-content spacing are implemented in the mobile and taskbar shells.

The developer confirmed the desktop, tablet, and mobile results in MAN-012 through MAN-022. Earlier requested viewport sizes were 1920, 1440, 1280, 1024, 820, 768, 767, and 390 pixels; the supplied evidence does not identify separate executions at every exact width. Consequently, this report does not claim a measured pass at each individual size.

## 10. Code quality and repository security checks

| Check                               | Result                | Evidence / qualification                                                                                                                                                      |
| ----------------------------------- | --------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Complete PHP feature and unit suite | PASS                  | `php artisan test --compact`: 97 tests, 483 assertions                                                                                                                        |
| Laravel Pint                        | PASS                  | Project formatter completed without outstanding changes                                                                                                                       |
| PHPStan / Larastan                  | PASS                  | `php vendor/bin/phpstan analyse --no-progress --memory-limit=512M`                                                                                                            |
| TypeScript                          | PASS                  | `npm.cmd run types:check`                                                                                                                                                     |
| Vite Plus formatting                | PASS                  | Aggregate check: 98 files correctly formatted                                                                                                                                 |
| Vite Plus lint                      | PASS                  | Aggregate check: no warnings/errors across 89 files                                                                                                                           |
| Production frontend build           | PASS                  | `npm.cmd run build`                                                                                                                                                           |
| Git whitespace validation           | PASS                  | `git diff --check`                                                                                                                                                            |
| Targeted repository hygiene scan    | PASS with limitations | No matching common provider-key/private-key patterns, debug statements, or tracked runtime artifacts found in inspected files; not an exhaustive secret or vulnerability scan |

The installed frontend workflow uses Vite Plus rather than separate ESLint and Prettier scripts. No replacement quality tools or additional dependencies were installed.

The previous aggregate formatting failure was traced to the untracked historical `IOMDMS_PROGRESS_AUDIT.md` report. Its Markdown formatting was corrected, and the aggregate check subsequently passed. Its content remains a historical progress assessment rather than the current testing baseline.

Repository findings:

- Local environment configuration is ignored and must remain excluded from commits.
- Environment-example password-like entries inspected were placeholders/null.
- No tracked runtime logs, database dumps, private-key files, dependency directories, or build output were found in the targeted audit.
- Generated Wayfinder helpers, frontend build output, dependencies, caches, and local editor configuration remain excluded by ignore rules.
- Required brand SVG and login image assets exist locally and must be included with their consuming source files.
- `application-header.tsx` was found without remaining imports and should be reviewed separately; it was not deleted.
- The pre-merge audit recorded 21 modified tracked files and 43 untracked files. These historical counts predate creation of this report and must not be treated as a current commit manifest.

### Proposed commit treatment

Include the reviewed foundation source, regression tests, required branding assets, and this report. Preserve `IOMDMS_PROGRESS_AUDIT.md` locally but **exclude it from the proposed foundation commit**. It is not required at runtime. This exclusion is a commit-selection recommendation: the report has not been deleted, staged, or automatically added to ignore rules.

Do not include local environment files, logs, dumps, caches, dependencies, build output, or generated Wayfinder files. Review the final staged file list explicitly before any future commit.

## 11. Known limitations and outstanding functionality

| Priority / area              | Outstanding item                                                                                                                                                                             |
| ---------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Integration                  | Upstream reconciliation and verification are complete for the current local merge result; final Git review and merge completion remain pending. See Section 14.                              |
| Profile validation           | Name validation permits 255 characters while the confirmed SQL name column permits 160. Email length and case-insensitive uniqueness handling also require alignment.                        |
| Account deletion             | Restrictive business/audit foreign keys can prevent deletion once operational records reference an account. Retention and deletion behavior need an explicit policy and regression coverage. |
| Administration               | Admin account creation, role administration, staff-profile workflows, and full account-state lifecycle functionality remain unfinished.                                                      |
| Business modules             | Workforce, production, routes, GPS, handovers, requests, notifications, reporting, earnings, and payments are not delivered by empty dashboard shells.                                       |
| Fine-grained authorization   | Future access must enforce authorized zones, records, active journeys, and personal assignments on the server.                                                                               |
| Browser security environment | Full history encryption depends on a secure context; offline and storage-restricted synchronization limitations remain.                                                                      |
| Production readiness         | Production HTTPS, real mail/queue operation, deployment configuration, and full system acceptance testing remain pending.                                                                    |
| Evidence limits              | No recorded code coverage percentage, exhaustive dependency-vulnerability assessment, or independent browser automation result is available for this report.                                 |

These limitations were not resolved by redesigning interfaces or modifying the confirmed database schema during the reporting task.

## 12. Original pre-integration readiness conclusion (historical evidence)

> Sections 12 and 13 preserve the original pre-integration assessment and planned checklist. Their pending statements describe that earlier baseline; Section 14 records the completed integration verification and current verdict.

**Original conclusion: CONDITIONALLY READY for integration review.**

The pre-integration foundation has a passing automated baseline and 22 developer-confirmed manual checks. The recorded formatting issue is resolved. The implementation provides a tested starting point for team business-module development, not a completed system or completed Identity and Access Management module.

Upstream `origin/main` includes dashboard and navigation changes, including overlapping role-dashboard files and `routes/web.php`. The five dashboard files can require add/add reconciliation. Exact merge-conflict outcomes have not been verified by performing an integration operation.

Post-integration testing is pending. These results must not be represented as verification of the eventual merged tree. No commit, push, merge, rebase, branch switch, schema change, or development-data change was performed to produce this report.

## 13. Original post-integration verification checklist (historical plan)

- [ ] Reconcile upstream dashboard, route, navigation, and layout changes with the reviewed foundation.
- [ ] Confirm the five-role enum values and all dashboard middleware remain intact.
- [ ] Verify required logo/image assets are included and generated artifacts remain excluded.
- [ ] Review profile validation and account-deletion limitations; record the agreed disposition and owners before acceptance.
- [ ] Verify the isolated `iomdms_test` connection before running schema-resetting tests.
- [ ] Run the complete PHP suite on the integrated tree and record new test/assertion counts.
- [ ] Run Pint, PHPStan, TypeScript, Vite Plus formatting/lint, production build, and Git whitespace checks again.
- [ ] Execute MAN-001 through MAN-022 against the integrated tree and record actual results.
- [ ] Recheck normal authorized Back/Forward navigation, logout history, account switching, and cross-tab synchronization.
- [ ] Recheck password reset, verification/resend, authenticator/recovery login, password confirmation, password updates, and Remember Me.
- [ ] Confirm guests are redirected, unverified users must verify, and cross-role requests return HTTP 403.
- [ ] Check the 1280px and 768px boundaries and record individual viewport results where required.
- [ ] Recheck desktop sidebars, tablet touch menus, small-screen restrictions, Driver/Worker bottom navigation, More menus, and logout.
- [ ] Verify production HTTPS and session-cookie configuration in the intended deployment environment.
- [ ] Complete full system acceptance testing after operational modules are implemented.
- [ ] Review the proposed commit file list; retain `IOMDMS_PROGRESS_AUDIT.md` locally while excluding it from the proposed commit.
- [ ] Update this report's version and evidence with the post-integration outcome before claiming integrated readiness.

## 14. Completed post-integration verification ? 4 December 2026

### 14.1 Integration details and evidence boundary

| Attribute                  | Verified integration result                                             |
| -------------------------- | ----------------------------------------------------------------------- |
| Development branch         | `work/vismal`                                                           |
| Original foundation commit | `9f869d1`                                                               |
| Integrated upstream commit | `3762fdf`                                                               |
| Backup branch              | `backup/vismal-foundation`                                              |
| Merge state                | Conflicts resolved and resolutions staged; merge commit not yet created |
| Conflicts                  | All six successfully resolved                                           |
| Conflict markers           | No unresolved conflict markers found                                    |

The five role-dashboard add/add conflicts were resolved by preserving the custom Admin, Manager, Supervisor, Driver, and Worker dashboard implementations. The `routes/web.php` conflict was resolved by preserving protected routing, authentication and email-verification requirements, server-side role guards, role dashboard dispatch, the session-status endpoint, and the settings include. Existing history protections and account-security behavior were retained.

Four upstream sidebar, navigation, and layout contributions were retained:

- `resources/js/components/app-sidebar.tsx`
- `resources/js/components/dashboard-title.tsx`
- `resources/js/components/nav-user.tsx`
- `resources/js/layouts/app/app-sidebar-layout.tsx`

The legacy sidebar, user-menu, and layout components remain available to fallback layouts. `DashboardTitle` is unused by the five custom role dashboards and remains a review item rather than having been silently removed.

The original three-commits-behind comparison in the pre-integration evidence remains historically accurate for that baseline. It does not mean reconciliation is still outstanding: commit `3762fdf` has now been integrated into the local merge result. Because the merge is uncommitted, commit-graph divergence alone does not describe the verified working tree.

### 14.2 Post-integration automated verification

These are results from the completed post-integration automated execution. They are distinct from the developer-confirmed manual smoke results below. This documentation update did not rerun the application suite.

| Check                                 | Post-integration result         |
| ------------------------------------- | ------------------------------- |
| Complete PHP test suite               | PASS ? 97 tests, 483 assertions |
| Laravel Pint                          | PASS                            |
| PHPStan                               | PASS                            |
| TypeScript                            | PASS                            |
| Vite Plus formatting                  | PASS ? 100 files                |
| Vite Plus lint                        | PASS ? 90 files                 |
| Production frontend build             | PASS                            |
| Git whitespace checks                 | PASS                            |
| Unresolved conflict-marker inspection | PASS ? none found               |

No automated regression was detected compared with the pre-integration baseline of 97 tests and 483 assertions. Formatting/lint file counts changed from 98/89 to 100/90 as the integrated source tree included upstream files; the test and assertion totals remained unchanged.

Database-dependent tests were executed against the verified isolated `iomdms_test` database. The development database `iomdms`, its data, and the confirmed SQL schema remained unchanged.

### 14.3 Developer-confirmed post-integration manual smoke tests

All 14 checks below were explicitly confirmed by the developer as PASS after integration. They are not browser executions performed by the report author. No screenshots, browser versions, device models, or execution times were supplied for these checks.

| Test ID      | Test description                    | Expected result                                                                          | Actual result ? developer-confirmed            | Status |
| ------------ | ----------------------------------- | ---------------------------------------------------------------------------------------- | ---------------------------------------------- | ------ |
| POST-MAN-001 | Admin login and dashboard           | Admin reaches the correct authorized dashboard.                                          | Admin login and correct dashboard passed.      | PASS   |
| POST-MAN-002 | Manager login and dashboard         | Manager reaches the correct authorized dashboard.                                        | Manager login and correct dashboard passed.    | PASS   |
| POST-MAN-003 | Supervisor login and dashboard      | Supervisor reaches the correct authorized dashboard.                                     | Supervisor login and correct dashboard passed. | PASS   |
| POST-MAN-004 | Driver login and dashboard          | Driver reaches the correct authorized dashboard.                                         | Driver login and correct dashboard passed.     | PASS   |
| POST-MAN-005 | Worker login and dashboard          | Worker reaches the correct authorized dashboard.                                         | Worker login and correct dashboard passed.     | PASS   |
| POST-MAN-006 | Desktop sidebar and navigation      | Existing desktop navigation remains functional.                                          | Desktop sidebar and navigation passed.         | PASS   |
| POST-MAN-007 | Tablet taskbar and expandable menus | Tablet navigation and expandable menus remain usable.                                    | Tablet taskbar and expandable menus passed.    | PASS   |
| POST-MAN-008 | Driver and Worker mobile navigation | Both mobile-first workspaces retain functional navigation.                               | Driver and Worker mobile navigation passed.    | PASS   |
| POST-MAN-009 | Operational-role mobile restriction | Admin, Manager, and Supervisor show the larger-screen restriction below 768px.           | All three role restrictions passed.            | PASS   |
| POST-MAN-010 | Profile and Security navigation     | Existing account destinations remain accessible through the appropriate shell.           | Profile and Security page navigation passed.   | PASS   |
| POST-MAN-011 | Logout                              | Logout securely ends the authenticated session.                                          | Logout functionality passed.                   | PASS   |
| POST-MAN-012 | Browser Back and Forward            | History navigation preserves the intended session protections.                           | Browser Back and Forward behavior passed.      | PASS   |
| POST-MAN-013 | Cross-tab account switching         | Tabs reflect the current account rather than retaining the previous account's workspace. | Cross-tab account switching passed.            | PASS   |
| POST-MAN-014 | Cross-role dashboard access         | Requests to unauthorized role dashboards return HTTP 403.                                | Cross-role dashboard access returned HTTP 403. | PASS   |

**Post-integration manual smoke total: 14 PASS.** The original 22 pre-integration checks remain recorded in Section 6. The 14 smoke checks do not imply that every earlier detailed manual scenario or exact viewport measurement was separately repeated after integration.

### 14.4 Retained limitations and pending acceptance

The integration result does not resolve or remove the limitations in Section 11:

- Profile length validation and case-insensitive email validation still require alignment with the confirmed SQL constraints.
- Account deletion and retention policy remain outstanding where business/audit foreign keys restrict deletion.
- Admin account administration, staff-profile workflows, and business modules remain unfinished.
- Fine-grained zone, record, assignment, and active-journey authorization must accompany future business workflows.
- Production HTTPS verification, production session-cookie configuration, and deployment-environment verification remain pending.
- Full system acceptance testing remains pending after operational functionality is implemented.
- Offline and storage-restricted cross-tab synchronization limitations remain applicable.

The entire Identity and Access Management module and the complete IOMDMS system are **not** declared complete.

### 14.5 Current foundation readiness conclusion

**READY FOR PULL REQUEST, subject to final Git review.**

The current integrated foundation has passed the complete automated baseline and all 14 developer-confirmed post-integration smoke checks. The earlier reconciliation and verification conditions are satisfied for this local merge result. This verdict applies to the authentication, authorization, security-settings, and responsive five-role UI foundation, not production readiness or complete business functionality.

The local merge remains in progress. No merge commit has been created, and no push, merge completion, rebase, or branch switch is authorized by this report update. Final review must confirm the staged integration changes and select this documentation update intentionally before a future commit.

`IOMDMS_PROGRESS_AUDIT.md` remains an untracked local document and must stay excluded from the proposed commit. The backup branch must remain preserved. Any subsequent source changes require the relevant checks to be rerun before relying on this readiness verdict.
