# IOMDMS

Integrated Outsourced Manufacturing and Distribution Management System.

## Supervisor Zone Staff

Zone Staff is the Supervisor's single paginated directory for verified Workers
and Delivery Staff in their currently effective zone. Search and role filters
run on the server. A Worker card's **See More** opens Personal Information;
**Manage Qualifications** opens Qualifications & Capacity in the same Worker
Details panel. Its header and keyboard-accessible tabs stay visible above one
scrollable body. Personal fields use two desktop columns and one mobile column.
Qualification forms edit inline, keep the Worker and tab after saving, and reload
that Worker's data. Delivery Staff use the same read-only details dialog without tabs.
Qualification data and active NET types load only for the opened Worker.

The popup shows compact white bordered `NET Type — capacity/week` cards, status
badges, and the navy pencil-and-Edit button. Edit one qualification at a time to
change its weekly capacity or Qualified/Disqualified status. Once added, a
qualification cannot be deleted: no Delete UI or API is exposed. Disqualification
retains capacity, existing allocations and history.
Existing validation,
weekly-allocation limits, stale-edit protection, auditing and zone authorization
continue to apply. Stock planning accepts only qualified active NET types.

The former Qualifications & Capacity page and navigation item are removed.
Authenticated legacy `/supervisor/qualifications-capacity` bookmarks redirect to
Zone Staff; its existing POST/PATCH qualification APIs remain available. The
Worker-only read endpoint is `/supervisor/zone-staff/{worker}/qualifications`.
No database migration or data conversion is required.

Account directories for Admin, Manager and Supervisor share `AccountDetailsPanel`:
one right-side layout (full width on narrow screens), a responsive grouped detail grid, identity header, status badges
and one scrollable body. Typed role mappings select applicable fields and use
`Not provided` for unavailable values. Worker-only tabs reuse the existing
Supervisor qualification component. Admin and Manager directories load the same
qualification rows through role-authorized read-only endpoints, without Add or
Edit controls; Manager target visibility still follows the existing staff-access
rules. Qualification mutations remain Supervisor-only. Existing permitted account actions remain caller-owned
slots. My Profile reuses the detail grid while keeping its editing, photo,
security and location workflows separate.

The shared account card centers identity and places a verification indicator on
the avatar. Hover, focus or tap reveals only outstanding existing requirements;
the panel provides the same information without hover. Action slots preserve
each role's existing edit, activation, qualification and setup-link permissions.
No card selection or qualification counts are introduced.

Status chips default to **All Users**. Counts cover the complete authorized,
searched, zone-filtered directory before pagination. Status counts respect the
selected role and exclude the status facet itself; role counts respect the
selected status and exclude the role facet itself. One grouped SQL aggregate
supplies both facets. Private-photo existence retains its storage check using a
minimal identity cursor. Supervisor scope remains verified active zone staff, so
its Deactivated and Not Verified filters correctly have no matching records.

All five roles use the existing `settings/profile` page with shared profile
header, personal-information, editor and section components. Outside Workers
also see Manufacturing Location and their own read-only qualifications and
weekly capacities. Profile refreshes read current qualification values through
the same qualification reader; no Worker qualification-write endpoint is added.
Photo upload, permitted personal edits, password changes, 2FA and location
validation retain their existing endpoints and authorization. Automated component
and non-writing backend checks cover these shared views; interactive browser
acceptance remains separate from those checks.

The agreed development foundation will be integrated through **TempMain** after review. Work on individual development branches. Do not modify the original `main` branch as part of foundation preparation.

## Avishka's existing local setup

Work on `work/avishka`. Preserve `iomdms` and its normal `.env` configuration. Guarded automated tests use `iomdms_test`; manual testing reuses the existing database renamed to `iomdms_avishka_manual`, through the existing isolated launcher on port 8019. Do not create replacement databases or point the normal development environment at the manual database.

Start the existing manual environment with the following local command. Use `-Stop` to stop only that server. The launcher verifies the actual manual database through Laravel before startup, uses the log mailer, and does not publish a database-verification HTTP endpoint.

```powershell
& (Join-Path $env:TEMP 'iomdms-weekly-stock-demo\Start-WeeklyStockDemo.ps1')
```

The preserved `iomdms` database retains its legacy identity schema and is not a compatible runtime target for the integrated foundation. Use the isolated manual environment for browser work. Do not run migrations against the preserved database to resolve this intentional separation.

Develop and verify assigned features on the responsible developer's branch. Avishka uses `work/avishka`, Vismal uses `work/vismal`, and Abishek uses `work/abhishek`. Use an explicitly approved feature branch when needed. Commit and push completed features to the responsible developer's branch after individual review.

Keep the shared authentication and dashboard foundation on `main`. Pull requests into `main` require explicit team approval during final integration. Coordinate shared schema changes and cross-module dependencies with the team, and preserve all approved targeted migrations in version control. Individual feature acceptance and final integration acceptance are separate milestones.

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

The initializer imports the versioned confirmed domain SQL and applies the ten selected migrations, including the Supervisor assignment lifecycle and scheduled-renewal status correction. It refuses a nonempty database. It does not create application accounts, zones or business fixtures. Initial Admin provisioning remains an explicitly authorized team responsibility.

Use the [database setup and upgrade guide](database/sql/README.md) for the identity contract, existing-data backfills, overlay adoption and verification instructions. `composer run setup` no longer runs database migrations automatically.

Do not use plain `php artisan migrate` for initial setup: the starter migrations create unrelated `users`, session and runtime tables and overlap the domain password-reset migration. Do not use the historical testing overlay or reset helper to initialize a shared database.

## Verification

Create a separate local `iomdms_test` database once with `createdb --host=127.0.0.1 --port=5432 --username=postgres iomdms_test` if it does not already exist. Verify that its configured server is exclusively controlled for testing. Feature tests use only the guarded PostgreSQL `iomdms_test` database. The refresh verifies the actual connected database before resetting it and applies the same ten migrations used by initialization. Never point tests at a development, demo or shared integration database.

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
