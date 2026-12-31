<?php

namespace App\Manufacturing;

use App\Models\User;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

final class CapacityRequestTracking
{
    public static function requirePending(string $status): void
    {
        if ($status !== 'pending') {
            throw ValidationException::withMessages(['request' => 'This request is no longer Pending. Refresh the page.']);
        }
    }

    /** @return array{requested_at: string, reviewed_by: null, reviewed_at: null} */
    public static function submission(): array
    {
        return ['requested_at' => CarbonImmutable::now()->format('Y-m-d H:i:s.uP'), 'reviewed_by' => null, 'reviewed_at' => null];
    }

    /** @return array{reviewed_by: string, reviewed_at: string} */
    public static function review(User $supervisor): array
    {
        if ($supervisor->supportedRole() !== UserRole::Supervisor || ! is_string($supervisor->getKey()) || $supervisor->getKey() === '') {
            throw new AuthorizationException('Only an authenticated Supervisor may review capacity requests.');
        }

        return ['reviewed_by' => $supervisor->getKey(), 'reviewed_at' => CarbonImmutable::now()->format('Y-m-d H:i:s.uP')];
    }
}
