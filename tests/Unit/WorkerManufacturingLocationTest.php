<?php

use App\Actions\StaffOnboarding;
use App\Http\Controllers\StaffOnboardingController;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class);

function locationTestWorker(): User
{
    return (new User)->forceFill([
        'user_id' => '00000000-0000-4000-8000-000000000081',
        'role' => 'outside_worker', 'account_status' => 'active',
        'email_verified_at' => now(), 'password_set_at' => now(),
        'profile_pic' => null,
    ]);
}

test('Worker readiness used by login requires valid coordinates even for completed onboarding', function (?string $status, bool $hasLocation) {
    $user = locationTestWorker();
    $query = Mockery::mock(Builder::class);
    DB::shouldReceive('table')->once()->with('iomdms.company_staff as staff')->andReturn($query);
    $query->shouldReceive('join')->andReturnSelf();
    $query->shouldReceive('where')->once()->with('staff.user_id', $user->getKey())->andReturnSelf();
    $query->shouldReceive('whereRaw')->andReturnSelf();
    $query->shouldReceive('whereBetween')->once()->with('profile.latitude', [-90, 90])->andReturnSelf();
    $query->shouldReceive('whereBetween')->once()->with('profile.longitude', [-180, 180])->andReturnSelf();
    $query->shouldReceive('exists')->once()->andReturn($hasLocation);

    expect(StaffOnboarding::ready($user, $status))->toBe($hasLocation);
})->with([null, 'completed'])->with([false, true]);

test('directory completion predicates always enforce Worker GPS for both photo policies', function (bool $photos) {
    config(['onboarding.profile_photo_required' => $photos]);
    $sql = StaffOnboarding::completedStatusSql('staff', 'account', true);
    expect($sql)->toContain("account.role <> 'outside_worker'", 'location_profile.user_id = account.user_id',
        'location_profile.latitude BETWEEN -90 AND 90', 'location_profile.longitude BETWEEN -180 AND 180',
        'staff.onboarding_completed_at IS NOT NULL');
})->with([false, true]);

test('location endpoint rejects non-Worker and anonymous requests before database access', function (?string $role) {
    DB::shouldReceive('transaction')->never();
    $request = Request::create('/complete-account/location', 'POST', ['latitude' => 7.15, 'longitude' => 80.06]);
    $request->setUserResolver(fn () => $role === null ? null : locationTestWorker()->forceFill(['role' => $role]));
    try {
        (new StaffOnboardingController)->location($request);
        $this->fail('Expected HTTP 403.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(403);
    }
})->with([null, 'admin', 'manager', 'supervisor', 'delivery_staff']);

test('location endpoint validates both coordinates and rejects another user identifier', function (array $data) {
    DB::shouldReceive('transaction')->never();
    $request = Request::create('/complete-account/location', 'POST', $data);
    $request->setUserResolver(fn () => locationTestWorker());
    expect(fn () => (new StaffOnboardingController)->location($request))->toThrow(ValidationException::class);
})->with([
    'missing both' => [[]],
    'missing longitude' => [['latitude' => 7.15]],
    'null latitude' => [['latitude' => null, 'longitude' => 80.06]],
    'latitude too high' => [['latitude' => 90.001, 'longitude' => 80.06]],
    'latitude too low' => [['latitude' => -90.001, 'longitude' => 80.06]],
    'longitude too high' => [['latitude' => 7.15, 'longitude' => 180.001]],
    'longitude too low' => [['latitude' => 7.15, 'longitude' => -180.001]],
    'non numeric' => [['latitude' => 'unknown', 'longitude' => 80.06]],
    'another user' => [['latitude' => 7.15, 'longitude' => 80.06, 'user_id' => '00000000-0000-4000-8000-000000000082']],
]);
