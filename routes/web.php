<?php

use App\Http\Controllers\Admin\AccountController;
use App\Http\Controllers\Admin\AccountLifecycleController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\SessionStatusController;
use App\UserRole;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');
Route::get('session-status', SessionStatusController::class)->name('session.status');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');

    Route::inertia('admin/dashboard', 'admin/dashboard')->middleware('role:'.UserRole::Admin->value)->name('admin.dashboard');
    Route::middleware('role:'.UserRole::Admin->value)->prefix('admin')->name('admin.')->group(function () {
        Route::get('user-accounts', [AccountController::class, 'index'])->name('accounts');
        Route::post('user-accounts', [AccountController::class, 'store'])->name('accounts.store');
        Route::put('user-accounts/{account}', [AccountController::class, 'update'])->name('accounts.update');
        Route::post('user-accounts/{account}/setup-link', [AccountController::class, 'resendSetup'])->name('accounts.setup-link');
        Route::get('user-accounts/{account}/responsibilities', [AccountLifecycleController::class, 'show'])->name('accounts.responsibilities');
        Route::put('user-accounts/{account}/status', [AccountLifecycleController::class, 'update'])->name('accounts.status');
        Route::inertia('roles-access', 'admin/roles-access')->name('roles');
        Route::inertia('system-settings', 'admin/system-settings')->name('settings');
        Route::inertia('audit-history', 'admin/audit-history')->name('audit');
        Route::inertia('notifications', 'admin/notifications')->name('notifications');
    });

    Route::inertia('manager/dashboard', 'manager/dashboard')->middleware('role:'.UserRole::Manager->value)->name('manager.dashboard');
    Route::inertia('supervisor/dashboard', 'supervisor/dashboard')->middleware('role:'.UserRole::Supervisor->value)->name('supervisor.dashboard');
    Route::inertia('driver/dashboard', 'driver/dashboard')->middleware('role:'.UserRole::Driver->value)->name('driver.dashboard');
    Route::inertia('worker/dashboard', 'worker/dashboard')->middleware('role:'.UserRole::Worker->value)->name('worker.dashboard');
});

require __DIR__.'/settings.php';
