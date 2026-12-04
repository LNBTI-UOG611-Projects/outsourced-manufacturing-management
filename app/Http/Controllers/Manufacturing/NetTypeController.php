<?php

namespace App\Http\Controllers\Manufacturing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Manufacturing\SaveNetTypeRequest;
use App\Models\NetType;
use App\NetTypeStatus;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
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

    public function store(SaveNetTypeRequest $request): RedirectResponse
    {
        $this->saveWithUniqueName(function () use ($request): void {
            NetType::query()->create($request->validated());
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Net type created.']);

        return to_route('manager.net-types.index');
    }

    public function update(SaveNetTypeRequest $request, NetType $netType): RedirectResponse
    {
        $changes = $request->validated();

        $this->saveWithUniqueName(function () use ($netType, $changes): void {
            if (isset($changes['status'])) {
                $status = NetTypeStatus::from($changes['status']);
                $this->applyStatusChange($netType, $status, $changes, allowSame: true);
            } else {
                $netType->update($changes);
            }
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Net type updated.']);

        return to_route('manager.net-types.index');
    }

    public function updateStatus(Request $request, NetType $netType): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', Rule::enum(NetTypeStatus::class)],
        ]);
        $status = NetTypeStatus::from($validated['status']);

        $this->applyStatusChange($netType, $status);

        $message = match ($status) {
            NetTypeStatus::Active => 'Net type reactivated.',
            NetTypeStatus::Inactive => 'Net type deactivated.',
            NetTypeStatus::Discontinued => 'Net type discontinued.',
        };
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back(fallback: route('manager.net-types.index'));
    }

    /**
     * @param  Closure(): void  $write
     */
    private function saveWithUniqueName(Closure $write): void
    {
        try {
            DB::transaction($write);
        } catch (UniqueConstraintViolationException $exception) {
            if ($exception->index !== 'uq_net_types_name_ci') {
                throw $exception;
            }

            throw ValidationException::withMessages([
                'type_name' => 'A net type with this name already exists.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function applyStatusChange(NetType $netType, NetTypeStatus $status, array $changes = [], bool $allowSame = false): void
    {
        $allowedSources = $status->allowedSources();

        if ($allowSame) {
            $allowedSources[] = $status->value;
        }

        // Keep the lifecycle check and all submitted fields in the same write.
        $updated = NetType::query()
            ->whereKey($netType->net_type_id)
            ->whereIn('status', $allowedSources)
            ->update([...$changes, 'status' => $status->value]);

        if ($updated === 0) {
            throw ValidationException::withMessages([
                'status' => 'This status change is unavailable. Close this dialog and refresh the catalog to see the current status.',
            ]);
        }
    }
}
