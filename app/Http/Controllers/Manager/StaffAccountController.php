<?php

namespace App\Http\Controllers\Manager;

use App\Accounts\AccountDirectory;
use App\Accounts\AccountResponsibilities;
use App\Accounts\ChangeAccountStatus;
use App\Accounts\ManagerStaffAccess;
use App\Actions\StaffOnboarding;
use App\Http\Controllers\Controller;
use App\Manufacturing\WorkerQualifications;
use App\Models\User;
use App\Zones\AssignmentPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class StaffAccountController extends Controller
{
    public function __construct(private readonly ManagerStaffAccess $access) {}

    public function index(Request $request): Response
    {
        $this->access->actor($request);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:160'],
            'role' => ['nullable', Rule::in(ManagerStaffAccess::ROLES)],
            'status' => ['nullable', Rule::in(['active', 'deactivated'])],
            'zone_id' => ['nullable', 'uuid', Rule::exists(DB::getDefaultConnection().'.iomdms.zones', 'zone_id')],
        ]);
        $query = AccountDirectory::query()->whereIn('system_users.role', ManagerStaffAccess::ROLES)
            ->whereRaw(StaffOnboarding::completedStatusSql('staff', 'system_users'))->whereNotNull('system_users.email_verified_at')
            ->whereNotNull('system_users.password_set_at')->when(StaffOnboarding::photoRequired(), fn ($query) => $query->whereNotNull('system_users.profile_pic'));
        if (filled($filters['search'] ?? null)) {
            $search = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($filters['search'])).'%';
            $query->where(fn ($accounts) => $accounts->where('system_users.name', 'ilike', $search)->orWhere('system_users.email', 'ilike', $search));
        }
        if (filled($filters['role'] ?? null)) {
            $query->where('system_users.role', $filters['role']);
        }
        if (filled($filters['status'] ?? null)) {
            $query->where('system_users.account_status', $filters['status']);
        }
        if (filled($filters['zone_id'] ?? null)) {
            $query->where(fn ($zones) => $zones
                ->where(fn ($workers) => $workers->where('system_users.role', 'outside_worker')->where('worker_profile.zone_id', $filters['zone_id']))
                ->orWhere(fn ($drivers) => $drivers->where('system_users.role', 'delivery_staff')->where('driver_profile.zone_id', $filters['zone_id']))
                ->orWhere(fn ($supervisors) => $supervisors->where('system_users.role', 'supervisor')
                    ->whereExists(fn ($assignments) => $assignments->selectRaw('1')->from('iomdms.supervisor_zone_assignments as assignment')
                        ->whereColumn('assignment.supervisor_id', 'system_users.user_id')->where('assignment.zone_id', $filters['zone_id'])
                        ->whereIn('assignment.status', ['active', 'scheduled'])->where('assignment.effective_from', '<=', AssignmentPeriod::today())
                        ->where(fn ($dates) => $dates->whereNull('assignment.effective_to')->orWhere('assignment.effective_to', '>=', AssignmentPeriod::today())))));
        }
        // Storage existence is authoritative; filter before pagination so totals and pages cannot reveal excluded staff.
        $ids = $this->access->eligibleAccounts(clone $query)->modelKeys();
        $accounts = $query->whereIn('system_users.user_id', $ids)->orderBy('system_users.name')->orderBy('system_users.user_id')
            ->paginate(15)->withQueryString();
        $accounts->through(fn (User $user): array => [
            ...$user->toArray(),
            'profile_pic' => StaffOnboarding::hasPhoto($user) ? route('manager.staff-accounts.photo', $user->getKey(), absolute: false).'?v='.hash('sha256', (string) $user->profile_pic) : null,
            'has_profile_photo' => StaffOnboarding::hasPhoto($user),
            'setup_resend_available_at' => 0,
        ]);

        return Inertia::render('manager/staff-accounts', [
            'accounts' => $accounts,
            'filters' => [
                'search' => $filters['search'] ?? '',
                'role' => $filters['role'] ?? '',
                'status' => $filters['status'] ?? '',
                'zone_id' => $filters['zone_id'] ?? '',
            ],
            'roles' => array_map(static fn (string $role): array => ['value' => $role, 'label' => match ($role) {
                'outside_worker' => 'Outside Worker', 'delivery_staff' => 'Delivery Staff', default => 'Supervisor',
            }, 'employee_code_preview' => null], ManagerStaffAccess::ROLES),
            'zones' => DB::table('iomdms.zones')->orderBy('zone_name')->get(['zone_id', 'zone_name']),
            'notice' => $request->session()->get('account_notice'),
        ]);
    }

    public function qualifications(Request $request, User $account, WorkerQualifications $qualifications): JsonResponse
    {
        $this->access->actor($request);
        $this->access->target($account);

        return response()->json($qualifications->details($account))->header('Cache-Control', 'private, no-store');
    }

    public function photo(Request $request, User $account): StreamedResponse
    {
        $this->access->actor($request);
        $this->access->target($account);

        abort_unless(StaffOnboarding::hasPhoto($account), 404);

        return Storage::disk('local')->response(StaffOnboarding::photoPath($account), null, ['Cache-Control' => 'private, no-store']);
    }

    public function responsibilities(Request $request, User $account): JsonResponse
    {
        $this->access->actor($request);
        $this->access->target($account);

        return response()->json(['warnings' => app(AccountResponsibilities::class)->blockingWarnings($account)])->header('Cache-Control', 'private, no-store');
    }

    public function updateStatus(Request $request, User $account): RedirectResponse
    {
        $this->access->actor($request);
        $this->access->target($account);
        $request->validate(array_fill_keys(['role', 'name', 'email', 'password', 'password_hash', 'email_verified_at', 'password_set_at', 'profile_pic', 'onboarding_status', 'onboarding_completed_at', 'employee_code', 'contact_no', 'nic', 'description', 'zone_id', 'address', 'latitude', 'longitude', 'licence_no', 'vehicle_number'], ['missing']));

        return to_route('manager.staff-accounts.index')->with('account_notice', app(ChangeAccountStatus::class)->handle($request, $account));
    }
}
