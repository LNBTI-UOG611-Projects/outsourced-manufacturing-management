<?php

use App\Distribution\PreJourneyDispatch;
use App\Distribution\StockCustodyInput;
use App\Distribution\StockHandover;
use App\Distribution\TransferEligibility;
use App\Distribution\TransferOperation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class);

function custodyInput(): array
{
    return ['confirmed' => true, 'submission_id' => '00000000-0000-4000-8000-000000000001',
        'item_ids' => ['00000000-0000-4000-8000-000000000002', '00000000-0000-4000-8000-000000000003']];
}

function plannedCustodyAssignment(array $changes = []): stdClass
{
    return (object) array_replace(['route_status' => 'approved', 'status' => 'scheduled', 'started_at' => null, 'finished_at' => null,
        'schedule_date' => '2026-12-28', 'owner_delivery_staff_id' => 'driver', 'delivery_staff_id' => 'driver',
        'vehicle_status' => 'available', 'driver_zone_id' => 'zone', 'zone_id' => 'zone'], $changes);
}

test('issue input preserves only explicitly selected unique NET identifiers', function () {
    $payload = custodyInput();
    $payload['item_ids'] = [$payload['item_ids'][1]];
    expect(StockCustodyInput::validate(Request::create('/', 'POST', $payload)))->toBe([
        'submission_id' => $payload['submission_id'], 'item_ids' => [$payload['item_ids'][0]],
    ]);
});

test('empty duplicate unconfirmed or client-controlled transfer evidence is rejected', function (array $changes) {
    expect(fn () => StockCustodyInput::validate(Request::create('/', 'POST', array_replace(custodyInput(), $changes))))->toThrow(ValidationException::class);
})->with([
    [['confirmed' => false]], [['item_ids' => []]], [['item_ids' => ['invalid']]],
    [['item_ids' => ['00000000-0000-4000-8000-000000000002', '00000000-0000-4000-8000-000000000002']]],
    [['from_user_id' => 'spoofed']], [['outcomes' => ['unchecked' => 'transferred']]], [['status' => 'completed']],
]);

test('upcoming approved scheduled journeys can receive stock without starting the journey', function () {
    expect(PreJourneyDispatch::canIssue(plannedCustodyAssignment(), '2026-12-21'))->toBeTrue();
});

test('unapproved cancelled started past or mismatched Driver and vehicle contexts cannot issue', function (array $changes) {
    expect(PreJourneyDispatch::canIssue(plannedCustodyAssignment($changes), '2026-12-21'))->toBeFalse();
})->with([
    [['route_status' => 'proposed']], [['route_status' => 'cancelled']], [['status' => 'in_progress']], [['status' => 'completed']],
    [['status' => 'cancelled']], [['started_at' => '2026-12-21T08:00:00+05:30']], [['schedule_date' => '2026-12-14']],
    [['owner_delivery_staff_id' => 'other-driver']], [['vehicle_status' => 'unavailable']], [['driver_zone_id' => 'other-zone']],
]);

test('pre-journey custody evidence remains interpretable after the approved journey starts', function () {
    $event = (object) ['type' => 'company_to_driver', 'route_stop_visit_id' => null, 'route_status' => 'approved', 'assignment_status' => 'scheduled',
        'sender_role' => 'supervisor', 'recipient_role' => 'delivery_staff', 'to_user_id' => 'driver', 'delivery_staff_id' => 'driver',
        'route_id' => 'route', 'zone_id' => 'zone', 'schedule_date' => '2026-12-28', 'handover_date' => '2026-12-21T08:00:00+05:30', 'started_at' => null, 'finished_at' => null];
    $facts = ['phase' => 'pre_journey', 'operation' => 'dispatch', 'route' => 'route', 'zone' => 'zone', 'schedule_date' => '2026-12-28'];
    expect(PreJourneyDispatch::matchesEvent($event, $facts))->toBeTrue();
    $event->assignment_status = 'in_progress';
    $event->started_at = '2026-12-28T08:00:00+05:30';
    expect(PreJourneyDispatch::matchesEvent($event, $facts))->toBeTrue();
    $event->handover_date = '2026-12-28T09:00:00+05:30';
    expect(PreJourneyDispatch::matchesEvent($event, $facts))->toBeFalse();
    $event->handover_date = '2026-12-21T08:00:00+05:30';
    expect(PreJourneyDispatch::matchesEvent($event, [...$facts, 'zone' => 'other-zone']))->toBeFalse()
        ->and(PreJourneyDispatch::matchesEvent($event, [...$facts, 'phase' => 'untrusted']))->toBeFalse();
});

test('non-Supervisors cannot reach the issue write transaction', function () {
    DB::shouldReceive('transaction')->never();
    $request = Request::create('/', 'POST', custodyInput());
    $request->setUserResolver(fn () => User::factory()->make(['role' => 'delivery_staff', 'email_verified_at' => null, 'password_set_at' => null]));
    expect(fn () => app(StockHandover::class)->issueBeforeJourney($request, 'unused', 'unused'))->toThrow(HttpException::class);
});

test('NETs held by another Driver cannot be selected for a new initial dispatch', function () {
    $item = (object) ['status' => 'planned'];
    $custody = ['state' => 'awaiting_delivery', 'hasUnscopedTransfer' => false,
        'latestTransferAt' => '2026-12-20T08:00:00+05:30', 'holderKind' => 'driver', 'holder' => 'other-driver', 'holdingAssignment' => 'other-assignment'];
    expect(TransferEligibility::snapshot(TransferOperation::Dispatch, $item, $custody, 'assignment', 'driver', CarbonImmutable::parse('2026-12-21T08:00:00+05:30')))->toBeNull();
});
