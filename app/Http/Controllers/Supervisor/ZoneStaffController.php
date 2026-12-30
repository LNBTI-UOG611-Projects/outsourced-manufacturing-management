<?php

namespace App\Http\Controllers\Supervisor;

use App\Accounts\AccountDirectoryFilters;
use App\Accounts\SupervisorStaffAccess;
use App\Actions\StaffOnboarding;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ZoneStaffController extends Controller
{
    public function __construct(private readonly SupervisorStaffAccess $access) {}

    public function index(Request $request): Response
    {
        $actor = $this->access->actor($request);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:160'],
            'role' => ['nullable', Rule::in(SupervisorStaffAccess::ROLES)],
            'zone_id' => ['prohibited'],
            'status' => ['nullable', Rule::in(AccountDirectoryFilters::STATUSES)],
        ]);
        $query = $this->access->query($actor);
        if (filled($filters['search'] ?? null)) {
            $search = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($filters['search'])).'%';
            $query->where(fn ($accounts) => $accounts->where('system_users.name', 'ilike', $search)->orWhere('system_users.email', 'ilike', $search));
        }
        $query = $this->access->verifiedQuery($query);
        if (StaffOnboarding::photoRequired()) {
            $ids = (clone $query)->reorder()->select(['system_users.user_id', 'system_users.profile_pic'])
                ->cursor()->filter(fn (User $account): bool => StaffOnboarding::hasPhoto($account))
                ->map(static fn (User $account): string => $account->getKey())->all();
            $query->whereIn('system_users.user_id', $ids);
        }
        $directory = app(AccountDirectoryFilters::class)->apply($query, $filters, SupervisorStaffAccess::ROLES);
        $accounts = $directory['query']->orderBy('system_users.name')->orderBy('system_users.user_id')
            ->paginate(15)->withQueryString();
        $accounts->through(fn (User $account): array => $this->details($account));

        return Inertia::render('supervisor/zone-staff', [
            'accounts' => $accounts,
            'counts' => $directory['counts'],
            'filters' => ['search' => $filters['search'] ?? '', 'role' => $filters['role'] ?? '', 'status' => $filters['status'] ?? '', 'zone_id' => ''],
            'roles' => [
                ['value' => 'outside_worker', 'label' => 'Worker', 'employee_code_preview' => null],
                ['value' => 'delivery_staff', 'label' => 'Delivery Staff', 'employee_code_preview' => null],
            ],
            'zones' => [],
            'emptyMessage' => $this->access->currentAssignments($actor)->exists()
                ? 'No verified staff match these filters in your assigned zone.'
                : 'You do not currently have an assigned zone.',
        ]);
    }

    public function show(Request $request, User $account): JsonResponse
    {
        return response()->json($this->details($this->access->target($request, $account)))
            ->header('Cache-Control', 'private, no-store');
    }

    public function photo(Request $request, User $account): StreamedResponse
    {
        $target = $this->access->target($request, $account);

        abort_unless(StaffOnboarding::hasPhoto($target), 404);

        return Storage::disk('local')->response(StaffOnboarding::photoPath($target), null, ['Cache-Control' => 'private, no-store']);
    }

    /** @return array<string, mixed> */
    private function details(User $account): array
    {
        return [
            ...$account->toArray(),
            'profile_pic' => StaffOnboarding::hasPhoto($account) ? route('supervisor.zone-staff.photo', $account->getKey(), absolute: false).'?v='.hash('sha256', (string) $account->profile_pic) : null,
            'has_profile_photo' => StaffOnboarding::hasPhoto($account),
            'setup_resend_available_at' => 0,
        ];
    }
}
