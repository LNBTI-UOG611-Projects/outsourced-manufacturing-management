# IOMDMS

Integrated Outsourced Manufacturing and Distribution Management System.

The agreed development foundation will be integrated through **TempMain** after review. Work on individual development branches. Do not modify the original `main` branch as part of foundation preparation.

## Local PostgreSQL setup

Use a new, explicitly named PostgreSQL database. Do not initialize, reset or migrate the preserved `iomdms`, `iomdms_vismal_demo` or another developer's database.

1. Install locked dependencies with `composer install` and `npm ci`.
2. Copy `.env.example` to `.env` only if a local environment file does not exist. Configure the PostgreSQL host, port, username and password locally. Generate an application key only for a new environment with `php artisan key:generate`.
3. Create an empty database with an appropriately authorized local PostgreSQL role:

    ```powershell
    createdb --host=127.0.0.1 --port=5432 --username=postgres iomdms_tempmain_dev
    php artisan iomdms:database --database=iomdms_tempmain_dev --no-interaction
    ```

4. Point the developer environment's `DB_CONNECTION=pgsql` and `DB_DATABASE=iomdms_tempmain_dev` at that database. Leave `DB_URL` unset when using the separate connection fields. Build assets with `npm run build`.

The initializer imports the versioned confirmed domain SQL and applies the eight selected migrations. It refuses a nonempty database. It does not create application accounts, zones or business fixtures. Initial Admin provisioning remains an explicitly authorized team responsibility.

Use the [database setup and upgrade guide](database/sql/README.md) for the identity contract, existing-data backfills, overlay adoption and verification instructions. `composer run setup` no longer runs database migrations automatically.

Do not use plain `php artisan migrate` for initial setup: the starter migrations create unrelated `users`, session and runtime tables and overlap the domain password-reset migration. Do not use the historical testing overlay or reset helper to initialize a shared database.

## Verification

Create a separate local `iomdms_test` database once with `createdb --host=127.0.0.1 --port=5432 --username=postgres iomdms_test` if it does not already exist. Verify that its configured server is exclusively controlled for testing. Feature tests use only the guarded PostgreSQL `iomdms_test` database. The refresh verifies the actual connected database before resetting it and applies the same eight migrations used by initialization. Never point tests at a development, demo or shared integration database.

```powershell
php artisan test --compact
vendor/bin/pint --dirty --format agent
vendor/bin/phpstan analyse --memory-limit=512M --no-progress
npm run types:check
npm run check
npm run build
git diff --check
```

See the [staff registration and onboarding report](docs/testing/staff-registration-onboarding-report.md) for implementation scope, recorded evidence and remaining acceptance requirements. Keep local environments, logs, password/reset links, uploads, backups and `IOMDMS_PROGRESS_AUDIT.md` out of staging.
