<?php

namespace App\Manufacturing;

use App\Models\NetType;
use App\Models\User;
use App\NetTypeStatus;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class NetTypeRates
{
    /** @param array<string, mixed> $changes */
    public function save(User $actor, ?string $id, array $changes, bool $allowSameStatus = true): NetType
    {
        abort_unless($actor->supportedRole() === UserRole::Manager, 403);
        try {
            return DB::transaction(function () use ($actor, $id, $changes, $allowSameStatus): NetType {
                if ($id === null || array_key_exists('unit_mfg_price', $changes)) {
                    $this->authorizeRateWrite($actor);
                }
                $net = $id === null ? new NetType : NetType::query()->lockForUpdate()->findOrFail($id);
                $previous = $id === null ? null : $net->unit_mfg_price;
                $rate = $previous;
                if (array_key_exists('unit_mfg_price', $changes)) {
                    $rate = PieceRate::normalize($changes['unit_mfg_price']);
                    if ($rate === null) {
                        throw ValidationException::withMessages(['unit_mfg_price' => 'Enter a valid price with up to two decimal places.']);
                    }
                    if ($id !== null && PieceRate::normalize($changes['expected_unit_mfg_price'] ?? null) !== $previous) {
                        throw ValidationException::withMessages([
                            'expected_unit_mfg_price' => 'The manufacturing rate has changed. Close this dialog, refresh the catalog and review the new rate.',
                        ]);
                    }
                    $net->unit_mfg_price = $rate;
                }
                if (isset($changes['type_name'])) {
                    $net->type_name = $changes['type_name'];
                }
                if ($id !== null && isset($changes['status'])) {
                    $status = NetTypeStatus::from($changes['status']);
                    if (! in_array($net->status->value, $status->allowedSources(), true) && ! ($allowSameStatus && $net->status === $status)) {
                        throw ValidationException::withMessages([
                            'status' => 'This status change is unavailable. Close this dialog and refresh the catalog to see the current status.',
                        ]);
                    }
                    $net->status = $status;
                }
                $net->save();
                if ($rate !== null && $rate !== $previous) {
                    $this->audit($actor, $net, $previous, $rate);
                }

                return $net;
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            if ($exception->index !== 'uq_net_types_name_ci') {
                throw $exception;
            }
            throw ValidationException::withMessages(['type_name' => 'A net type with this name already exists.']);
        }
    }

    private function authorizeRateWrite(User $actor): void
    {
        $query = User::query()->whereKey($actor->user_id)->where('role', UserRole::Manager->value)
            ->where('account_status', 'active')->whereNotNull('email_verified_at');
        abort_unless($query->sharedLock()->first(['user_id']) !== null, 403);
    }

    private function audit(User $actor, NetType $net, ?string $previous, string $rate): void
    {
        try {
            DB::table('iomdms.audit_logs')->insert([
                'entity_type' => 'net_type',
                'entity_id' => $net->net_type_id,
                'action' => $previous === null ? 'piece_rate_established' : 'piece_rate_revised',
                'actor_user_id' => $actor->user_id,
                'timestamp' => CarbonImmutable::now()->format('Y-m-d H:i:s.uP'),
                'old_values' => $previous === null ? null : json_encode(['unit_mfg_price' => $previous], JSON_THROW_ON_ERROR),
                'new_values' => json_encode(['unit_mfg_price' => $rate, 'type_name' => $net->type_name], JSON_THROW_ON_ERROR),
            ]);
        } catch (QueryException $exception) {
            report($exception);

            throw ValidationException::withMessages(['unit_mfg_price' => 'The rate could not be recorded. No catalog changes were saved.']);
        }
    }
}
