<?php

namespace App\Distribution;

use App\UserRole;

enum TransferOperation: string
{
    case Dispatch = 'dispatch';
    case Deliver = 'delivery';
    case Collect = 'collection';
    case Receive = 'receipt';
    case Continue = 'continuation';

    public function direction(): string
    {
        return match ($this) {
            self::Dispatch, self::Continue => 'company_to_driver',
            self::Deliver => 'driver_to_worker',
            self::Collect => 'worker_to_driver',
            self::Receive => 'driver_to_company',
        };
    }

    public function role(): UserRole
    {
        return match ($this) {
            self::Dispatch, self::Continue, self::Receive => UserRole::Supervisor,
            self::Deliver, self::Collect => UserRole::Driver,
        };
    }

    public function workerVisit(): bool
    {
        return $this === self::Deliver || $this === self::Collect;
    }
}
