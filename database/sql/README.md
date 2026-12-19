# IOMDMS PostgreSQL initialization and identity upgrades

## Versioned architecture

The confirmed SQL is the immutable SQL-first domain bootstrap. It contains 35 domain tables and remains aligned with the accepted D2 snapshot. The eight migration paths in `App\Actions\IomdmsDatabase::migrations()` are the authoritative initialization order:

1. Fortify identity columns.
2. Password reset tokens.
3. Net type lifecycle status.
4. Case-insensitive net type name uniqueness.
5. Worker/week stock uniqueness.
6. NET number sequence.
7. Stock item discrepancy constraints and indexes.
8. `2026_12_19_050618_upgrade_identity_to_shared_foundation`.

The last migration introduces the shared revised identity contract. Neither the historical testing overlay nor the destructive reset helper participates in this path. The default starter user/cache/job migrations are deliberately excluded. An initialized database has 35 domain tables, eight migration entries and the domain password-reset table; it does not automatically create session/cache/job tables.

## Fresh installation

Install dependencies from the lockfiles, prepare a new environment file and application key, and configure the separate PostgreSQL connection fields as described in the [root guide](../../README.md). The explicit target replaces the database name and disables a connection URL for this command; the host, port and credentials come from the configured `pgsql` connection.

```powershell
createdb --host=127.0.0.1 --port=5432 --username=postgres iomdms_tempmain_dev
php artisan iomdms:database --database=iomdms_tempmain_dev --no-interaction
```

Use an authorized PostgreSQL role and enter credentials securely when prompted. The command prints the actual connected database name, verifies that it matches the requested target, refuses preserved database names and refuses existing application tables or sequences. It imports the SQL transaction and then invokes Laravel's migrator with the explicit ordered paths. An unexpected migration failure is reported; it never resets the target. Once SQL import has succeeded, resume with explicit `--upgrade` after resolving the reported issue.

Running fresh initialization a second time fails safely. Running upgrade again after completion reports that nothing needs migrating. No default user, password, zone or business record is seeded. Provision the initial Admin through a separately approved secure process.

## Revised identity contract

| Object                                  | Contract                                                                                                                           |
| --------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------- |
| `system_users.password_set_at`          | Nullable `TIMESTAMPTZ`; null means password setup remains pending.                                                                 |
| `system_users.email_verified_at`        | Nullable `TIMESTAMPTZ`; legacy timestamps are interpreted as UTC. Confirm that historical convention before upgrading legacy data. |
| `system_users.account_status`           | Defaults to `active`; existing active/deactivated constraint remains.                                                              |
| `company_staff`                         | Obsolete `status` removed; `onboarding_status` is pending/completed and defaults to pending.                                       |
| `company_staff.onboarding_completed_at` | Null for pending and non-null for completed, enforced by a check constraint.                                                       |
| `delivery_staff.zone_id`                | Required UUID; indexed foreign key to zones with `ON DELETE RESTRICT`.                                                             |
| Employee codes                          | Independent BIGINT sequences for MGR, SP, OW and DS; existing identifiers remain unchanged.                                        |

Existing UUID identities, role constraints, case-insensitive email uniqueness, NIC and employee-code uniqueness, subtype keys and relational foreign keys are retained. The migration is forward-only. A rollback cannot reconstruct obsolete staff status or historical password-establishment facts; use a verified backup and a reviewed recovery procedure instead.

## Existing SQL-first databases and backfills

Do not run these commands against the preserved development/demo databases or another developer's database. Rehearse with a disposable database first, then obtain authorization for the chosen shared target. Back up that target and stop writers before an upgrade. The migration takes the account lifecycle advisory lock and exclusive locks on the three identity tables; allow a maintenance window.

A database already containing the complete historical overlay can adopt the migration without a backfill file:

```powershell
php artisan iomdms:database --database=iomdms_tempmain_dev --upgrade --no-interaction
```

A populated legacy schema requires an explicit reviewed JSON plan. Do not guess Driver zones, treat every existing hash as established onboarding, or equate old staff status with account verification.

```powershell
php artisan iomdms:database --database=iomdms_tempmain_dev --upgrade --backfill=C:/local-review/identity-backfill.json --no-interaction
```

The plan must map every existing record exactly once for each legacy section requiring conversion. Use actual existing UUIDs; the following identifiers are synthetic examples. Do not include passwords, hashes, tokens, credentials or recovery codes in the file. Keep environment-specific plans outside the repository.

```json
{
    "acknowledge_legacy_staff_status_removal": true,
    "users": {
        "00000000-0000-4000-8000-000000000073": {
            "password_set_at": "2026-12-19T00:00:00Z",
            "account_status": "active"
        }
    },
    "staff": {
        "00000000-0000-4000-8000-000000000073": {
            "onboarding_status": "completed",
            "onboarding_completed_at": "2026-12-19T00:00:00Z"
        }
    },
    "drivers": {
        "00000000-0000-4000-8000-000000000073": {
            "zone_id": "00000000-0000-4000-8000-000000000074"
        }
    }
}
```

Use `password_set_at: null` for an unestablished password, and pending/null for incomplete onboarding. Completed onboarding requires existing verified email and an explicitly established password. The upgrade may retain account status or deactivate an account; it cannot reactivate one. Inactive legacy staff must remain deactivated under the new account-state contract. Migration deactivations rotate remember tokens, remove outstanding password-reset tokens and produce the existing non-secret lifecycle audit event, preserving the revocation fingerprint history. All other passwords, identities and existing employee codes remain unchanged.

Driver zones must exist. The upgrade validates mappings before identity DDL and applies the identity changes transactionally. Missing/extra mappings, unsupported fields, invalid timestamps, inconsistent onboarding or missing zones fail closed. Sequences advance past the largest existing numeric code for their prefix and never move backward; sequence allocation during later application transactions may legitimately leave gaps. The database role needs sequence usage and the SELECT privilege used for code previews.

The schema and account-state migration does not certify user profile completeness. Photos remain private application files; Worker coordinates remain separately validated profile data. Legacy image paths outside the supported per-user storage pattern will require a new upload.

## Shared module integration

All teammates must stop querying or inserting `company_staff.status`. Use `system_users.account_status` for account activation, `company_staff.onboarding_status` for operational registration completion, and the shared readiness rules for sensitive operations. Full verification additionally requires email, established password and a stored photo, plus Worker coordinates. These are distinct states.

Driver creation now requires a zone and creates one owned unavailable vehicle. Driver-zone/route-zone consistency must remain enforced. Supervisor zones continue to come from active, effective-dated assignments; creating a Supervisor does not assign a zone. Preserve the imported manufacturing migrations and the existing NET sequence.

Avishka's pinned route execution, production monitoring, weekly stock and workforce queries need adaptation to the removed staff column. Abishek's current zone/assignment modules need independent reconciliation against this contract. No teammate business module is rewritten here.

## Verification and tooling boundaries

Pest validates the actual `iomdms_test` connection before resetting its schema. Its refresh uses the same ordered migrations and does not execute `testing_identity_v1.sql`. The native migration is tested for guarded initialization, explicit legacy mappings, data preservation and overlay adoption.

`testing_identity_v1.sql`, `reset-testing-identity.php` and the original baseline report remain historical local testing artifacts. Never run the reset helper as an upgrade. `demo.ps1 init` is retired; existing demo start/verify/stop/backup actions remain available and do not initialize the shared schema.

Production shared-session storage is still deferred to SCRUM-82. The excluded starter `sessions` table uses a numeric user reference and must not be assumed compatible with UUID identities. Do not install it as a substitute for the approved Redis verification plan.

## Historical baseline verification

Avishka's original SQL-first rehearsal created 34 domain tables. The synchronized confirmed snapshot includes StockItem discrepancies and creates 35. The December 14 testing-overlay report records the earlier seven-migration local state; the native identity migration now produces an eight-entry ledger on new integration databases.
