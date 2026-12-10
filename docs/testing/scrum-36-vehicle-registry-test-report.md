# SCRUM-36 Vehicle Registry Test Report

**Updated** 10 December 2026 · **Branch** `work/vismal` · **Status** Accepted for local technical delivery.

## Approved behavior

Vehicles are privately owned by Drivers. The confirmed schema requires one Driver per vehicle, at most one vehicle per Driver, and a unique registration number of up to 40 characters. Ownership is immutable in this registry. There is no vehicle deletion or automatic vehicle registration during account creation.

| Role                      | Registry               | Approved writes                                                                                                                  |
| ------------------------- | ---------------------- | -------------------------------------------------------------------------------------------------------------------------------- |
| Admin                     | `/admin/vehicles`      | Register for an eligible Driver and edit the registration number. Initial stored availability is set by the server to Available. |
| Supervisor                | `/supervisor/vehicles` | Change stored availability after explicit confirmation.                                                                          |
| Manager                   | `/manager/vehicles`    | Read-only operational oversight.                                                                                                 |
| Driver and Outside Worker | No access              | None.                                                                                                                            |

All three registries retain search, filtering and pagination. Admin registration requires an active, verified Driver with an active company staff record and a Delivery Staff profile. It normalizes numbers, rejects duplicates including legacy case variants, and preserves the selected owner. Mutation payload validation rejects cross-role fields even on an otherwise authorized endpoint.

An unavailable vehicle can have previously scheduled or in-progress assignments. When marking it unavailable, the Supervisor sees counts by status and a manual-resolution warning if any assignments are affected. The server checks confirmation and compares the reviewed assignment IDs and statuses against current database state under the vehicle lock. A changed set requires reloading and reviewing again. The availability write leaves all assignment records and statuses intact. The registry performs no automated journey, stock custody, GPS or financial changes.

## Workforce and SCRUM-39 integration

Stored availability describes the vehicle itself. Effective assignment availability requires both confirmed Driver availability and stored vehicle availability, alongside the existing identity and ownership eligibility checks. A Driver becoming unavailable must leave stored vehicle status intact. When that Driver is available again, the vehicle may become eligible if its stored status and the remaining checks permit it.

The confirmed schema has `driver_leave_requests` with dates and pending, approved and rejected states. The available pinned D3 workforce reference (`b480bba5e4ceeaee74e2f101f0929d10bf4797fc`) provides no live Driver availability contract. The absence of a leave record therefore supplies no positive availability signal. The UI shows stored vehicle status only.

SCRUM-39 must obtain authoritative Driver availability for the proposed assignment interval. Expected cases are: confirmed Driver availability plus an available owned vehicle may proceed when other checks pass, an unavailable Driver or vehicle must be denied, unknown Driver availability must prevent allocation pending authoritative confirmation, and a vehicle belonging to a different Driver must be denied. Verify that Driver state changes leave stored vehicle status intact. These are future integration cases and are not live workforce test results.

Registry writes take advisory lifecycle lock `81219001`, reload and lock the actor, then check role, verification, active state and the original session fingerprint. They take the Delivery Staff row lock with `FOR NO KEY UPDATE`, followed by the Driver account and staff rows and then the vehicle row for edits. The `xmin` version rejects stale edits across both write paths. The vehicle update and lifecycle-independent vehicle audit commit together.

Future assignment writers must take the same Driver and vehicle locks in that order and recheck availability and immutable ownership before allocation. Changes affecting the scheduled or in-progress set must synchronize on the same vehicle lock so the Supervisor's confirmation check is reliable. Preserve D2's Driver lock contract and coordinate D3's authoritative availability writes and checks before enabling live allocation. Acquire any required lifecycle gate before row locks. The registry takes no route, assignment or custody row locks.

## Verification evidence

| Evidence                        | Result                                                                                                                                                                                                                                                                                                                                                      |
| ------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Previous implementation         | 154 tests, 925 assertions and passing quality checks. Two real HTTP contention trials produced one committed vehicle/audit and one rejection each for duplicate registration and stale edits. These results describe the former Manager-controlled implementation.                                                                                          |
| Developer browser history       | Testing reached M06 under the former rules. Existing demo history includes one Manager registration audit and two Manager update audits. Those records are historical evidence. Permission, initial availability and assignment-blocking scenarios are superseded. Existing UI, normalization and ownership observations remain applicable where unchanged. |
| Corrected focused suite         | 8 tests and 190 assertions passed. Exercises role boundaries, default status, crafted payloads, eligibility, uniqueness, filtering, pagination, versions, confirmation, warning accuracy, assignment retention, audit rollback and session revocation.                                                                                                      |
| Corrected full regression       | 154 tests and 992 assertions passed.                                                                                                                                                                                                                                                                                                                        |
| Cross-role HTTP contention      | Two independently authenticated PHP workers waited on advisory lock 81219001 with the same vehicle version. Admin rename returned 302 and Supervisor availability returned 422. One audit committed and ownership was preserved.                                                                                                                            |
| Changed-warning HTTP contention | One Supervisor request reached the lock with a previously reviewed empty assignment set. The coordinator committed a scheduled assignment before releasing the lock. The request returned 422, stored availability and audit count were unchanged, and the scheduled assignment remained.                                                                   |
| Quality                         | Pint, PHPStan with 512 MB, TypeScript, Vite Plus formatting and lint, production build, Markdown formatting and Git whitespace validation passed.                                                                                                                                                                                                           |
| Test database                   | Actual connected PostgreSQL database verified as local `iomdms_test`. Post-run baseline had 35 domain tables, zero domain rows and seven migrations. Net-number sequence had `last_value=1` and `is_called=false`.                                                                                                                                          |
| Demo                            | Earlier fixtures, changes and audits were preserved. Verified a fresh demo archive by listing and decoding it before adding the dedicated S36 Admin. Development was outside the write scope.                                                                                                                                                               |

## Developer acceptance and final backend verification

Vismal confirmed all four corrected browser scenarios passed on 10 December 2026.

| Scenario | Result                                                                                                      |
| -------- | ----------------------------------------------------------------------------------------------------------- |
| R01      | PASS. Admin registered a vehicle and edited its registration number.                                        |
| R02-A    | PASS. Supervisor reviewed the scheduled-assignment warning, confirmed and marked the vehicle unavailable.   |
| R02-B    | PASS. Supervisor reviewed the in-progress assignment warning, confirmed and marked the vehicle unavailable. |
| R03      | PASS. Manager had read-only access and cross-role access was denied.                                        |

Read-only inspection of local `iomdms_vismal_demo` found the following persisted state.

| Vehicle            | Owner                | Stored availability | Assignment state | Audit evidence                                                                                                           |
| ------------------ | -------------------- | ------------------- | ---------------- | ------------------------------------------------------------------------------------------------------------------------ |
| `S36-ADMIN-EDITED` | S36 Spare Driver     | Available           | None             | One Admin registration at `S36-ADMIN-NEW` and one Admin rename. Availability and ownership persisted through the rename. |
| `S36-SCHEDULED`    | S36 Scheduled Driver | Unavailable         | Scheduled        | One Supervisor update from Available to Unavailable.                                                                     |
| `S36-ACTIVE`       | S36 Active Driver    | Unavailable         | In progress      | One Supervisor update from Available to Unavailable.                                                                     |

There were exactly seven vehicle audits: the four expected corrected writes and three preserved Manager audits from the superseded implementation (one registration and two updates). No unexpected vehicle mutation or audit was found. Comparing all 35 domain tables with the verified pre-acceptance demo backup identified only the dedicated synthetic Admin, the new vehicle, the two authorized availability changes and four new audit rows. All other rows, including the assignment records, matched. This final verification used read-only inspection. Development was outside the write scope.

The bounded final review confirmed the role-specific routes, locked actor and session checks, server-controlled initial status, immutable ownership, uniqueness checks, stale-write rejection, current assignment confirmation and transactional audits. The UI retains the existing workspace and registry conventions. No schema or migration changes are part of this delivery. The accepted full regression was retained because finalization changed documentation only.

## Browser retest reference

Use the existing loopback demo on port 8020 and separate browser profiles for Admin, Supervisor and Manager. Use the dedicated synthetic accounts supplied separately. Preserve the previously edited `S36-RENAMED` and its historical audits. Filter on the suggested registration number for each check.

| ID  | Steps                                                                                                                                                                                                     | Expected outcome                                                                                                                                                                                                                                           |
| --- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| R01 | Open Admin → Vehicles. Register `s36-admin-new` for **S36 Spare Driver**. Reopen the row and edit the number to `S36-ADMIN-EDITED`.                                                                       | Creation has no availability selector. After reload, the uppercase number and fixed owner persist and stored status is Available. Editing offers only the number. The two successful writes add one registration audit and one update audit for the Admin. |
| R02 | Open Supervisor → Vehicles & Drivers. For `S36-SCHEDULED`, select Unavailable and read the warning. Check that saving is disabled before confirmation. Confirm, save and reload. Repeat for `S36-ACTIVE`. | The warnings report one scheduled and one in-progress assignment respectively. The vehicle statuses become Unavailable. Both assignments remain in their original states, and two Supervisor update audits are added.                                      |
| R03 | Sign in as Manager and inspect Vehicles. Try the Admin and Supervisor registry URLs in the Manager session.                                                                                               | Manager sees the latest statuses and no write controls. Both cross-role workspace requests return 403.                                                                                                                                                     |
| R04 | Compare the Admin and Supervisor registry controls and reload the changed rows. In the demo database, read the relevant vehicle, assignment and audit rows.                                               | Supervisor can edit only stored availability. Admin can change only the registration number on existing rows. Confirm persisted states and actor-specific audits. Historical Manager audits remain distinct from the new evidence.                         |

Unaffected normalization, ownership, filtering and pagination checks need no separate repeat. Full Driver availability and SCRUM-39 allocation remain future integration work.

## Changed files

- `app/Http/Controllers/VehicleRegistryController.php`
- `routes/web.php`
- `resources/js/components/application/admin-navigation.ts`
- `resources/js/components/application/manager-navigation.ts`
- `resources/js/components/application/supervisor-navigation.ts`
- `resources/js/components/application/vehicle-registry.tsx`
- `resources/js/pages/admin/vehicles.tsx`
- `resources/js/pages/manager/vehicles.tsx`
- `resources/js/pages/supervisor/vehicles.tsx`
- `tests/Feature/VehicleRegistryTest.php`
- `docs/testing/scrum-36-vehicle-registry-test-report.md`
