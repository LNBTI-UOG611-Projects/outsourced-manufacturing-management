<?php

namespace App\Http\Controllers\Manufacturing;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnableManufacturingVerification;
use App\Manufacturing\ManufacturingDiscrepancyCategory;
use App\Manufacturing\ManufacturingVerification;
use App\Manufacturing\ProductionMonitoring;
use App\Manufacturing\StockHistory;
use App\Models\Stock;
use App\Models\User;
use App\StockItemStatus;
use App\UserRole;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class ManufacturingProductionController extends Controller
{
    public function __construct(
        private readonly ProductionMonitoring $monitoring,
        private readonly ManufacturingVerification $verification,
        private readonly StockHistory $history,
    ) {}

    public function history(Request $request): Response
    {
        $user = $this->officeUser($request);
        $role = $user->supportedRole();
        $manager = $role === UserRole::Manager;
        $rules = [
            'net' => ['nullable', 'string', 'max:120'],
            'worker' => ['nullable', 'string', 'max:160'],
            'net_type' => ['nullable', 'string', 'max:150'],
            'driver' => ['nullable', 'string', 'max:160'],
            'zone' => [$manager ? 'nullable' : 'prohibited', 'uuid'],
            'stock' => ['nullable', 'uuid'],
            'assignment' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::enum(StockItemStatus::class)],
            'custody' => ['nullable', Rule::in(StockHistory::CUSTODY)],
            'discrepancy' => ['nullable', Rule::in(['open', 'resolved', 'none'])],
            'direction' => ['nullable', Rule::in(StockHistory::DIRECTIONS)],
            'outcome' => ['nullable', Rule::in(['transferred', 'not_transferred'])],
            'page' => ['nullable', 'integer', 'between:1,1000000'],
        ];
        foreach (['week', 'from', 'to'] as $key) {
            $rules[$key] = ['nullable', 'date_format:Y-m-d', 'after_or_equal:0001-01-08', 'before_or_equal:9999-12-17'];
        }
        $validator = Validator::make($request->query(), $rules);
        abort_if($validator->fails(), 404);
        $filters = array_filter($validator->validated(), fn (mixed $value) => $value !== null && $value !== '');
        abort_if(isset($filters['from'], $filters['to']) && $filters['from'] > $filters['to'], 404);
        abort_if(isset($filters['week']) && ! CarbonImmutable::parse($filters['week'], Stock::BUSINESS_TIMEZONE)->isMonday(), 404);

        $data = $this->monitoring->snapshot(function () use ($user, $role, $manager, $filters): array {
            $scope = $this->monitoring->scope($user->user_id, $role);
            abort_unless($scope['access'] && ($manager || $scope['zoneId'] !== null), 403);
            abort_unless($this->monitoring->hasDiscrepancySchema(), 503);

            return [
                'results' => $this->history->search($manager ? ($filters['zone'] ?? null) : $scope['zoneId'], $filters),
                'zones' => $manager ? DB::table('iomdms.zones')->orderBy('zone_name')->orderBy('zone_id')->get(['zone_id', 'zone_name']) : [],
            ];
        });

        return Inertia::render($manager ? 'manager/stock-history' : 'supervisor/stock-history', $data + ['filters' => (object) $filters]);
    }

    public function dashboard(Request $request): Response
    {
        $user = $this->officeUser($request);
        $role = $user->supportedRole();
        $manager = $role === UserRole::Manager;
        $validated = Validator::make($request->query(), [
            'week' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:0001-01-08', 'before_or_equal:9999-12-17'],
            'search' => ['nullable', 'string', 'max:120'],
            'worker' => ['nullable', 'string', 'max:160'],
            'net_type' => ['nullable', 'string', 'max:150'],
            'zone' => [$manager ? 'nullable' : 'prohibited', 'uuid'],
            'item_zone' => ['nullable', 'uuid', Rule::prohibitedIf(! $manager || $request->filled('zone'))],
            'status' => ['nullable', Rule::enum(StockItemStatus::class)],
            'custody' => ['nullable', Rule::in(ProductionMonitoring::CUSTODY_STATES)],
            'discrepancy' => ['nullable', Rule::in(['open', 'resolved', 'none'])],
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
            'worker_page' => ['sometimes', 'integer', 'between:1,1000000'],
            'zone_page' => ['sometimes', 'integer', 'between:1,1000000'],
        ]);
        abort_if($validated->fails(), 404);
        $filters = array_filter($validated->validated(), fn (mixed $value) => $value !== null && $value !== '');
        foreach (['zone', 'item_zone'] as $key) {
            if (isset($filters[$key])) {
                $filters[$key] = strtolower($filters[$key]);
            }
        }
        $current = CarbonImmutable::today(Stock::BUSINESS_TIMEZONE)->startOfWeek(CarbonInterface::MONDAY);
        $week = isset($filters['week']) ? CarbonImmutable::parse($filters['week'], Stock::BUSINESS_TIMEZONE) : $current;
        abort_unless($week->isMonday(), 404);
        $data = $this->monitoring->snapshot(function () use ($user, $role, $manager, $week, $filters): array {
            $scope = $this->monitoring->scope($user->user_id, $role);
            if (! $scope['access'] || (! $manager && $scope['zoneId'] === null)) {
                return ['accessState' => ! $scope['access'] ? 'restricted' : ($scope['conflict'] ? 'conflict' : 'unassigned')];
            }
            if (! $this->monitoring->hasDiscrepancySchema()) {
                return ['accessState' => 'unavailable'];
            }
            $zone = $manager ? ($filters['zone'] ?? null) : $scope['zoneId'];
            $zoneName = $zone === null ? null : DB::table('iomdms.zones')->where('zone_id', $zone)->value('zone_name');
            abort_if($zone !== null && $zoneName === null, 404);
            abort_if(isset($filters['item_zone']) && ! DB::table('iomdms.zones')->where('zone_id', $filters['item_zone'])->exists(), 404);

            return ['accessState' => 'authorized', 'zoneName' => $zoneName]
                + $this->monitoring->dashboard($week->toDateString(), $zone, $manager, $filters);
        });

        return Inertia::render($manager ? 'manager/dashboard' : 'supervisor/dashboard', $data + [
            'week' => $week->toDateString(), 'weekEnd' => $week->addDays(6)->toDateString(),
            'currentWeek' => $current->toDateString(), 'previousWeek' => $week->subWeek()->toDateString(),
            'nextWeek' => $week->addWeek()->toDateString(), 'filters' => $filters, 'pageSize' => ProductionMonitoring::PAGE_SIZE,
        ]);
    }

    public function show(Request $request, string $itemId): Response
    {
        $user = $this->officeUser($request);
        $role = $user->supportedRole();
        $manager = $role === UserRole::Manager;
        $page = Validator::make($request->query(), [
            'history_page' => ['nullable', 'integer', 'between:1,1000000'],
            'transfer_page' => ['nullable', 'integer', 'between:1,1000000'],
            'history_query' => ['nullable', 'string', 'max:2400', 'regex:/\A[A-Za-z0-9%+_.=&*~-]+\z/'],
        ]);
        abort_if($page->fails(), 404);
        $data = $this->monitoring->snapshot(function () use ($user, $role, $manager, $itemId): array {
            $scope = $this->monitoring->scope($user->user_id, $role);
            abort_unless($scope['access'] && ($manager || $scope['zoneId'] !== null), 403);
            abort_unless($this->monitoring->hasDiscrepancySchema(), 503, 'Production monitoring requires the discrepancy migration.');

            return $this->monitoring->detail($itemId, $scope['zoneId']);
        });

        return Inertia::render($manager ? 'manager/production-item' : 'supervisor/production-item', $data + [
            'canMutate' => ! $manager && EnableManufacturingVerification::enabled(),
            'historyQuery' => $page->validated()['history_query'] ?? null,
        ]);
    }

    public function verify(Request $request, string $itemId): RedirectResponse|JsonResponse
    {
        $this->payload($request, ['confirmed' => ['required', 'accepted']]);
        $changed = $this->verification->verify($this->officeUser($request)->user_id, $itemId);

        return $this->saved($request, $itemId, $changed, 'Net verified.');
    }

    public function report(Request $request, string $itemId): RedirectResponse|JsonResponse
    {
        $data = $this->payload($request, [
            'submission_id' => ['required', 'uuid'],
            'category' => ['required', Rule::in(ManufacturingDiscrepancyCategory::activeValues())],
            'description' => ['required', 'string', 'max:2000', 'regex:/[^\\s]/u'],
        ]);
        $changed = $this->verification->report($this->officeUser($request)->user_id, $itemId,
            strtolower($data['submission_id']), $data['category'], trim($data['description']));

        return $this->saved($request, $itemId, $changed, 'Discrepancy reported.');
    }

    public function resolve(Request $request, string $itemId, string $discrepancyId): RedirectResponse|JsonResponse
    {
        $data = $this->payload($request, ['resolution_note' => ['required', 'string', 'min:10', 'max:2000', 'regex:/[^\\s]/u'],
            'resolution_outcome' => ['sometimes', Rule::in(['resolved_without_change', 'usable', 'not_manufactured', 'cancelled', 'investigating'])]]);
        $changed = $this->verification->resolve($this->officeUser($request)->user_id, $itemId, $discrepancyId, trim($data['resolution_note']), $data['resolution_outcome'] ?? 'resolved_without_change');

        return $this->saved($request, $itemId, $changed, ($data['resolution_outcome'] ?? null) === 'investigating' ? 'Inspection recorded; discrepancy remains open.' : 'Discrepancy resolved.');
    }

    /**
     * @param  array<string, list<mixed>>  $rules
     * @return array<string, mixed>
     */
    private function payload(Request $request, array $rules): array
    {
        $body = $request->isJson() ? $request->json()->all() : $request->request->all();
        if (array_diff_key($body, $rules) !== []) {
            throw ValidationException::withMessages(['verification' => 'The request contains unexpected fields.']);
        }

        return Validator::make($body, $rules)->validate();
    }

    private function officeUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && in_array($user->supportedRole(), [UserRole::Manager, UserRole::Supervisor], true), 403);

        return $user;
    }

    private function saved(Request $request, string $itemId, bool $changed, string $message): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['saved' => $changed]);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => $changed ? $message : 'This action has already been saved.']);

        $query = $request->query('history_query');
        $context = is_string($query) && strlen($query) <= 2400 && preg_match('/\A[A-Za-z0-9%+_.=&*~-]+\z/', $query) ? ['history_query' => $query] : [];

        return to_route('supervisor.production-items.show', ['itemId' => $itemId] + $context);
    }
}
