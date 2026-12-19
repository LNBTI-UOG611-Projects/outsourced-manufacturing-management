# Staff registration, onboarding and shared foundation readiness

Version 2.0 ? 19 December 2026. Branch: `work/vismal`. Starting HEAD: `b287fb71b90fe93900a943cee5bf2e6d830faf97`. This report describes uncommitted foundation preparation; TempMain has not been created and main remains untouched.

## Purpose and agreed scope

Vismal's identity, account management and responsive application foundation is the agreed starting point for later TempMain integration. Avishka and Abishek will adapt their business modules to the revised contract. This work does not implement their modules or certify the complete IOMDMS system.

The confirmed SQL snapshot remains unchanged. The new identity contract is now represented by a versioned, forward-only Laravel migration rather than an undocumented local SQL overlay. The local historical reset helper was not executed.

## Implemented behavior

### Administration and staff registration

Only an active, email-verified Admin can list or manage accounts. Sensitive mutations revalidate the original authenticated session fingerprint and acting Admin under the existing advisory lock and database transaction. Creation supports Manager, Supervisor, Delivery Staff and Outside Worker. The UI does not create additional Admins; initial Admin provisioning remains a separately authorized responsibility.

Registration creates the identity, company staff record, matching subtype and creation audit atomically with the same UUID. Name/email limits follow the confirmed schema. Email uniqueness is case-insensitive. Contact number and NIC are required on staff creation; description is optional and editable by the Admin rather than the user. Supervisor registration does not automatically assign a zone.

Employee codes are allocated through independent PostgreSQL sequences: MGR, SP, DS and OW followed by at least six digits. The displayed next code is an advisory preview; the transaction allocates the authoritative value. Concurrent transactions do not reserve the same code. Rolled-back allocations may leave gaps. Existing codes are preserved by migration and sequence positions advance past existing numeric identifiers without moving backward.

Driver registration additionally requires a zone, driving licence and vehicle number. The one owned vehicle is created in the same transaction and starts unavailable. Duplicate vehicle registrations and incomplete role payloads are rejected without partial account/profile/audit records. The separate Admin vehicle page and registration/number-edit endpoints have been removed. Manager read-only and Supervisor availability interfaces remain. Only a Supervisor may change availability, and making a vehicle available requires an active Driver, completed operational onboarding, established password, verified email and a stored profile picture. Registration and verification do not automatically make the vehicle available.

### Profiles, photographs and Worker locations

My Profile shows the current picture and identity summary, staff contact information and relevant role details. Personal edits preserve identity ownership and reject administrative fields including role, activation state, employee code, description, zone reassignment and verification timestamps. Name/email updates and permitted staff fields are persisted under locked session authorization. Email changes clear verification and invalidate outstanding reset tokens.

Photographs are required for the full Verified badge for every role, including Admin. JPG, PNG and WebP uploads are limited to 4 MB and 4096 pixels per side. Images use generated per-user paths on private local storage and authenticated preview routes with no-store headers. Replacement deletes the previous file after a successful database update. Admin account cards use authorized picture URLs rather than exposing storage paths.

Outside Workers additionally need paired latitude/longitude within the accepted geographic ranges. The browser captures coordinates only following explicit interaction and permission; HTTPS or localhost is required. Server-side coordinates are validated, self-reported data, not proof of physical presence. Changes to a Worker's registered address or zone clear existing coordinates and return operational onboarding to pending.

### Setup, verification and onboarding

Initial registration and retry request a password setup link. Successful first password establishment verifies that initial setup email and records `password_set_at`; an ordinary subsequent reset does not silently verify a changed email. Setup/reset tokens retain the existing expiry, broker and single-use protections. A user with an established password and an unverified changed email uses the normal signed verification notification.

Three concepts remain distinct:

| State                     | Rule                                                                                                                                                                                |
| ------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Account activation        | Active/deactivated identity state, controlled through the Admin lifecycle policy.                                                                                                   |
| Operational onboarding    | Established password, verified email, company staff/subtype and required role registration. Drivers require an owned vehicle and zone; Workers require a zone and nonblank address. |
| Full account verification | Verified email, established password and a stored photo; Workers also need valid coordinates.                                                                                       |

Missing photo or Worker coordinates does not prevent dashboard access after operational registration. The workspace shows a red warning linking to My Profile, which identifies the missing requirements in red. Unsupported roles, inactive identities, missing operational profiles and unauthorized cross-role requests remain restricted. The fallback Complete Your Account interface remains for operational registration completion; it is not a substitute for Admin creation of missing subtype records.

Resend has a server-side three-minute cooldown per database/account and matching UI countdown. An incomplete initial setup sends the password setup notification; an established password with unverified email sends verification instead. Notification failure preserves the committed account and offers retry after cooldown. The local demo uses log mail. Production email delivery has not been established by these tests.

### Security, lifecycle and UI

Password setup, resets and authenticated changes share `Password::defaults()`. The common policy requires at least 12 characters, uppercase, lowercase, a number and a symbol. Production additionally uses Laravel's compromised-password verifier. The UI strength meter matches the composition minimum; production compromise checking remains server-side. Existing passwords are not rewritten or rejected at login solely because the new policy is stronger.

Change password opens a themed dialog and checks the current password before showing new/confirmation fields. The final update independently checks current credentials and session authorization under lock. 2FA remains in My Profile, with existing password confirmation, pending challenge security-state binding and recovery-code protection. Legacy security URLs remain functional. No alternate authentication system is introduced.

Activation/deactivation retains existing actor revalidation, self/last-Admin protection, transactional lifecycle auditing, session revocation and historical data retention. Reactivation does not restore revoked sessions. Existing browser-history and cross-tab protections remain. Production shared-session verification is still deferred to SCRUM-82.

Account cards include verification progress, security state, relevant profile details and vehicle availability. Search, role/status filters and zone filtering are server-backed. Supervisor filtering uses active effective-dated zone assignments; Drivers/Workers use their profile zone. Themed detail dialogs retain Edit, activation and resend actions. The root route and logout go to the custom login interface. Shared sidebar/tablet refinements and mobile role restrictions remain part of the foundation; Driver and Worker remain mobile-first.

## Reproducible database architecture

Use the [database initialization and upgrade guide](../../database/sql/README.md). The command imports the unchanged SQL-first baseline and applies the eight explicit domain migrations, ending with `2026_12_19_050618_upgrade_identity_to_shared_foundation`.

```powershell
createdb --host=127.0.0.1 --port=5432 --username=postgres iomdms_tempmain_dev
php artisan iomdms:database --database=iomdms_tempmain_dev --no-interaction
```

The fresh command requires an empty, explicitly named database, prints and checks the actual connected identity, and refuses preserved development/demo/test targets. It creates no accounts or business fixtures. The command ignores a database URL in favor of the explicit target and configured separate PostgreSQL connection fields. `composer run setup` no longer attempts the overlapping starter migration path.

Existing SQL-first databases use explicit `--upgrade`. Populated legacy identities require a reviewed UUID-keyed backfill file before fields can be converted; see the guide for its supported schema and complete example. No automatic Driver-zone assignment, password-establishment assertion or account reactivation is allowed. Inactive old staff remain deactivated. Explicit migration deactivation rotates the remember token, removes outstanding reset tokens and writes the existing lifecycle audit event. Native migration DDL/backfills are transactional and forward-only; the obsolete staff status is removed, not restored for older modules.

Already overlaid schemas can adopt the migration without resetting their data. Tests use the exact same native migration path after verifying the real PostgreSQL `iomdms_test` connection. The overlay remains a historical artifact and is no longer executed by the test refresh. `demo.ps1 init` is retired to prevent creation of obsolete incomplete accounts; existing demo start/verify/stop/backup actions remain.

## Verification evidence

### Fresh installation and migration rehearsals

Three uniquely named disposable databases were created and verified as owned by the rehearsal connection role:

- `iomdms_tm_fresh_20261219_7657039`: complete fresh installation; eight migrations, 35 domain tables, no users.
- `iomdms_tm_legacy_20261219_7657039`: original SQL plus seven migrations and a synthetic Driver/staff/vehicle/zone fixture. Upgrade without a plan failed safely. A complete reviewed plan then succeeded. A digest of original fields across all five fixture tables matched before/after; the employee code stayed DS000042 and the next sequence state became 43 without consuming it.
- `iomdms_tm_overlay_20261219_7657039`: historical overlay adoption recorded the native migration successfully.

All three final domain catalog digests matched: `c262e2288027a7665a564a16434e9d825bb896dfbd770980fa0bea8ae95ff837`. Each had eight ledger entries, required Driver-zone integrity and four employee-code sequences. NET sequence state remained 1/false. Repeating fresh initialization was refused; repeating upgrade reported nothing to migrate. These were local database rehearsals using installed dependencies, not an independent teammate or fresh-machine acceptance.

### Automated results

Results below distinguish automated execution from pending manual acceptance. The production compromised-password test uses the configured verifier contract with a fake response; it does not claim a live external-service check.

| Check                                                                   | Result                                                 |
| ----------------------------------------------------------------------- | ------------------------------------------------------ |
| Focused identity, password, security, reset, onboarding and guard tests | 48 passed, 557 assertions                              |
| Full regression on guarded `iomdms_test`                                | 225 passed, 2,556 assertions; zero failures and skips  |
| Laravel Pint                                                            | Passed after source changes                            |
| PHPStan, 512 MB                                                         | Passed after corrections                               |
| TypeScript                                                              | Passed                                                 |
| Vite Plus formatting and lint                                           | Passed                                                 |
| Production build                                                        | Passed; optional Fontaine warning remains non-blocking |
| Markdown formatting                                                     | Passed after formatting corrections                    |
| Git whitespace                                                          | Passed                                                 |

The first focused run exposed an employee-sequence backfill bug: PostgreSQL resolved an untyped substring parameter as a pattern rather than an integer offset. The migration now casts the offset to integer. The regression verifies that legacy DS000042 is preserved and that its next allocation is DS000043. The first static-analysis pass also found a SQL execution typing issue, mapping-list types and an unhandled section; these were corrected without suppressions. The first frontend check reported four formatting issues; formatting was corrected and the check rerun. No unresolved failure from those runs is retained as a pass. Final review additionally corrected the existing employee-code preview to use actual last_value/is_called after a non-default sequence restart, and added remembered-credential/reset-token revocation for reviewed migration deactivations. Interim full regressions passed at 224 tests/2,549 assertions and 225/2,554; source corrections required the final run reported above.

Historical evidence remains separate: the earlier report recorded 193 tests/2,222 assertions and then 198/2,288; a subsequent conversation checkpoint recorded 207/2,353. Those counts described older source states and do not replace this final regression.

### Preservation evidence

Before verification, read-only fingerprints were captured for both preserved databases:

| Database             | Domain tables / rows | Row digest                                                         | Schema, indexes, constraints, ledger and sequence digest           |
| -------------------- | -------------------- | ------------------------------------------------------------------ | ------------------------------------------------------------------ |
| `iomdms`             | 35 / 5               | `496007ef5b8f374ce0a28e505f081a28fba6bb09baaaee07695a237e2d278f8c` | `1fdf8e0696b4f6bf071ebbb75a151db781cb64e6753de4edcbf97a079ac53fbe` |
| `iomdms_vismal_demo` | 35 / 32              | `56df3a6326e2d4357aeb177fdcb516ca5e4aae03dd27ea579f7fc5d462fb073f` | `522735c66b6af88b68a131b506b2355a2739c52a6ebf12ab11145d670522d64d` |

Final read-only fingerprints matched both preserved databases exactly, including domain rows, columns, constraints, indexes, migration ledger and sequence states. Only the three databases created for this rehearsal were removed, after checking their exact names, ownership and absence of active sessions. The temporary synthetic backfill JSON file was also removed. The test database finished with 35 domain tables, eight migrations, zero domain records, zero discrepancies and an unconsumed NET sequence (1/false). These digests identify this rehearsal checkpoint and use its documented sorted-row/catalog algorithm; they are not substituted for differently computed historical fingerprints.

## Manual acceptance and remaining limitations

Latest browser acceptance of the revised registration, profile, strength meter, verification messages, card dialogs and tablet interactions is **pending**. Earlier SCRUM acceptance is not claimed as acceptance of this revised implementation. Retest role creation/setup/login, cross-role denial, incomplete/full verification, Worker location capture, Admin/own profile editing, resend cooldown, vehicle availability restrictions, activation/session revocation, root/logout redirects and responsive keyboard/touch interactions.

Production email delivery, HTTPS/GPS behavior, independent teammate onboarding, a fresh physical machine, production Redis/shared sessions and full system acceptance remain unverified. The approved SCRUM-82 procedure remains in the authentication hardening report. Append-only revocation audit retention and session fingerprint query cost need deployment review. File-based resend cooldown must be revisited for multi-node deployment. Initial Admin provisioning is not performed by database initialization. Vehicle registration-number correction after account creation has no Admin interface under the approved vehicle-page removal.

The private photo filesystem must be backed up and made consistently available across application instances. Coordinates are self-reported. A populated database needs a reviewed legacy backfill and confirmed historical UTC convention; the code does not invent these facts.

## Cross-developer integration requirements

Avishka must adapt pinned manufacturing/workforce/route execution queries that use `company_staff.status`. Both teammates must use account state, onboarding and full verification as distinct concepts, supply Driver zones, preserve subtype UUID relationships, and reconcile shared navigation/routes and test fixtures. No obsolete status column is restored and no teammate module is implemented here. Their combined module suites and data upgrade rehearsals remain integration responsibilities after TempMain is separately authorized.

Do not commit runtime logs, environment files, password/reset links, recovery codes, uploads, backups, rehearsal plans or `IOMDMS_PROGRESS_AUDIT.md`. No branch creation, commit, push, merge, rebase or Jira action is part of this preparation.

## Final technical verdict

**READY for commit review on work/vismal.** This verdict covers reproducible D1 foundation delivery, not production acceptance or completed teammate integration. No commit, staging, branch creation, push, merge, rebase or Jira update was performed. Main remains at `5505e7c0ff6c7042d87af9fbe57bee4ee79d4737`; work/vismal remains at its starting HEAD with the reviewed changes uncommitted.

## Files changed during this preparation

The following 21 paths were created or updated during this continuation. The complete proposed inventory below also includes earlier retained implementation.

```text
app/Actions/IomdmsDatabase.php
app/Actions/WriteStaffProfile.php
app/Console/Commands/IomdmsDatabaseCommand.php
app/Concerns/PasswordValidationRules.php
app/Http/Controllers/Settings/ProfileController.php
app/Http/Controllers/Settings/SecurityController.php
app/Providers/AppServiceProvider.php
app/Providers/FortifyServiceProvider.php
composer.json
demo.ps1
README.md
database/migrations/2026_12_19_050618_upgrade_identity_to_shared_foundation.php
database/sql/README.md
database/sql/testing_identity_v1.sql
docs/testing/staff-registration-onboarding-report.md
docs/testing/testing-identity-baseline-v1.md
resources/js/components/password-strength.tsx
tests/Concerns/RefreshIomdmsDatabase.php
tests/Feature/IdentitySchemaUpgradeTest.php
tests/Feature/PasswordPolicyTest.php
tests/Feature/Settings/SecurityTest.php
```

## Complete proposed change inventory

The inventory below includes retained uncommitted implementation from earlier requests plus this preparation. `M` means modified, `D` deleted and `A` an untracked addition; none is staged. The local progress audit is intentionally excluded.

```text
M README.md
M app/Actions/Fortify/ResetUserPassword.php
M app/Concerns/PasswordValidationRules.php
M app/Http/Controllers/Admin/AccountController.php
M app/Http/Controllers/DashboardController.php
M app/Http/Controllers/DriverRouteWorkspaceController.php
M app/Http/Controllers/JourneyAssignmentController.php
M app/Http/Controllers/RouteRegistryController.php
M app/Http/Controllers/Settings/ProfileController.php
M app/Http/Controllers/Settings/SecurityController.php
M app/Http/Controllers/VehicleRegistryController.php
M app/Http/Middleware/EnsureUserHasRole.php
M app/Http/Middleware/HandleInertiaRequests.php
M app/Http/Requests/Settings/ProfileUpdateRequest.php
M app/Models/User.php
M app/Providers/AppServiceProvider.php
M app/Providers/FortifyServiceProvider.php
M composer.json
M config/fortify.php
M database/factories/UserFactory.php
M database/sql/README.md
M demo.ps1
M resources/css/app.css
M resources/js/components/application/admin-navigation.ts
M resources/js/components/application/application-sidebar.tsx
M resources/js/components/application/driver-more-menu.tsx
M resources/js/components/application/manager-navigation.ts
M resources/js/components/application/supervisor-navigation.ts
M resources/js/components/application/tablet-taskbar.tsx
M resources/js/components/application/vehicle-registry.tsx
M resources/js/components/application/worker-more-menu.tsx
M resources/js/layouts/application-layout.tsx
M resources/js/layouts/driver-layout.tsx
M resources/js/layouts/worker-layout.tsx
M resources/js/pages/admin/user-accounts.tsx
D resources/js/pages/admin/vehicles.tsx
M resources/js/pages/auth/reset-password.tsx
M resources/js/pages/settings/profile.tsx
M resources/js/pages/settings/security.tsx
M routes/settings.php
M routes/web.php
M tests/Concerns/RefreshIomdmsDatabase.php
M tests/Feature/AccountLifecycleTest.php
M tests/Feature/AdminAccountAdministrationTest.php
M tests/Feature/AdminNavigationTest.php
M tests/Feature/Auth/AuthenticationTest.php
M tests/Feature/Auth/PasswordResetTest.php
M tests/Feature/AuthenticationSessionTest.php
M tests/Feature/DashboardTest.php
M tests/Feature/DriverRouteWorkspaceTest.php
M tests/Feature/ExampleTest.php
M tests/Feature/JourneyAssignmentTest.php
M tests/Feature/RoleAuthorizationTest.php
M tests/Feature/RouteStopManagementTest.php
M tests/Feature/Settings/ProfileUpdateTest.php
M tests/Feature/Settings/SecurityTest.php
M tests/Feature/VehicleRegistryTest.php
M tests/Feature/ZoneRouteRegistryTest.php
M tests/Pest.php
A app/Actions/IomdmsDatabase.php
A app/Actions/StaffOnboarding.php
A app/Actions/WriteStaffProfile.php
A app/Console/Commands/IomdmsDatabaseCommand.php
A app/Http/Controllers/StaffOnboardingController.php
A database/migrations/2026_12_19_050618_upgrade_identity_to_shared_foundation.php
A database/sql/reset-testing-identity.php
A database/sql/testing_identity_v1.sql
A docs/testing/staff-registration-onboarding-report.md
A docs/testing/testing-identity-baseline-v1.md
A resources/js/components/account-security.tsx
A resources/js/components/account-verification-warning.tsx
A resources/js/components/password-strength.tsx
A resources/js/components/profile-verification.tsx
A resources/js/pages/auth/complete-account.tsx
A tests/Feature/IdentitySchemaUpgradeTest.php
A tests/Feature/PasswordPolicyTest.php
A tests/Feature/StaffOnboardingTest.php
```
