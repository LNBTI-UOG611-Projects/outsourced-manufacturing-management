<?php

namespace App\Http\Controllers\Manufacturing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Manufacturing\SaveNetTypeRequest;
use App\Manufacturing\NetTypeRates;
use App\Models\NetType;
use App\Models\User;
use App\NetTypeStatus;
use App\UserRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class NetTypeController extends Controller
{
    public function index(Request $request): Response
    {
        $search = $request->query('search');
        $search = is_string($search) ? mb_substr(trim(str_replace("\0", '', $search)), 0, 150) : '';
        $filter = $request->query('status');
        $status = is_string($filter) ? NetTypeStatus::tryFrom($filter) : null;
        $netTypes = NetType::query();

        if ($search !== '') {
            $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $netTypes->whereRaw("type_name ILIKE ? ESCAPE '!'", [$pattern]);
        }

        if ($status !== null) {
            $netTypes->where('status', $status->value);
        }

        return Inertia::render('manager/net-types/index', [
            'search' => $search,
            'status' => $status?->value,
            'netTypes' => $netTypes
                ->orderByRaw('lower(type_name)')
                ->orderBy('net_type_id')
                ->simplePaginate(20)
                ->appends(array_filter(['search' => $search, 'status' => $status?->value], fn (?string $value): bool => $value !== null && $value !== '')),
        ]);
    }

    public function history(Request $request, NetType $netType): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless(
            $actor->supportedRole() === UserRole::Manager && $actor->account_status === 'active' && $actor->hasVerifiedEmail(),
            403,
        );
        $request->validate(['page' => ['sometimes', 'integer', 'between:1,1000000']]);
        $history = DB::table('iomdms.audit_logs as audit')
            ->leftJoin('iomdms.system_users as actor', 'actor.user_id', '=', 'audit.actor_user_id')
            ->where('audit.entity_type', 'net_type')->where('audit.entity_id', $netType->net_type_id)
            ->whereIn('audit.action', ['piece_rate_established', 'piece_rate_revised'])
            ->select('audit.action', 'audit.timestamp', 'actor.name as manager')
            ->selectRaw("audit.old_values->>'unit_mfg_price' as previous, audit.new_values->>'unit_mfg_price' as rate")
            ->orderByDesc('audit.timestamp')->orderByDesc('audit.audit_id')->simplePaginate(20);

        return response()->json($history);
    }

    public function store(SaveNetTypeRequest $request, NetTypeRates $rates): RedirectResponse
    {
        $rates->save($this->actor($request), null, $request->validated());
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Net type created.']);

        return to_route('manager.net-types.index');
    }

    public function update(SaveNetTypeRequest $request, NetType $netType, NetTypeRates $rates): RedirectResponse
    {
        $rates->save($this->actor($request), $netType->net_type_id, $request->validated());
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Net type updated.']);

        return to_route('manager.net-types.index');
    }

    public function updateStatus(Request $request, NetType $netType, NetTypeRates $rates): RedirectResponse
    {
        $validated = $request->validate(['status' => ['required', 'string', Rule::enum(NetTypeStatus::class)]]);
        $rates->save($this->actor($request), $netType->net_type_id, $validated, allowSameStatus: false);

        $message = match (NetTypeStatus::from($validated['status'])) {
            NetTypeStatus::Active => 'Net type reactivated.',
            NetTypeStatus::Inactive => 'Net type deactivated.',
            NetTypeStatus::Discontinued => 'Net type discontinued.',
        };
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back(fallback: route('manager.net-types.index'));
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
