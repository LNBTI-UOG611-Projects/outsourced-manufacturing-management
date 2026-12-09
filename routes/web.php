<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Distribution\StockHandoverController;
use App\Http\Controllers\Manufacturing\ManufacturingProductionController;
use App\Http\Controllers\Manufacturing\NetTypeController;
use App\Http\Controllers\Manufacturing\WeeklyStockController;
use App\Http\Controllers\Manufacturing\WorkerWeeklyStockController;
use App\Http\Controllers\SessionStatusController;
use App\Http\Middleware\EnableManufacturingVerification;
use App\Http\Middleware\EnableStockHandover;
use App\Http\Middleware\EnableWeeklyStockAllocation;
use App\Http\Middleware\EnableWorkerManufacturingProgress;
use App\UserRole;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');
Route::get('session-status', SessionStatusController::class)->name('session.status');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');

    Route::inertia('admin/dashboard', 'admin/dashboard')->middleware('role:'.UserRole::Admin->value)->name('admin.dashboard');
    Route::middleware('role:'.UserRole::Admin->value)->prefix('admin')->name('admin.')->group(function () {
        Route::inertia('user-accounts', 'admin/user-accounts')->name('accounts');
        Route::inertia('roles-access', 'admin/roles-access')->name('roles');
        Route::inertia('system-settings', 'admin/system-settings')->name('settings');
        Route::inertia('audit-history', 'admin/audit-history')->name('audit');
        Route::inertia('notifications', 'admin/notifications')->name('notifications');
    });

    Route::middleware('role:'.UserRole::Manager->value)->prefix('manager')->name('manager.')->group(function () {
        Route::get('dashboard', [ManufacturingProductionController::class, 'dashboard'])->name('dashboard');
        Route::get('stock-dispatch', [StockHandoverController::class, 'index'])->name('stock-dispatch.index');
        Route::get('stock-history', [ManufacturingProductionController::class, 'history'])->name('stock-history.index');
        Route::get('production/items/{itemId}', [ManufacturingProductionController::class, 'show'])
            ->whereUuid('itemId')->name('production-items.show');
    });
    Route::middleware('role:'.UserRole::Manager->value)->prefix('manager/net-types')->name('manager.net-types.')->group(function () {
        Route::get('/', [NetTypeController::class, 'index'])->name('index');
        Route::post('/', [NetTypeController::class, 'store'])->name('store');
        Route::get('{netType}/rate-history', [NetTypeController::class, 'history'])->whereUuid('netType')->name('rate-history');
        Route::patch('{netType}', [NetTypeController::class, 'update'])->whereUuid('netType')->name('update');
        Route::patch('{netType}/status', [NetTypeController::class, 'updateStatus'])->whereUuid('netType')->name('status.update');
    });
    Route::middleware('role:'.UserRole::Supervisor->value)->prefix('supervisor')->name('supervisor.')->group(function () {
        Route::get('stock-dispatch', [StockHandoverController::class, 'index'])->name('stock-dispatch.index');
        Route::get('stock-history', [ManufacturingProductionController::class, 'history'])->name('stock-history.index');
        Route::post('stock-dispatch/{assignmentId}', [StockHandoverController::class, 'dispatch'])->whereUuid('assignmentId')
            ->middleware(EnableStockHandover::class)->name('stock-dispatch.store');
        Route::middleware(EnableStockHandover::class)->prefix('stock-dispatch/{assignmentId}')->name('stock-dispatch.')->group(function () {
            Route::post('receipt', [StockHandoverController::class, 'receipt'])->whereUuid('assignmentId')->name('receive');
            Route::post('continuation', [StockHandoverController::class, 'continuation'])->whereUuid('assignmentId')->name('resume');
            Route::post('collection-window', [StockHandoverController::class, 'collectionWindow'])->whereUuid('assignmentId')->name('authorize-collection');
        });
        Route::get('dashboard', [ManufacturingProductionController::class, 'dashboard'])->name('dashboard');
        Route::prefix('production/items/{itemId}')->name('production-items.')->group(function () {
            Route::get('/', [ManufacturingProductionController::class, 'show'])->whereUuid('itemId')->name('show');
            Route::middleware(EnableManufacturingVerification::class)->group(function () {
                Route::post('verify', [ManufacturingProductionController::class, 'verify'])->whereUuid('itemId')->name('verify');
                Route::post('discrepancies', [ManufacturingProductionController::class, 'report'])->whereUuid('itemId')->name('report');
                Route::patch('discrepancies/{discrepancyId}', [ManufacturingProductionController::class, 'resolve'])
                    ->whereUuid(['itemId', 'discrepancyId'])->name('resolve');
            });
        });
    });
    Route::middleware('role:'.UserRole::Supervisor->value)->prefix('supervisor/weekly-stock')->name('supervisor.weekly-stock.')->group(function () {
        Route::get('/', [WeeklyStockController::class, 'index'])->name('index');
        Route::post('/', [WeeklyStockController::class, 'store'])->name('store');
        Route::get('{stockId}/items', [WeeklyStockController::class, 'items'])->whereUuid('stockId')->name('items');
        Route::middleware(EnableWeeklyStockAllocation::class)
            ->prefix('{stockId}/allocate')->name('allocation.')->group(function () {
                Route::get('/', [WeeklyStockController::class, 'allocationOptions'])->whereUuid('stockId')->name('show');
                Route::post('/', [WeeklyStockController::class, 'allocate'])->whereUuid('stockId')->name('store');
                Route::post('alternatives', [WeeklyStockController::class, 'allocationAlternatives'])->whereUuid('stockId')->name('alternatives');
            });
        Route::patch('{stockId}', [WeeklyStockController::class, 'update'])->whereUuid('stockId')->name('update');
        Route::post('{stockId}/cancel', [WeeklyStockController::class, 'cancel'])->whereUuid('stockId')->name('cancel');
    });
    Route::inertia('driver/dashboard', 'driver/dashboard')->middleware('role:'.UserRole::Driver->value)->name('driver.dashboard');
    Route::middleware('role:'.UserRole::Driver->value)->prefix('driver/stock-route')->name('driver.stock-route.')->group(function () {
        Route::get('/', [StockHandoverController::class, 'index'])->name('index');
        Route::middleware(EnableStockHandover::class)->group(function () {
            Route::post('{assignmentId}/stops/{stopId}/{action}', [StockHandoverController::class, 'visit'])
                ->whereUuid(['assignmentId', 'stopId'])->whereIn('action', ['arrive', 'depart', 'skip'])->name('visit');
            Route::post('{assignmentId}/visits/{visitId}/delivery', [StockHandoverController::class, 'delivery'])
                ->whereUuid(['assignmentId', 'visitId'])->name('deliver');
            Route::post('{assignmentId}/visits/{visitId}/collection', [StockHandoverController::class, 'collection'])
                ->whereUuid(['assignmentId', 'visitId'])->name('collect');
        });
    });
    Route::inertia('worker/dashboard', 'worker/dashboard')->middleware('role:'.UserRole::Worker->value)->name('worker.dashboard');
    Route::middleware('role:'.UserRole::Worker->value)->prefix('worker/weekly-stock')->name('worker.weekly-stock.')->group(function () {
        Route::get('/', [WorkerWeeklyStockController::class, 'index'])->name('index');
        Route::patch('items/{itemId}/progress', [WorkerWeeklyStockController::class, 'update'])
            ->middleware(EnableWorkerManufacturingProgress::class)->whereUuid('itemId')->name('progress');
    });
});

require __DIR__.'/settings.php';
