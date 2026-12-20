<?php

use App\Actions\StaffOnboarding;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

uses(TestCase::class);

function optionalPhotoAccount(string $role): User
{
    return (new User)->forceFill(['user_id' => '00000000-0000-4000-8000-000000000071', 'role' => $role, 'account_status' => 'active', 'email_verified_at' => now(), 'password_set_at' => now(), 'profile_pic' => null]);
}

test('photo-free staff verification uses the default temporary policy without reading photo storage', function (string $role) {
    expect(config('onboarding.profile_photo_required'))->toBeFalse();
    Storage::shouldReceive('exists')->never();
    if ($role === 'outside_worker') {
        $query = Mockery::mock(Builder::class);
        DB::shouldReceive('table')->once()->with('iomdms.outside_workers')->andReturn($query);
        $query->shouldReceive('where')->once()->with('user_id', '00000000-0000-4000-8000-000000000071')->andReturnSelf();
        $query->shouldReceive('whereBetween')->once()->with('latitude', [-90, 90])->andReturnSelf();
        $query->shouldReceive('whereBetween')->once()->with('longitude', [-180, 180])->andReturnSelf();
        $query->shouldReceive('exists')->once()->andReturn(true);
    } else {
        DB::shouldReceive('table')->never();
    }
    expect(StaffOnboarding::verified(optionalPhotoAccount($role)))->toBeTrue();
})->with(['manager', 'supervisor', 'outside_worker', 'delivery_staff']);

test('restoring the photo policy still denies a missing photo', function (string $role) {
    config(['onboarding.profile_photo_required' => true]);
    DB::shouldReceive('table')->never();
    expect(StaffOnboarding::verified(optionalPhotoAccount($role)))->toBeFalse();
})->with(['manager', 'supervisor', 'outside_worker', 'delivery_staff']);

test('optional photos never bypass email password or account activation gates', function (string $role, string $missing) {
    $user = optionalPhotoAccount($role);
    $user->forceFill([$missing => $missing === 'account_status' ? 'deactivated' : null]);
    DB::shouldReceive('table')->never();
    expect(StaffOnboarding::ready($user, 'completed'))->toBeFalse();
    if ($missing !== 'account_status') {
        expect(StaffOnboarding::verified($user))->toBeFalse();
    }
})->with(['manager', 'supervisor', 'outside_worker', 'delivery_staff'])->with(['email_verified_at', 'password_set_at', 'account_status']);

test('Workers without valid GPS remain unverified when photos are optional', function () {
    $query = Mockery::mock(Builder::class);
    DB::shouldReceive('table')->once()->with('iomdms.outside_workers')->andReturn($query);
    $query->shouldReceive('where')->once()->andReturnSelf();
    $query->shouldReceive('whereBetween')->once()->with('latitude', [-90, 90])->andReturnSelf();
    $query->shouldReceive('whereBetween')->once()->with('longitude', [-180, 180])->andReturnSelf();
    $query->shouldReceive('exists')->once()->andReturn(false);
    expect(StaffOnboarding::verified(optionalPhotoAccount('outside_worker')))->toBeFalse();
});

test('Admin verification and private photo path protections are unchanged', function () {
    expect(StaffOnboarding::verified(optionalPhotoAccount('admin')))->toBeFalse();
    $user = optionalPhotoAccount('manager')->forceFill(['profile_pic' => '../private.txt']);
    expect(StaffOnboarding::photoPath($user))->toBeNull();
});

test('completion predicates cannot accept external SQL aliases', function () {
    expect(fn () => StaffOnboarding::completedStatusSql('staff; DROP TABLE users'))->toThrow(InvalidArgumentException::class);
});
