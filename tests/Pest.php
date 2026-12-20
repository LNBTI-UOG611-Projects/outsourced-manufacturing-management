<?php

use App\Actions\WriteStaffProfile;
use App\Models\User;
use App\UserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshIomdmsDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshIomdmsDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. You may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/** Synthetic fixture metadata only; production cancellation must use ManageZones. */
function assignmentTestCancellation(?string $manager = null, ?string $from = null): array
{
    return ['status' => 'cancelled', 'cancelled_by' => $manager ?? DB::raw('manager_id'),
        'cancelled_at' => $from === null ? DB::raw("effective_from::timestamp AT TIME ZONE 'Asia/Colombo'") : $from.'T00:00:00+05:30',
        'cancellation_reason' => 'Synthetic fixture cancellation.'];
}

function assignmentTestReactivation(): array
{
    return ['status' => 'active', 'cancelled_at' => null, 'cancelled_by' => null, 'cancellation_reason' => null];
}

/** Explicitly simulate pre-migration corruption for existing defensive authorization tests. */
function legacyAssignmentConflicts(): void
{
    if (! app()->environment('testing') || DB::scalar('SELECT current_database()') !== 'iomdms_test' || DB::transactionLevel() === 0) {
        throw new RuntimeException('Legacy conflict simulation requires the guarded test transaction.');
    }
    DB::statement('ALTER TABLE iomdms.supervisor_zone_assignments DROP CONSTRAINT IF EXISTS ex_supervisor_zone_assignments_supervisor, DROP CONSTRAINT IF EXISTS ex_supervisor_zone_assignments_zone');
}

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out of the box, you may have testing code specific to your
| project that you don't want to repeat in every file. You can expose helpers as global
| functions to reduce repetition.
|
*/

function giveStaffTestPhoto(User $user): void
{
    if (! config('filesystems.staff_test_fake')) {
        Storage::fake('local');
        config(['filesystems.staff_test_fake' => true]);
    }

    $path = 'staff-photos/'.$user->user_id.'/'.Str::uuid().'.png';
    Storage::disk('local')->put($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR6kAAAAASUVORK5CYII='));
    $user->forceFill(['profile_pic' => $path])->saveOrFail();
}

/** @param array<string, mixed> $attributes */
function completedStaffTestUser(string $role, array $attributes = []): User
{
    $user = User::factory()->create(['role' => $role, ...$attributes]);
    $kind = UserRole::from($role);
    if ($kind === UserRole::Admin) {
        return $user;
    }

    giveStaffTestPhoto($user);
    DB::table('iomdms.company_staff')->insert([
        'user_id' => $user->user_id,
        'employee_code' => (string) Str::uuid(),
        'onboarding_status' => 'completed',
        'onboarding_completed_at' => now(),
    ]);
    $profile = ['user_id' => $user->user_id];
    if ($kind === UserRole::Driver || $kind === UserRole::Worker) {
        $profile['zone_id'] = DB::table('iomdms.zones')
            ->insertGetId(['zone_name' => 'Test zone '.Str::uuid(), 'delivery_day' => 1], 'zone_id');
    }
    if ($kind === UserRole::Worker) {
        $profile += ['address' => 'Test address', 'latitude' => 7, 'longitude' => 80];
    }
    DB::table('iomdms.'.WriteStaffProfile::table($kind))->insert($profile);
    if ($kind === UserRole::Driver) {
        DB::table('iomdms.vehicles')->insert([
            'owner_delivery_staff_id' => $user->user_id,
            'number' => (string) Str::uuid(),
            'status' => 'available',
        ]);
    }

    return $user;
}
