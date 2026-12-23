<?php

use App\Actions\StaffOnboarding;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Tests\TestCase;

uses(TestCase::class);

test('batched directory verification keeps verified staff without optional photos', function () {
    config(['onboarding.profile_photo_required' => false]);
    $accounts = new Collection(array_map(static fn (string $role): User => (new User)->forceFill([
        'user_id' => $role, 'role' => $role, 'email_verified_at' => now(), 'password_set_at' => now(),
        'account_status' => 'active', 'profile_pic' => null,
    ]), ['manager', 'supervisor', 'delivery_staff']));

    expect(StaffOnboarding::verifiedAccounts($accounts)->modelKeys())->toBe($accounts->modelKeys());
});

test('batched verification preserves email password role and required photo restrictions', function (array $changes, bool $photoRequired) {
    config(['onboarding.profile_photo_required' => $photoRequired]);
    $account = (new User)->forceFill(array_replace([
        'user_id' => 'staff', 'role' => 'manager', 'email_verified_at' => now(), 'password_set_at' => now(),
        'account_status' => 'active', 'profile_pic' => null,
    ], $changes));

    expect(StaffOnboarding::verifiedAccounts(new Collection([$account])))->toBeEmpty();
})->with([
    [['email_verified_at' => null], false],
    [['password_set_at' => null], false],
    [['role' => null], false],
    [[], true],
    [['role' => 'admin'], false],
]);

test('directory verification does not hide deactivated staff from lifecycle management', function () {
    config(['onboarding.profile_photo_required' => false]);
    $account = (new User)->forceFill([
        'user_id' => 'staff', 'role' => 'supervisor', 'email_verified_at' => now(), 'password_set_at' => now(),
        'account_status' => 'deactivated', 'profile_pic' => null,
    ]);

    expect(StaffOnboarding::verifiedAccounts(new Collection([$account]))->modelKeys())->toBe(['staff']);
});
