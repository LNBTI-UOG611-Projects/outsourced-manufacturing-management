<?php

namespace App\Http\Middleware;

use App\Actions\StaffOnboarding;
use App\BusinessClock;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'businessClock' => fn () => in_array($user?->getAttributes()['role'] ?? null, ['supervisor', 'delivery_staff', 'outside_worker'], true) ? app(BusinessClock::class)->metadata() : null,
            'auth' => [
                'profile_photo_required' => StaffOnboarding::photoRequired(),
                'user' => $user instanceof User && $user->supportedRole() !== null ? [
                    ...$user->toArray(),
                    'account_verification_required' => ! StaffOnboarding::verified($user),
                    'profile_pic' => StaffOnboarding::photoPath($user) === null
                        ? null
                        : route('onboarding.photo'),
                ] : null,
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }
}
