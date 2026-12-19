# Testing identity baseline v1

> Historical local evidence. The shared contract now uses the versioned identity migration and eight-entry initialization path documented in [the database guide](../../database/sql/README.md). Do not use this historical destructive reset procedure to initialize or upgrade TempMain databases. The recorded seven-entry counts below describe the earlier checkpoint.

Prepared on 14 December 2026 on `work/vismal` at `b287fb71b90fe93900a943cee5bf2e6d830faf97`. The confirmed SQL and the existing migration files were used as the reference and remain unchanged.

## Original state and backups

Both authorized PostgreSQL databases had 35 domain tables, 341 domain constraints, 91 domain indexes, no domain user triggers, and seven migration rows. The remaining two tables were `public.migrations` and `public.password_reset_tokens`. The schema dumps captured the original constraints, indexes, and foreign keys. No views, functions, or user triggers depended on the removed column. Both databases had the Fortify-provided `email_verified_at` as a timestamp without time zone.

The automated database contained seven rows, all in the migration ledger. The manual database contained 330 rows including the ledger. Both backups were produced from verified loopback connections, listed with database identity, fully decoded, and checked against their SHA-256 sidecars before reset. Schema-only extracts are adjacent to the archives.

| Archive in Desktop folder `IOMDMS_Identity_Test_Backups_20261214-211539-028` | SHA-256                                                            |
| ---------------------------------------------------------------------------- | ------------------------------------------------------------------ |
| `iomdms_test.dump`                                                           | `a0ba05d082c927c988ab48c61dd3e4f072f76fb63db589c9c1740180b4da9ddb` |
| `iomdms_vismal_demo.dump`                                                    | `5832e48999cf5d11525cb30f20870cce4efbd1521701187960e892f5d85df662` |

## Changes and clean counts

The reset uses one transaction per database, checks the live connection, enumerates the domain tables and known framework runtime tables, and truncates them together with `RESTART IDENTITY RESTRICT`. The migration ledger is excluded.

- `system_users` now has nullable `email_verified_at` and `password_set_at` of type `TIMESTAMPTZ`. The existing email column was converted using UTC. `account_status` defaults to `active` and retains its two-value check. The role check, case-insensitive email index, password hash, Remember Me and 2FA columns remain.
- `company_staff.status` and `ck_company_staff_status` were removed. `onboarding_status VARCHAR(40) NOT NULL DEFAULT 'pending'` and nullable `onboarding_completed_at TIMESTAMPTZ` were added. `ck_company_staff_onboarding_status` restricts values to pending and completed. `ck_company_staff_onboarding_completion` requires a completion timestamp exactly when onboarding is completed. The original key, unique employee code, unique NIC and user foreign key remain.
- `delivery_staff.zone_id UUID NOT NULL` references `iomdms.zones` through `fk_delivery_staff_zone` with `ON DELETE RESTRICT`. `idx_delivery_staff_zone_id` indexes the new column. The existing company staff foreign key and licence field remain.
- `manager_employee_code_seq`, `supervisor_employee_code_seq`, `worker_employee_code_seq` and `driver_employee_code_seq` are independent PostgreSQL sequences starting at 1 for future codes MGR000001, SP000001, OW000001 and DS000001. Each and the existing NET sequence returned `last_value = 1, is_called = false`.

Both databases now have 35 domain tables, 344 domain constraints and 92 domain indexes.

| Table or group                 | Rows per database |
| ------------------------------ | ----------------: |
| `system_users`                 |                 1 |
| `admins`                       |                 1 |
| `zones`                        |                 7 |
| Other domain tables            |                 0 |
| `public.password_reset_tokens` |                 0 |
| `public.migrations`            |                 7 |

Vismal has a valid UUID, an active Admin role, a verified email, a recorded password establishment time, a password hash that passed Laravel verification, and a matching Admin subtype. The Admin has no staff profile and an empty profile picture.

Zones verified in ISO weekday order are Veyangoda (1), Gampaha (2), Nittambuwa (3), Minuwangoda (4), Ja Ela (5), Migamuwa (6), and Mirigama (7).

The original development database matched its pre-reset sorted table-row fingerprint `00c02435b19e1f26b6947f4f278e9aa8aee201a8f7c8e335c3cb01f1a1c116ce`.

## Reproduction and rollback

The Pest refresh still checks PostgreSQL, the testing environment and the actual `iomdms_test` database. It applies the overlay after the seven existing migrations and leaves fixtures to each test.

To prepare the optional interactive baseline, stop the manual demo and any tests, back up the target, load `IOMDMS_BASELINE_ADMIN_PASSWORD` in the current process from a local secret, then run the following for the required target. Clear the environment variable afterward.

```powershell
php database/sql/reset-testing-identity.php iomdms_test --reset-confirmed
php database/sql/reset-testing-identity.php iomdms_vismal_demo --reset-confirmed
```

Rollback of the destructive reset and overlay requires restoring the corresponding verified pre-change archive to that same testing database. Stop users of the target first, verify the actual PostgreSQL database name, and use a single-transaction custom archive restore. The original data and dropped staff statuses are recoverable from those archives.

There was no PostgreSQL session, cache, or job table in either database. Automated sessions use the array driver. The manual launcher uses file sessions in shared Laravel storage. Existing files there were retained to preserve development sessions. Old manual authentication references point to deleted UUIDs, and the replacement Admin has a fresh UUID.

## Compatibility findings

| Area                                                        | Dependency and effect                                                                                                                                                                                                                                                                                                                                          |
| ----------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `Admin/AccountController.php` and `admin/user-accounts.tsx` | Listing selects `staff.status` and uses the inactive value to compute `profile_state`. The revised schema returns PostgreSQL `42703`. The React row type and profile badge depend on that payload.                                                                                                                                                             |
| `VehicleRegistryController.php`                             | Driver choices use `s.status`; registration reads `company_staff.status` after locking the Driver. Both queries require a revised eligibility rule.                                                                                                                                                                                                            |
| `RouteRegistryController.php`                               | Stop display eligibility and worker selection filter on `s.status`.                                                                                                                                                                                                                                                                                            |
| `JourneyAssignmentController.php`                           | Route readiness and eligible Driver queries read `s.status`. The staff lock itself reads the row and needs no removed column. Driver-zone scheduling policy remains for subsequent implementation.                                                                                                                                                             |
| `DriverRouteWorkspaceController.php`                        | Driver entitlement and journey filtering read `s.status` and `staff.status`.                                                                                                                                                                                                                                                                                   |
| Feature fixtures and assertions                             | `AccountLifecycleTest`, `DriverRouteWorkspaceTest`, `JourneyAssignmentTest`, `RoleAuthorizationTest`, `RouteStopManagementTest`, `VehicleRegistryTest`, and `ZoneRouteRegistryTest` write or assert the removed staff status. Driver inserts in Driver Route Workspace, Journey Assignment, Role Authorization and Vehicle Registry fixtures also need a zone. |
| User model, Fortify and role middleware                     | Existing identity authentication and role checks use account state, email verification, roles and password hashes. Password establishment and operational onboarding are new database fields. Existing authentication actions do not maintain those fields yet.                                                                                                |
| Factories, seeders and manual demo tooling                  | The existing user factory and database seeders contain no direct staff status or Driver subtype writes. The legacy manual `demo.ps1 init` builds the old schema and generic demo accounts. Use the documented baseline mechanism for the revised local databases. Existing non-database demo fixtures that insert Drivers need a zone before reuse.            |

Focused `AdminAccountAdministrationTest.php` ran through the revised Pest refresh. Eleven tests passed and the account-listing assertion failed, with 88 assertions total. The removed-column query was independently reproduced on both databases. The complete suite was outside this database-only verification. Both fixtures were prepared after the focused run.

`DatabaseResetGuardTest.php` passed with one test and seven assertions. The configured web provider accepted the manual Admin credentials, and the account satisfies the verified-email and Admin-role route gates. Browser sign-in was outside these checks. Pint and Git whitespace validation passed.

Changed files are `database/sql/testing_identity_v1.sql`, `database/sql/reset-testing-identity.php`, `tests/Concerns/RefreshIomdmsDatabase.php`, and this report.
