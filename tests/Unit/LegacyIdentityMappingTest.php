<?php

use App\Actions\UpgradeLegacyLocalIomdms;
use Illuminate\Database\Connection;

function legacyIdentityExample(): array
{
    return ['user_id' => '12f1e858-0549-49bf-972e-17113e3ab105', 'email' => 'legacy@example.com', 'role' => 'manager',
        'account_status' => 'active', 'password_hash' => 'synthetic-local-hash', 'password_set_at' => null];
}

test('legacy identity plan requires UUID email role and credential agreement without inventing timestamps', function () {
    $user = legacyIdentityExample();
    expect(UpgradeLegacyLocalIomdms::identityPlan([$user], [$user]))->toBe([
        'users' => [$user['user_id'] => ['account_status' => 'active', 'password_set_at' => null]], 'staff' => [], 'drivers' => [],
    ]);
});

test('legacy identity plan rejects absent ambiguous or conflicting identities', function (array $changes) {
    $user = legacyIdentityExample();
    UpgradeLegacyLocalIomdms::identityPlan([$user], [array_replace($user, $changes)]);
})->with([
    [['user_id' => 'b57deaa1-55d6-4121-8c97-4148b6a15ab3']],
    [['email' => 'different@example.com']],
    [['role' => 'supervisor']],
    [['password_hash' => 'synthetic-other-hash']],
    [['account_status' => 'deactivated']],
])->throws(RuntimeException::class);

test('legacy identity plan requires every local account to have a source mapping', function () {
    UpgradeLegacyLocalIomdms::identityPlan([legacyIdentityExample()], []);
})->throws(RuntimeException::class);

test('duplicate source identities cannot authorize a legacy upgrade', function () {
    $user = legacyIdentityExample();
    UpgradeLegacyLocalIomdms::identityPlan([$user], [$user, $user]);
})->throws(RuntimeException::class);

test('a plain connection cannot authorize the protected migration', function () {
    expect(UpgradeLegacyLocalIomdms::authorized(Mockery::mock(Connection::class)))->toBeFalse();
});
