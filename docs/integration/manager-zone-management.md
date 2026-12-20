# Manager Zone Management and Supervisor Assignments

## Approved lifecycle

Managers create and edit zones, search/filter responsive cards, and assign an
eligible Supervisor immediately after creation or later. Creation commits
independently of assignment. Delivery days are Monday 1 through Sunday 7.
Normalized case-insensitive duplicate zone names are rejected. Zone IDs and
historical relationships are preserved; referenced delivery days remain guarded.
The cards retain the Admin account-card styling, navy Edit and Assignment history actions.

Ordinary assignments must start on the current Asia/Colombo business date and
have a mandatory inclusive end date. Future and backdated ordinary submissions
are rejected. Only active Supervisors with verified email, established password,
completed onboarding, matching subtype and an existing owned photo qualify.
The server rechecks eligibility and Manager session authority inside transactions.
Ownership, generated status, timestamps and renewal descriptions are not editable
request fields.

Active, scheduled (linked renewals only), ended and cancelled are persisted. Effective-date queries revoke
expired assignments without a background job. A valid assignment remains
effective throughout its final day. Terminal ended/cancelled rows never regain
operational authority. Future renewal records use scheduled storage status but
cannot grant access until their start date. Cards expose current start/end dates,
Supervisor, state and actions; history includes Managers, timestamps, descriptions,
renewal links and cancellation evidence, newest first.

## Renewal and cancellation

Renew is offered only on an effective assignment's final day and only before a
renewal has been recorded. It requires a later end date and confirmation. The
original row and dates remain unchanged. A new record references that row,
starts the following day, retains Supervisor/zone, records the renewing Manager
and describes the extension. A unique parent index prevents duplicate renewals.
A gap, overlap, ineligible Supervisor or stale request fails closed.

Cancellation requires confirmation and a meaningful reason. It records cancelled
status, cancellation timestamp/Manager/reason, preserving planned dates, identity,
creation timestamp and existing Stock/journey/custody records. Authority is
released immediately and a new assignment can begin on the cancellation date.
Operational records are neither deleted nor automatically reassigned. Cancelled
or expired history cannot be edited or renewed. A future renewal is not silently
cancelled when its parent is cancelled; its recorded future commitment continues
and still participates in conflict protection.

Manual shortening of the original end date is replaced by explicit cancellation
or expiry. No zone/assignment deletion endpoint exists.

## Database and locking contract

Existing tables are iomdms.zones, iomdms.supervisor_zone_assignments and
transactional iomdms.audit_logs. The versioned lifecycle migration is migration
9 after the shared identity upgrade, followed by migration 10 for scheduled
renewal statuses. The immutable confirmed bootstrap is
unchanged. See [database setup](../../database/sql/README.md) for the targeted
command, legacy-data blockers, extension privileges and generated schema reference.

Both Supervisor-to-zone and zone-to-Supervisor relationships are temporally
one-to-one. The generated occupancy range includes both planned date endpoints.
For cancellation, its exclusive upper boundary is the Asia/Colombo cancellation
date, releasing that date for replacement while preserving earlier occupancy.
Cancellation timestamps preserve partial-day evidence; the range models date
reservation, not exact hours worked. Two GiST exclusion constraints reject
conflicting inserts and updates, including direct SQL and simultaneous sessions.
Legacy missing dates, scheduled/cancelled rows or overlaps stop the migration for
an explicit reviewed plan. No historical dates or events are fabricated.

Application mutations use advisory lock 81219001 shared with account lifecycle
and route mutations. Assignment writers lock Supervisor profile before zone,
then current assignment and eligibility records. This coordinates with existing
Weekly Stock endpoint locks. PostgreSQL xmin versions reject stale changes;
Laravel retries deadlocks. Known exclusion/renewal uniqueness violations become
validation errors; unrelated database exceptions propagate. Auditing is atomic.
Other writers must preserve the same eligibility, authorization and history
checks, even though overlap protection is also enforced by PostgreSQL.

Weekly Stock retains full-week and conflict checks. A continuous, explicitly
linked renewal chain for the same Supervisor/zone may supply whole-week coverage;
unrelated adjacent assignments, cancelled links and gaps cannot. New renewal
records never supply current authority before their effective start. Account
responsibility blocking ignores expired rows but protects future commitments.

## Deployment and verification boundaries

Neither preserved development nor manual database is migrated by implementation
tests. The manual assignment cleanup and migration 9 were separately approved
and completed. On 20 December migration 10 and the explicit Gampaha scheduled
status correction were approved and applied only to that manual database.
Dates, descriptions, cancellation metadata and other business records were
preserved. Unmigrated targets show an unavailable upgrade state. No additional
manual fixtures or manual acceptance results are assumed.

Automated tests run exclusively on verified PostgreSQL iomdms_test. They cover
lifecycle dates, authorization, eligibility, metadata, database constraints,
legacy-upgrade preservation/refusal, transaction rollback, request tampering,
manufacturing integration and concurrent application/SQL writes. Older tests
that deliberately simulate pre-migration conflicting history explicitly drop
only the two exclusion constraints inside their guarded rollback transaction;
new constraint and concurrent SQL tests keep both constraints installed. Fixture
cancellation events are synthetic test data, never production backfills.

## Focused manual acceptance after an approved upgrade

Earlier full-regression baseline on 19 December 2026: **824 tests passed, 7,510
assertions**, exclusively on guarded `iomdms_test`. This is a net increase of 26
tests and 124 assertions from the preceding 798/7,386 baseline. All six dedicated
assignment concurrency cases passed: three application assignment conflicts,
two raw SQL exclusion conflicts and a duplicate-renewal race. Pint, PHPStan,
TypeScript, formatting/lint, production build and whitespace checks passed.

The generated current-schema reference was compared byte-for-byte with a second
independent file-mode `pg_dump` (only terminal empty lines normalized): equal.
At that baseline, live catalog checks confirmed 35 domain
tables, nine migration entries, mandatory end dates, all metadata columns,
validated overlap exclusions, all five assignment foreign keys and the unique
renewal index. The confirmed bootstrap's Git blob hash remained unchanged.
The unchanged manual application returned HTTP 200 with the migration-required
state; no lifecycle acceptance mutations were performed there.

1. Create a zone, choose Skip, then assign later. Check search/day/state filters
   and Clear at desktop, tablet and mobile widths.
2. Confirm only eligible Supervisors are offered. Assign today with an end date;
   reject missing dates, yesterday, tomorrow and overlaps in either direction.
3. Confirm cards show the assigned Supervisor, dates and state. Before the final
   day there is no Renew action; direct renewal must also fail.
4. On the final day renew with a later end date. Inspect linked history and
   generated description, unchanged original dates and no duplicate continuation.
   The next-day record must not grant authority early.
5. Cancel an effective assignment with confirmation and reason. Verify planned
   dates stay intact, metadata appears in history, old authority is revoked and
   same-day reassignment succeeds. Existing operational records remain intact.
6. After expiry verify Ended history, Unassigned current responsibility and no
   Renew action. Create a new ordinary assignment today. Do not backdate records
   or alter the system clock to manufacture acceptance evidence.
7. Verify wrong-role/direct requests, stale tabs and ineligible Supervisors fail;
   existing route and manufacturing access follows current dates and full-week
   coverage. Review continuous linked renewal coverage separately from gaps.

## Final Manager UI and focused verification

Zone history uses compact cards with Active, Scheduled, Ended and Cancelled
filters, with currently effective assignments first. Cancellation is available
from the main Zone card, with confirmation; history has no cancellation button.
The Supervisor picker excludes existing current/future reservations and permits
selection again after cancellation or expiry.

Net Types uses responsive cards, name search, lifecycle filters and pagination.
Create/Edit popups manage the name and manufacturing price; status changes use
the card switch and permanent-deactivation button with confirmation. Price
history uses the expand action. No separate Details popup or description field
is present, following the final UI review. Existing rate validation, optimistic
rate checks, irreversible discontinuation and applied-price preservation remain
unchanged.

After the scheduled-status correction, focused lifecycle verification passed
90 tests with 609 assertions. Focused Net Type/rate verification passed 68 tests
with 550 assertions. The ten-migration schema reference was regenerated from
PostgreSQL and independently compared; dates and history were preserved during
the separately authorized manual migration. These runs are separate from the
earlier full-suite baseline; their totals must not be combined.

Pre-commit verification respects the instruction not to modify or reset any
database: database-backed feature tests are not rerun. The mocked reset-guard
test and database-free lifecycle/rate checks are used alongside the recorded
feature evidence, static analysis, frontend checks and schema-only inspection.
