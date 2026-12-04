<?php

namespace App;

enum UserRole: string
{
    case Admin = 'admin';
    case Manager = 'manager';
    case Supervisor = 'supervisor';
    case Driver = 'delivery_staff';
    case Worker = 'outside_worker';

    public function dashboardRoute(): string
    {
        return match ($this) {
            self::Admin => 'admin.dashboard',
            self::Manager => 'manager.dashboard',
            self::Supervisor => 'supervisor.dashboard',
            self::Driver => 'driver.dashboard',
            self::Worker => 'worker.dashboard',
        };
    }
}
