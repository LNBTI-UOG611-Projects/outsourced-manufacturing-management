# Simulated business clock and Driver navigation

## Current setup and diagnosis

Read-only inspection on 23 December 2026 confirmed the shared Neon route is scheduled for 28 December. Kusum and Onethra are Verified; Rupawathi is Partially Verified. The actual normal-mode lock is the scheduled date, not the finalized partial receipt. Routes now displays that specific reason.

The existing manual database has 13 migrations and no 28 December route. The isolated automated database has the required 16 migrations. This task did not migrate, reset or populate either manual or shared databases. No customer records or credentials were copied.

## Clock configuration

BusinessClock is the central service for route/journey business dates. It does not use Carbon::setTestNow in application code or alter the OS/database clocks. It is disabled by default.

A private ignored file `.env.business-clock.local` has been created with simulation disabled and this configured target:

```dotenv
IOMDMS_TEST_CLOCK_ENABLED=false
IOMDMS_TEST_DATETIME="2026-12-28 08:00:00"
```

Keep this shared private clock file disabled. The dedicated ignored `.env.journey-demo.local` profile sets IOMDMS_READ_PRIVATE_CLOCK_FILE=false, APP_ENV=local, APP_DEBUG=true and its own simulated datetime. APP_KEY, credentials, `.env` and `.env.neon.local` remain unchanged. The file only supplies clock settings; it cannot override database credentials or debug mode. The frozen effective time is interpreted in Asia/Colombo.

Simulation is permitted only in local debug mode, or explicitly opted-in isolated test configuration. Production, debug-disabled local mode and unapproved testing configurations fail closed. An invalid date is rejected. A SIMULATED TIME - TEST MODE banner shows the effective time. On a non-allowlisted database it also explains that simulated operations are read-only.

Browser simulation allows only actual loopback PostgreSQL on 127.0.0.1:5432 with database iomdms_avishka_journey_demo. Automated testing allows iomdms_test only when APP_ENV=testing; local browser mode explicitly rejects it and iomdms_avishka_manual. The server verifies current_database(), inet_server_addr() and inet_server_port() before writing. Neon iomdms_shared and other local databases are blocked, even with the clock flag enabled. Request parameters, cookies and frontend flags cannot enable the clock.

Driver/Supervisor route week filters and journey eligibility use the same effective business date. Audit, started_at, arrived_at, receiver results and GPS freshness retain real timestamps. A simulated start records its business context in journey.started; later journey authorization verifies that context rather than requiring the real start date to equal the simulated scheduled date. GPS still requires a real reading within 100 m, accuracy at most 50 m and age at most 60 seconds.

Simulated arrival still requires its separate DRIVER_SIMULATED_ARRIVAL_ENABLED server flag plus local database validation, active assigned journey and next-stop authorization. It creates an explicit simulation audit and no GPS telemetry.

## Exact safe testing now

Run these commands from the existing work/avishka checkout. They select only the already initialized local test schema, use rollback-only fixtures and do not reset or migrate:

```powershell
$env:APP_ENV = 'testing'
$env:DB_CONNECTION = 'pgsql'
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '5432'
$env:DB_DATABASE = 'iomdms_test'
$env:DB_URL = ''
$env:DATABASE_URL = ''
$env:IOMDMS_TEST_EXISTING_SCHEMA = 'true'
vendor\bin\pest.bat tests/Unit/BusinessClockTest.php tests/Feature/DriverJourneyWorkflowTest.php
```

The test guard verifies the actual loopback database identity. Test cases use synthetic fixtures, explicitly opt into the simulated clock where needed, check before/on/after 28 December, and exercise local starts and arrivals while real timestamps remain 23 December. Close that shell afterward so its process-local overrides are not reused for normal development.

## Navigation correction

The old selection-restoration effect issued additional router.get visits, including StrictMode effect replays, that could compete with tab navigation or browser history. Persistence now only stores validated selection; links carry the required route/week parameters in the original navigation request. Home never receives route parameters, explicit clearing is respected, and Back is not rewritten by a restoration request.

The previous full-screen map stacking layer was above the bottom navigation. The map now occupies only the area above the navigation and stays below it; dialogs retain their higher stacking layer. Slider layers stay below navigation. Tab requests show loading feedback, suppress repeated taps on the same pending target, clear on completion/cancellation/failure, and allow another tab to supersede a pending navigation. There are no artificial delays.

The rapid-navigation browser check also reproduced a Leaflet zoom-transition callback on an already removed map (`_leaflet_pos`). Driver map fitting now uses animate:false and the map disables zoom/fade/marker transition animations, avoiding callbacks against removed panes during page switches.

## Dedicated browser demo verified on 23 December 2026

The original port-8019 process selected neon.local, iomdms_shared, debug=false and simulation disabled. Its effective date was 23 December, not the approved route date of 28 December. Receipts were finalized; vehicle, zone, stop order, leave and active-journey checks were clear. Neon is never allowlisted for simulated writes.

The separate local iomdms_avishka_journey_demo was verified empty before initialization with the existing 16 migrations. Six synthetic accounts, three ordered stops, three 25-item stocks and three independently finalized Company receipts were created through the normal offer/confirmation services. No shared records or credentials were copied. Original environment files and existing databases were preserved.

Launch the isolated profile with powershell -ExecutionPolicy Bypass -File "$env:TEMP\Start-IomdmsJourneyDemo.ps1" after stopping only this project's existing port-8019 server. Vite remains on localhost:5173. The private profile freezes business time at 2026-12-28 08:00 Asia/Colombo; real event timestamps remain unchanged. No cached configuration is used.

Actual authenticated mobile browser verification confirmed a green slider, one slide-to-start request, the Leaflet map and one simulated first-stop arrival. Current demo state is in_progress, Kusum arrived, no completed stops and no finished route. Receipts are completed/completed/partial; 74 NETs remain with Driver and NET-000075 remains at Company. There are zero pending receipts, Worker handovers or location_updates. Both immutable-history triggers remain enabled.

Generated account credentials are stored outside Git as per-user Windows-encrypted PSCredential files in TEMP (iomdms-journey-driver.clixml, supervisor, manager, kusum, onethra and rupawathi equivalents). Do not record plaintext credentials in documentation. Restarting preserves this already-started journey; it does not reset fixtures or replay events.

Custody evidence after a simulated start requires the matching server-recorded journey.started business-clock context and verified local isolation. It does not replace real audit timestamps or weaken normal production date checks.
