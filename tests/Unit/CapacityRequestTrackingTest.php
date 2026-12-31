<?php

use App\Manufacturing\CapacityRequestTracking;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class);

afterEach(fn () => CarbonImmutable::setTestNow());

test('only Pending requests can enter a decision or cancellation transition', function () {
    CapacityRequestTracking::requirePending('pending');
    expect(true)->toBeTrue();
});

test('terminal decisions and cancellations cannot be overwritten', function (string $status) {
    CapacityRequestTracking::requirePending($status);
})->with(['approved', 'rejected', 'cancelled'])->throws(ValidationException::class);

test('pending submissions use the actual clock and have no review metadata', function () {
    CarbonImmutable::setTestNow('2026-12-30T10:30:45.123456+05:30');
    $tracking = CapacityRequestTracking::submission();
    expect(CarbonImmutable::parse($tracking['requested_at'])->equalTo(CarbonImmutable::now()))->toBeTrue()
        ->and($tracking['reviewed_by'])->toBeNull()->and($tracking['reviewed_at'])->toBeNull()
        ->and(array_keys($tracking))->toBe(['requested_at', 'reviewed_by', 'reviewed_at']);
});

test('review metadata identifies the Supervisor and preserves submission fields', function () {
    CarbonImmutable::setTestNow('2026-12-30T11:30:45.654321+05:30');
    $user = (new User)->forceFill(['user_id' => 'a7ec9379-e670-4d34-b116-c5e5b4462343', 'role' => 'supervisor']);
    $tracking = CapacityRequestTracking::review($user);
    expect($tracking['reviewed_by'])->toBe($user->getKey())
        ->and(CarbonImmutable::parse($tracking['reviewed_at'])->equalTo(CarbonImmutable::now()))->toBeTrue()
        ->and(array_keys($tracking))->toBe(['reviewed_by', 'reviewed_at']);
});

test('other roles cannot supply review metadata', function (string $role) {
    CapacityRequestTracking::review((new User)->forceFill(['user_id' => 'a7ec9379-e670-4d34-b116-c5e5b4462343', 'role' => $role]));
})->with(['admin', 'manager', 'outside_worker', 'delivery_staff'])->throws(AuthorizationException::class);

test('a Supervisor without an account identity cannot review', function () {
    CapacityRequestTracking::review((new User)->forceFill(['role' => 'supervisor']));
})->throws(AuthorizationException::class);
