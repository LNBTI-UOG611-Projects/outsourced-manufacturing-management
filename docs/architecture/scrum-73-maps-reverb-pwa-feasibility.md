# SCRUM-73 · Maps, Reverb and PWA feasibility

10 December 2026 · `work/vismal` · starting commit `81f6df26f6c382d4b046c2e9e46c6b6e87740816`

This loopback-only spike uses four illustrative locations near Colombo and one synthetic journey. It is disabled by default and the application returns 404 in production. No application navigation, operational data, or schema changes are required. The schema and Team H requirements supplied with the task are the integration reference. A separate proposal document was unavailable in the workspace.

## Decisions and evidence

| Check                                                                       | Status     | Evidence or next verification                                                                                                                                                                                                                                             |
| --------------------------------------------------------------------------- | ---------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Google credentials, budget and live Maps JavaScript rendering               | BLOCKED    | No approved credentials or billing. Use the labelled local sketch until access is approved.                                                                                                                                                                               |
| Numbered stops, route line and planned estimate                             | PASS       | Synthetic presentation. The sketch joins illustrative points. Its kilometres and duration are fixed mock figures.                                                                                                                                                         |
| Compute Routes request, waypoint mapping, metres to kilometres and duration | PASS       | Laravel HTTP fakes exercised the fixed request and reordered two sent intermediates. Live route quality and accuracy remain blocked by credentials.                                                                                                                       |
| Timeout, key rejection, quota and service failure                           | PASS       | Automated HTTP fakes verified a connection failure, upstream 403, 429 and 503, and sanitized responses.                                                                                                                                                                   |
| Reverb and Echo dependency compatibility                                    | PASS       | PHP 8.4.27, Laravel 13.40.0, Reverb 1.15.0, Node 22.22.2, React 19.3.1, Echo 2.6.3 and pusher-js 8.6.0 installed. Composer added 13 packages with zero updates or removals. npm added Echo, Pusher and tweetnacl without upgrading existing dependencies.                 |
| Private-channel HTTP authorization                                          | PASS       | Permitted IDs for Driver, Supervisor and Manager passed signing. Unrelated users, Admin, Outside Worker, guests, wrong channels and a revoked session were rejected.                                                                                                      |
| Browser subscription, display latency and explicit reconnect                | PASS       | Headless Edge subscribed through Echo to local Reverb, published and displayed a point, disconnected and resubscribed. One same-host event-to-display update after reconnect measured 19 ms. This is one sample, with no production performance inference.                |
| Reverb automatic reconnect after a server outage                            | PASS       | Developer confirmed recovery after an actual local Reverb restart. Broader production reconnection remains pending.                                                                                                                                                       |
| Manifest and scoped, non-caching worker                                     | PASS       | Feature checks covered manifest scope and icon response. Headless Edge saw the manifest, registered the worker, checked for an update and confirmed a controller inside the expected scope with empty Cache Storage. Worker replacement with a changed script is pending. |
| Narrow layout, GPS states and sample heartbeat                              | PASS       | Headless Edge at 390 CSS pixels showed the sketch without page overflow. Emulated deny and grant paths, a 30-second synthetic POST and stop passed. A browser callback stub verified the position-unavailable UI. Emulated offline/online status recovered.               |
| Browser install, update lifecycle and GPS on real devices                   | NOT TESTED | Physical Android and iOS runs are pending.                                                                                                                                                                                                                                |
| Production private-stream revocation and scaling                            | NOT TESTED | Requires the operational authorization model, a socket revocation strategy, shared Redis, and deployment tests.                                                                                                                                                           |

npm audit flagged `vite-plus` and its transitive `ws`, both already present in the starting lockfile. No dependency remediation was included in this spike.

Local security review checked the production and loopback gates, secret separation, fixed upstream URL and payload, sanitized errors, normal session and CSRF middleware on writes, exact channel grants and synthetic-only events. The worker has no fetch handler and no data cache. No raw coordinates are sent by the browser. Headless install prompting and worker replacement remain unverified. The developer confirmed offline handling during active sharing and successful recovery in the local browser.

### Google Maps and Routes

Proceed when restricted credentials and a spend limit are approved. Google lists 2D maps and driving directions for Sri Lanka. Verify actual coverage on the intended Sri Lankan roads before operational use. Compute Routes accepts up to 25 intermediate points and the published rate limit is 3,000 queries per minute. Optimization uses the higher tier, and 11 or more intermediates can change billing. As of this review, Google's global price table lists Compute Routes Pro at 5,000 free monthly calls and US$10 per 1,000 in the first paid tier. Maps JavaScript loads have separate pricing. Configure quotas and billing alerts before enabling live calls. [Coverage](https://developers.google.com/maps/coverage) · [Usage and billing](https://developers.google.com/maps/documentation/routes/usage-and-billing) · [Pricing](https://developers.google.com/maps/billing-and-pricing/pricing)

Use a website-restricted Maps JavaScript key and a separate server-only Routes key restricted by API and server egress IP. The server sends a fixed synthetic request with a field mask, a connection timeout and a total timeout. The zero-based returned indexes map to the submitted intermediate stop list, with the depot and destination unchanged. Supervisor approval is required before any suggested order becomes the plan. Keep Google content in memory for the demo. Review storage and attribution terms before persisting any Google-derived distance or route geometry. Display live geometry on the Google map with its visible attribution. [Waypoint optimization](https://developers.google.com/maps/documentation/routes/opt-way) · [Key restrictions](https://developers.google.com/maps/api-security-best-practices) · [Routes policies](https://developers.google.com/maps/documentation/routes/policies)

### Reverb and Echo

The demo uses a single private synthetic channel, direct synchronous broadcasting, loopback `ws` on port 8086 and explicit localhost origins. The same account role and UUID grant applies to subscription and publishing. Real use must resolve the current active assignment, assigned Driver, responsible zone Supervisor and explicitly authorized Manager at the server. The spike grants represent one synthetic active journey.

Private-channel authorization happens at subscription time. A stale connection can remain subscribed. Before publishing sensitive events, implement audience revocation for session loss, completed journeys and zone reassignment. Stop publication to obsolete channel generations, disconnect or expire their subscribers, and recheck recipients before delivering subsequent events, including after reconnect. Use TLS/WSS, exact origins, process supervision, load and lag monitoring, and Redis for scaling across Reverb nodes. If production broadcasts are queued, use a monitored queue worker and publish after committed writes. Keep SCRUM-82 shared authentication sessions a separate verification requirement. [Reverb](https://laravel.com/docs/13.x/reverb) · [Laravel broadcasting](https://laravel.com/docs/13.x/broadcasting)

### PWA

Proceed with an installable foreground experience after physical-device acceptance. The worker claims only the spike scope and has no fetch or caching logic. The page listens for permission errors, pauses the watch when hidden and stops it on user request. The 30-second attempt sends a synthetic heartbeat with an empty body. Device coordinates remain local and no payload is buffered for retry. A failed attempt is discarded. The next interval may attempt a new sample.

Android Chrome install prompts depend on browser criteria and user interaction. On iOS Safari install from the Share menu using Add to Home Screen. Loopback is trustworthy on the desktop host only. Use an approved HTTPS testing setup to evaluate a phone and keep the current loopback-only guard in place until a suitable device harness is agreed. Test permission prompts, resume, update lifecycle and install startup on each device. Foreground browser APIs and installed PWAs do not provide a continuous background GPS guarantee on Android or iOS. [Installability](https://developer.mozilla.org/en-US/docs/Web/Progressive_web_apps/Guides/Making_PWAs_installable) · [Geolocation permissions](https://developer.mozilla.org/en-US/docs/Web/API/Geolocation/watchPosition)

## Local startup and browser checks

Use a disposable local application context with synthetic, verified accounts only. Do not run the full test suite while it is serving a browser trial because the suite resets `iomdms_test`. Supply the fixture UUIDs from the isolated database. An isolated browser cookie name prevents mixing the spike session with other loopback apps.

1. Run `composer install`, `npm.cmd ci`, and `npm.cmd run build` from the repository. Use the existing guarded database setup for `iomdms_test`. Provision synthetic Driver, Supervisor and Manager accounts for allowed checks, plus unrelated Driver, Admin and Outside Worker accounts for denied checks.
2. In the PHP server PowerShell terminal, set the variables below. Use the same temporary Reverb values in the second terminal. Keep the real Google keys unset for mock mode. In the second terminal, run `php artisan reverb:start --host=127.0.0.1 --port=8086 --no-interaction`.

```powershell
$env:APP_ENV = 'local'
$env:APP_URL = 'http://127.0.0.1:8040'
$env:DB_CONNECTION = 'pgsql'
$env:DB_DATABASE = 'iomdms_test'
$env:DB_URL = ''
$env:SESSION_COOKIE = 'iomdms_s73'
$env:SESSION_DRIVER = 'cookie'
$env:CACHE_STORE = 'array'
$env:MAIL_MAILER = 'array'
$env:DISTRIBUTION_SPIKE_ENABLED = 'true'
$env:DISTRIBUTION_SPIKE_GOOGLE_ENABLED = 'false'
$env:REVERB_APP_ID = 'scrum73-local'
$env:REVERB_APP_KEY = '<temporary-public-app-key>'
$env:REVERB_APP_SECRET = '<temporary-secret>'
$env:DISTRIBUTION_SPIKE_DRIVER_ID = '<synthetic-driver-uuid>'
$env:DISTRIBUTION_SPIKE_SUPERVISOR_ID = '<synthetic-supervisor-uuid>'
$env:DISTRIBUTION_SPIKE_MANAGER_ID = '<synthetic-manager-uuid>'
php artisan serve --host=127.0.0.1 --port=8040 --no-reload
```

3. Visit `http://127.0.0.1:8040/distribution-spike/`. The synthetic map should show four numbered points and separate planned, estimated actual and payable states. For an approved live check only, set `DISTRIBUTION_SPIKE_GOOGLE_ENABLED=true`, `DISTRIBUTION_SPIKE_MAPS_BROWSER_KEY` and `DISTRIBUTION_SPIKE_ROUTES_SERVER_KEY` in the server environment. Sign in and select **Compute Google route**. Check the numbered order and Google polyline for the fixed synthetic coordinates.
4. Set an approved synthetic role grant, sign in, return to the demo, select **Connect**, then **Send synthetic point**. Record the displayed same-clock event-to-update latency. Repeat with denied accounts and as a guest. Stop and restart Reverb and confirm the transport reconnects and reauthorizes. After a session is revoked, verify a new subscription fails. Use the synthetic stream to observe that an existing subscription is a separate revocation problem.
5. Set a narrow browser viewport. Select **Register or check worker**, reload and inspect the scoped worker, manifest and empty Cache Storage. Try the browser install UI. Deny GPS, then grant it with a synthetic location override. Wait 30 seconds while the page is visible, check the synthetic sample result, then stop sharing. Simulate offline and online again. Confirm the browser does not queue a request while offline or replay an old sample.
6. Stop both servers, uninstall the demo or remove its worker from the dedicated browser profile, and remove only the synthetic fixtures you created. Confirm `iomdms_test` is empty before running the regression.

## Integration with SCRUM-36–43

| Task                             | Confirmed schema and boundary                                                                                                                                                                                                                    |
| -------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| SCRUM-36 · Vehicles              | `vehicles` is the registry and `route_assignments.vehicle_id` links the scheduled vehicle.                                                                                                                                                       |
| SCRUM-37 · Zone routes           | `routes` has zone ownership. Effective responsibility comes from `supervisor_zone_assignments`.                                                                                                                                                  |
| SCRUM-38 · Ordered stops         | `route_stops` belongs to a route and may reference `outside_workers`. Use explicit order and coordinate validation.                                                                                                                              |
| SCRUM-39 · Assignment            | `route_assignments` links the route, vehicle, Driver and schedule. Check eligibility, conflicts, journey status and authorization.                                                                                                               |
| SCRUM-40 · Driver workspace      | Show the assigned journey and ordered stops. `route_stop_visits` ties each stop to an assignment with composite foreign keys.                                                                                                                    |
| SCRUM-41 · Route planning        | `planned_dist_km` is a planning estimate. `actual_dist_km` is independently estimated from eligible journey evidence. `payable_dist_km` is reviewed and tied to confirmation time and actor.                                                     |
| SCRUM-42 · GPS stream            | `location_updates` belongs to one assignment. Authorize each foreground submission against the current active journey and apply validation, rate and retention policies. The proposed 30-day raw GPS retention requires organizational approval. |
| SCRUM-43 · Supervisor monitoring | Join the current assignment, route and effective zone responsibility before exposing fresh samples. Manager access needs explicit authorization.                                                                                                 |

## Developer acceptance and final UI verification

Vismal Kethmika confirmed all 12 checks on 10 December 2026 in the local browser.

| ID    | Result | Observation                                                                                                                                      |
| ----- | ------ | ------------------------------------------------------------------------------------------------------------------------------------------------ |
| M01   | PASS   | The synthetic route showed numbered stops, the suggested order and labelled mock distance and duration.                                          |
| M02-A | PASS   | An authorized account subscribed to the private channel.                                                                                         |
| M02-B | PASS   | A real Reverb broadcast reached both Driver and Supervisor. The developer observed one local sample of 18 ms.                                    |
| M02-C | PASS   | Manual disconnect and reconnect restored the private subscription.                                                                               |
| M02-D | PASS   | The browser automatically reconnected and received new events after an actual local Reverb restart.                                              |
| M02-E | PASS   | Other Driver, Admin, Outside Worker and guest subscriptions were denied.                                                                         |
| M03-A | PASS   | The 390 px layout fit the viewport.                                                                                                              |
| M03-B | PASS   | The worker registered, activated and persisted after reload.                                                                                     |
| M03-C | PASS   | Denying then restoring location permission produced the expected states.                                                                         |
| M03-D | PASS   | Foreground location triggered the 30-second synthetic submission.                                                                                |
| M03-E | PASS   | Offline was detected, no sample was queued and new samples resumed online.                                                                       |
| M03-F | PASS   | After **Stop location sharing**, a 40-second Network observation showed no location submissions. The unrelated session-status request still ran. |

The 18 ms developer observation and the earlier 19 ms headless sample are local observations. Production latency is unverified.

The worker status now reads the exact browser registration for the spike scope on load and follows installation and activation changes. An activated worker remains reported as activated when idle. The spike's shared-button wrapper applies readable brand colors to primary, outline and disabled actions without global changes.

Focused Edge verification passed for an initially unregistered worker, activation, a stopped worker followed by reload, and empty Cache Storage. Enabled and disabled buttons visible in mock mode measured a minimum text contrast of 14.01:1 in both light and dark themes, at full opacity. The optional live Google action uses the same wrapper. Its live provider flow remains blocked.

The final boundary review confirmed fail-closed environment and raw loopback checks for the page, manifest, worker, icons and POST endpoints. Reverb binds to loopback and accepts only the configured local origins. Public Vite output can include the generic page module, which contains no server keys or private records. The route gate controls the operational demo and its runtime props. Synthetic fixtures, secrets and launch files stay outside Git.

### Approved follow-up assignments

| Assignment            | Status     | Remaining verification                                                                                                     |
| --------------------- | ---------- | -------------------------------------------------------------------------------------------------------------------------- |
| SCRUM-41              | BLOCKED    | Live Google Maps and Routes checks with approved credentials, billing, quotas and separate key restrictions.               |
| SCRUM-40 and SCRUM-42 | NOT TESTED | Physical Android Chrome and iOS Safari installation and GPS behavior.                                                      |
| SCRUM-42              | NOT TESTED | Production channel authorization, revocation of existing subscriptions, GPS reliability and broader reconnection coverage. |
| SCRUM-78 and SCRUM-82 | NOT TESTED | Production privacy, WebSocket security, HTTPS, WSS and infrastructure verification.                                        |

## Regression and cleanup

- Focused feature suite: PASS, 8 tests and 46 assertions.
- Final full suite after the UI corrections on verified `iomdms_test`: PASS, 146 tests and 803 assertions. The earlier SCRUM-73 run had the same counts. The SCRUM-21 baseline was 138 tests and 758 assertions.
- Pint, PHPStan (512 MB), TypeScript, Vite Plus formatting (106 files), lint (90 files), production build and Git whitespace check: PASS. The build emitted its existing optional font and plugin timing notices.
- The temporary browser profile, local HTTP and WebSocket processes, and synthetic browser account were removed after the trial. Development and demo records were outside this spike's writes.
- Final acceptance cleanup stopped both listeners and removed the six verified synthetic accounts before the regression. Read-only checks found 35 domain tables and seven migrations in each database. Test domain rows returned to zero, and all three net-number sequences read `last_value=1`, `is_called=false`. Demo domain rows matched the checksum-verified pre-acceptance backup and development retained its five-row baseline.

## Changed files

- Dependency manifests and locks: `composer.json`, `composer.lock`, `package.json`, `package-lock.json`.
- Server: `app/Http/Controllers/DistributionSpikeController.php`, `app/Http/Middleware/AllowDistributionSpike.php`, `config/broadcasting.php`, `config/distribution-spike.php`, `config/reverb.php`, `routes/web.php`.
- Browser and assets: `resources/js/app.tsx`, `resources/js/pages/distribution-spike.tsx`, `resources/distribution-spike/icon-192.png`, `resources/distribution-spike/icon-512.png`.
- Verification: `tests/Feature/DistributionSpikeTest.php` and this report.
