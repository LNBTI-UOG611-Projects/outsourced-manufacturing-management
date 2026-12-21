<?php

namespace App\Http\Controllers;

use App\Actions\StaffOnboarding;
use App\Http\Middleware\EnforceActiveAccountSession;
use App\Models\User;
use App\UserRole;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class StaffOnboardingController extends Controller
{
    public function show(Request $request): Response|RedirectResponse
    {
        $user = $this->staff($request);
        if (StaffOnboarding::ready($user, 'completed')) {
            return to_route('dashboard');
        }

        $worker = $user->supportedRole() === UserRole::Worker
            ? DB::table('iomdms.outside_workers as worker')->join('iomdms.zones as zone', 'zone.zone_id', '=', 'worker.zone_id')
                ->where('worker.user_id', $user->user_id)->first(['worker.address', 'worker.latitude', 'worker.longitude', 'zone.zone_name'])
            : null;

        return Inertia::render('auth/complete-account', [
            'verified' => $user->hasVerifiedEmail(),
            'passwordEstablished' => $user->password_set_at !== null,
            'hasPhoto' => StaffOnboarding::hasPhoto($user),
            'worker' => $worker,
            'isWorker' => $user->supportedRole() === UserRole::Worker,
        ]);
    }

    public function photo(Request $request): StreamedResponse
    {
        $path = StaffOnboarding::photoPath($this->staff($request, allowAdmin: true));
        abort_unless($path !== null && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function upload(Request $request): RedirectResponse
    {
        $user = $this->staff($request, allowAdmin: true);
        $request->validate([
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096', 'dimensions:max_width=4096,max_height=4096'],
            'user_id' => ['missing'],
        ], [
            'photo.max' => 'Choose a profile photo of 4 MB or smaller.',
            'photo.uploaded' => 'The image could not be uploaded. Try a smaller image (up to 4 MB).',
        ]);
        $file = $request->file('photo');
        abort_unless($file instanceof UploadedFile, 422);
        $disk = Storage::disk('local');
        $extension = $file->guessExtension();
        abort_unless(in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true), 422);
        $path = $disk->putFileAs('staff-photos/'.$user->user_id, $file, Str::uuid().'.'.($extension === 'jpeg' ? 'jpg' : $extension));
        if ($path === false) {
            throw ValidationException::withMessages(['photo' => 'The image could not be saved. Please try again.']);
        }

        try {
            $oldPath = DB::transaction(function () use ($request, $user, $path): ?string {
                $current = $this->lockedStaff($request, $user);
                $previous = StaffOnboarding::photoPath($current);
                $current->forceFill(['profile_pic' => $path])->saveOrFail();

                return $previous;
            });
        } catch (Throwable $exception) {
            $disk->delete($path);
            throw $exception;
        }
        if ($oldPath !== null) {
            $disk->delete($oldPath);
        }
        $user->refresh();

        return back();
    }

    public function location(Request $request): RedirectResponse
    {
        $user = $this->staff($request);
        abort_unless($user->supportedRole() === UserRole::Worker, 403);
        $data = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'user_id' => ['missing'],
        ]);

        DB::transaction(function () use ($request, $user, $data): void {
            DB::select('select pg_advisory_xact_lock(?)', [81219001]);
            $current = $this->lockedStaff($request, $user);
            abort_unless($current->supportedRole() === UserRole::Worker, 403);
            $profile = DB::table('iomdms.outside_workers')->where('user_id', $current->user_id);
            abort_unless($profile->exists(), 404);
            $profile->update($data);
            if (StaffOnboarding::ready($current)) {
                DB::table('iomdms.company_staff')->where('user_id', $current->user_id)
                    ->where('onboarding_status', 'pending')->update([
                        'onboarding_status' => 'completed',
                        'onboarding_completed_at' => now(),
                    ]);
            }
        });

        return back();
    }

    public function complete(Request $request): RedirectResponse
    {
        $user = $this->staff($request);
        DB::transaction(function () use ($request, $user): void {
            $current = $this->lockedStaff($request, $user);
            if (! StaffOnboarding::ready($current)) {
                throw ValidationException::withMessages(['completion' => 'Finish all required steps before continuing.']);
            }
            DB::table('iomdms.company_staff')->where('user_id', $current->user_id)
                ->where('onboarding_status', 'pending')->update([
                    'onboarding_status' => 'completed',
                    'onboarding_completed_at' => now(),
                ]);
        });

        return to_route('dashboard');
    }

    private function staff(Request $request, bool $allowAdmin = false): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->account_status === 'active'
            && $user->supportedRole() !== null && ($allowAdmin || $user->supportedRole() !== UserRole::Admin), 403);

        return $user;
    }

    private function lockedStaff(Request $request, User $user): User
    {
        $current = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
        abort_unless(EnforceActiveAccountSession::matchesSession($request, $current)
            && $current->hasVerifiedEmail() && $current->password_set_at !== null
            && $current->supportedRole() === $user->supportedRole(), 403);

        return $current;
    }
}
