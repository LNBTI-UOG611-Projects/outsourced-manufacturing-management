<?php

use App\Http\Controllers\Admin\AccountController;
use App\Http\Controllers\Admin\AccountLifecycleController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Distribution\CompanyReturnController;
use App\Http\Controllers\Distribution\StockHandoverController;
use App\Http\Controllers\Distribution\StockReceiptController;
use App\Http\Controllers\Distribution\WorkerCollectionController;
use App\Http\Controllers\DistributionSpikeController;
use App\Http\Controllers\DriverRouteWorkspaceController;
use App\Http\Controllers\JourneyAssignmentController;
use App\Http\Controllers\Manager\StaffAccountController;
use App\Http\Controllers\Manager\ZoneController;
use App\Http\Controllers\Manufacturing\ManufacturingProductionController;
use App\Http\Controllers\Manufacturing\NetTypeController;
use App\Http\Controllers\Manufacturing\WeeklyStockController;
use App\Http\Controllers\Manufacturing\WorkerMyNetsController;
use App\Http\Controllers\Manufacturing\WorkerNetDiscrepancyController;
use App\Http\Controllers\Manufacturing\WorkerStockCustodyController;
use App\Http\Controllers\Manufacturing\WorkerWeeklyStockController;
use App\Http\Controllers\RouteRegistryController;
use App\Http\Controllers\SessionStatusController;
use App\Http\Controllers\StaffOnboardingController;
use App\Http\Controllers\Supervisor\QualificationsCapacityController;
use App\Http\Controllers\Supervisor\RouteAssignmentController;
use App\Http\Controllers\Supervisor\StockAssignmentController;
use App\Http\Controllers\Supervisor\StockCustodyController;
use App\Http\Controllers\Supervisor\ZoneStaffController;
use App\Http\Controllers\VehicleRegistryController;
use App\Http\Controllers\WeeklyCapacityRequestController;
use App\Http\Middleware\AllowDistributionSpike;
use App\Http\Middleware\EnableManufacturingVerification;
use App\Http\Middleware\EnableStockHandover;
use App\Http\Middleware\EnableWeeklyStockAllocation;
use App\Http\Middleware\EnableWorkerManufacturingProgress;
use App\UserRole;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => to_route('login'))->name('home');
Route::get('session-status', SessionStatusController::class)->name('session.status');

Route::middleware(AllowDistributionSpike::class)->prefix('distribution-spike')->name('distribution-spike.')->group(function () {
    Route::get('/', [DistributionSpikeController::class, 'show'])->name('show');
    Route::get('manifest.webmanifest', [DistributionSpikeController::class, 'manifest'])->name('manifest');
    Route::get('worker.js', [DistributionSpikeController::class, 'worker'])->name('worker');
    Route::get('icon/{size}.png', [DistributionSpikeController::class, 'icon'])->whereIn('size', ['192', '512'])->name('icon');
    Route::post('sample', [DistributionSpikeController::class, 'sample'])->middleware('throttle:12,1')->name('sample');
    Route::middleware(['auth', 'verified', 'throttle:12,1'])->group(function () {
        Route::post('routes', [DistributionSpikeController::class, 'computeRoute'])->name('routes');
        Route::post('channel', [DistributionSpikeController::class, 'authorizeChannel'])->name('channel');
        Route::post('event', [DistributionSpikeController::class, 'publishLocation'])->name('event');
    });
});

Route::middleware('auth')->prefix('complete-account')->name('onboarding.')->group(function () {
    Route::get('/', [StaffOnboardingController::class, 'show'])->name('show');
    Route::get('photo', [StaffOnboardingController::class, 'photo'])->name('photo');
    Route::post('photo', [StaffOnboardingController::class, 'upload'])->middleware('throttle:10,1,onboarding-photo')->name('upload');
    Route::post('location', [StaffOnboardingController::class, 'location'])->middleware('throttle:20,1,onboarding-location')->name('location');
    Route::post('finish', [StaffOnboardingController::class, 'complete'])->middleware('throttle:10,1,onboarding-finish')->name('complete');
});

Route::middleware('auth')->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');

    Route::inertia('admin/dashboard', 'admin/dashboard')->middleware('role:'.UserRole::Admin->value)->name('admin.dashboard');
    Route::middleware('role:'.UserRole::Worker->value)->prefix('worker/weekly-capacity-requests')->name('worker.weekly-capacity-requests.')->group(function () {
        Route::get('/', [WeeklyCapacityRequestController::class, 'index'])->name('index');
        Route::post('/', [WeeklyCapacityRequestController::class, 'store'])->middleware('throttle:10,1')->name('store');
        Route::post('{capacityRequest}/cancel', [WeeklyCapacityRequestController::class, 'cancel'])->whereUuid('capacityRequest')->middleware('throttle:10,1')->name('cancel');
    });
    Route::middleware('role:'.UserRole::Supervisor->value)->prefix('supervisor/weekly-capacity-requests')->name('supervisor.weekly-capacity-requests.')->group(function () {
        Route::get('/', [WeeklyCapacityRequestController::class, 'index'])->name('index');
        Route::post('selected/{decision}', [WeeklyCapacityRequestController::class, 'decideSelected'])->whereIn('decision', ['approved', 'rejected'])->middleware('throttle:10,1')->name('decide-selected');
        Route::post('{capacityRequest}/{decision}', [WeeklyCapacityRequestController::class, 'decide'])->whereUuid('capacityRequest')->whereIn('decision', ['approved', 'rejected'])->name('decide');
    });
    Route::middleware('role:'.UserRole::Admin->value)->prefix('admin')->name('admin.')->group(function () {
        Route::get('user-accounts', [AccountController::class, 'index'])->name('accounts');
        Route::post('user-accounts', [AccountController::class, 'store'])->name('accounts.store');
        Route::put('user-accounts/{account}', [AccountController::class, 'update'])->name('accounts.update');
        Route::get('user-accounts/{account}/qualifications', [AccountController::class, 'qualifications'])->whereUuid('account')->name('accounts.qualifications');
        Route::get('user-accounts/{account}/photo', [AccountController::class, 'photo'])->name('accounts.photo');
        Route::post('user-accounts/{account}/setup-link', [AccountController::class, 'resendSetup'])->name('accounts.setup-link');
        Route::get('user-accounts/{account}/responsibilities', [AccountLifecycleController::class, 'show'])->name('accounts.responsibilities');
        Route::put('user-accounts/{account}/status', [AccountLifecycleController::class, 'update'])->name('accounts.status');
        Route::inertia('roles-access', 'admin/roles-access')->name('roles');
        Route::inertia('system-settings', 'admin/system-settings')->name('settings');
        Route::inertia('audit-history', 'admin/audit-history')->name('audit');
        Route::inertia('notifications', 'admin/notifications')->name('notifications');
    });

    Route::middleware('role:'.UserRole::Manager->value)->prefix('manager')->name('manager.')->group(function () {
        Route::get('zones', [ZoneController::class, 'index'])->name('zones.index');
        Route::post('zones', [ZoneController::class, 'store'])->name('zones.store');
        Route::get('zones/{zoneId}', [ZoneController::class, 'show'])->whereUuid('zoneId')->name('zones.show');
        Route::put('zones/{zoneId}', [ZoneController::class, 'update'])->whereUuid('zoneId')->name('zones.update');
        Route::post('zones/{zoneId}/assignments', [ZoneController::class, 'assign'])->whereUuid('zoneId')->name('zones.assign');
        Route::post('zones/{zoneId}/assignments/{assignmentId}/renew', [ZoneController::class, 'renew'])->whereUuid(['zoneId', 'assignmentId'])->name('zones.renew');
        Route::post('zones/{zoneId}/assignments/{assignmentId}/cancel', [ZoneController::class, 'cancel'])->whereUuid(['zoneId', 'assignmentId'])->name('zones.cancel');
        Route::get('staff-accounts', [StaffAccountController::class, 'index'])->name('staff-accounts.index');
        Route::get('staff-accounts/{account}/qualifications', [StaffAccountController::class, 'qualifications'])->whereUuid('account')->name('staff-accounts.qualifications');
        Route::get('staff-accounts/{account}/photo', [StaffAccountController::class, 'photo'])->whereUuid('account')->name('staff-accounts.photo');
        Route::get('staff-accounts/{account}/responsibilities', [StaffAccountController::class, 'responsibilities'])->whereUuid('account')->name('staff-accounts.responsibilities');
        Route::put('staff-accounts/{account}/status', [StaffAccountController::class, 'updateStatus'])->whereUuid('account')->name('staff-accounts.status');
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
        Route::get('stock-custody', [StockCustodyController::class, 'index'])->name('stock-custody.index');
        Route::get('stock-custody/{assignment}/{stock}', [StockCustodyController::class, 'details'])->whereUuid('assignment')->whereUuid('stock')->name('stock-custody.details');
        Route::post('stock-custody/{assignment}/{stock}/issue', [StockCustodyController::class, 'issue'])->whereUuid('assignment')->whereUuid('stock')->name('stock-custody.issue');
        Route::get('route-assignment', [RouteAssignmentController::class, 'index'])->name('route-assignment.index');
        Route::get('route-assignment/name-suggestion', [RouteAssignmentController::class, 'nameSuggestion'])->name('route-assignment.name-suggestion');
        Route::post('route-assignment', [RouteAssignmentController::class, 'store'])->name('route-assignment.store');
        Route::post('route-assignment/save-upcoming', [RouteAssignmentController::class, 'saveUpcoming'])->name('route-assignment.save-upcoming');
        Route::get('route-assignment/{assignment}/edit', [RouteAssignmentController::class, 'edit'])->whereUuid('assignment')->name('route-assignment.edit');
        Route::get('route-assignment/{assignment}/approval', [RouteAssignmentController::class, 'approval'])->whereUuid('assignment')->name('route-assignment.approval');
        Route::post('route-assignment/{assignment}/assign-nets', [RouteAssignmentController::class, 'assignNets'])->whereUuid('assignment')->name('route-assignment.assign-nets');
        Route::patch('route-assignment/{assignment}', [RouteAssignmentController::class, 'update'])->whereUuid('assignment')->name('route-assignment.update');
        Route::post('route-assignment/preview', [RouteAssignmentController::class, 'preview'])->middleware('throttle:30,1,route-preview')->name('route-assignment.preview');
        Route::post('route-assignment/optimize', [RouteAssignmentController::class, 'optimize'])->middleware('throttle:5,1,route-optimization')->name('route-assignment.optimize');
        Route::post('route-assignment/optimize-weekly', [RouteAssignmentController::class, 'optimizeWeekly'])->middleware('throttle:5,1,route-optimization')->name('route-assignment.optimize-weekly');
        Route::get('route-assignment/{assignment}', [RouteAssignmentController::class, 'show'])->whereUuid('assignment')->name('route-assignment.show');
        Route::post('route-assignment/{assignment}/approve', [RouteAssignmentController::class, 'approve'])->whereUuid('assignment')->name('route-assignment.approve');
        Route::post('route-assignment/{assignment}/cancel', [RouteAssignmentController::class, 'cancel'])->whereUuid('assignment')->name('route-assignment.cancel');
        Route::get('zone-staff', [ZoneStaffController::class, 'index'])->name('zone-staff.index');
        Route::get('stock-assignment', [StockAssignmentController::class, 'index'])->name('stock-assignment.index');
        Route::post('stock-assignment', [StockAssignmentController::class, 'store'])->name('stock-assignment.store');
        Route::post('stock-assignment/finalize-quantities', [StockAssignmentController::class, 'finalizeQuantities'])->name('stock-assignment.finalize-quantities');
        Route::patch('stock-assignment/{stockId}', [StockAssignmentController::class, 'update'])->whereUuid('stockId')->name('stock-assignment.update');
        Route::post('stock-assignment/{stockId}/cancel', [StockAssignmentController::class, 'cancel'])->whereUuid('stockId')->name('stock-assignment.cancel');
        Route::post('stock-assignment/{stockId}/assign', [StockAssignmentController::class, 'assign'])->whereUuid('stockId')->name('stock-assignment.assign');
        Route::get('stock-assignment/{stockId}/nets', [StockAssignmentController::class, 'nets'])->whereUuid('stockId')->name('stock-assignment.nets');
        Route::get('zone-staff/{account}', [ZoneStaffController::class, 'show'])->whereUuid('account')->name('zone-staff.show');
        Route::get('zone-staff/{account}/photo', [ZoneStaffController::class, 'photo'])->whereUuid('account')->name('zone-staff.photo');
        Route::redirect('qualifications-capacity', '/supervisor/zone-staff')->name('qualifications-capacity.index');
        Route::get('zone-staff/{worker}/qualifications', [QualificationsCapacityController::class, 'show'])->whereUuid('worker')->name('zone-staff.qualifications');
        Route::post('qualifications-capacity/{worker}/qualifications', [QualificationsCapacityController::class, 'store'])->whereUuid('worker')->name('qualifications-capacity.store');
        Route::patch('qualifications-capacity/{worker}/qualifications', [QualificationsCapacityController::class, 'update'])->whereUuid('worker')->name('qualifications-capacity.update');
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
    Route::middleware('role:'.UserRole::Driver->value)->prefix('driver/stock-route')->name('driver.stock-route.')->group(function () {
        Route::get('/', [StockHandoverController::class, 'index'])->name('index');
        Route::post('{assignmentId}/stops/{stopId}/{action}', [StockHandoverController::class, 'visit'])
            ->whereUuid(['assignmentId', 'stopId'])->whereIn('action', ['arrive', 'depart', 'skip'])->name('visit');
        Route::post('{assignmentId}/visits/{visitId}/delivery', [StockHandoverController::class, 'delivery'])
            ->whereUuid(['assignmentId', 'visitId'])->name('deliver');
        Route::post('{assignmentId}/visits/{visitId}/collection', [StockHandoverController::class, 'collection'])
            ->whereUuid(['assignmentId', 'visitId'])->middleware(EnableStockHandover::class)->name('collect');
    });
    Route::get('manager/vehicles', [VehicleRegistryController::class, 'index'])
        ->middleware('role:'.UserRole::Manager->value)->name('manager.vehicles.index');
    Route::middleware('role:'.UserRole::Supervisor->value)->prefix('supervisor/vehicles')->name('supervisor.vehicles.')->group(function () {
        Route::get('/', [VehicleRegistryController::class, 'index'])->name('index');
        Route::patch('{vehicle}/availability', [VehicleRegistryController::class, 'updateAvailability'])->whereUuid('vehicle')->name('availability.update');
    });
    Route::get('manager/routes', [RouteRegistryController::class, 'index'])
        ->middleware('role:'.UserRole::Manager->value)->name('manager.routes.index');
    Route::get('manager/routes/{route}/stops', [RouteRegistryController::class, 'stops'])
        ->middleware('role:'.UserRole::Manager->value)->whereUuid('route')->name('manager.routes.stops');
    Route::middleware('role:'.UserRole::Supervisor->value)->prefix('supervisor/routes')->name('supervisor.routes.')->group(function () {
        Route::get('/', [RouteRegistryController::class, 'index'])->name('index');
        Route::post('/', [RouteRegistryController::class, 'store'])->name('store');
        Route::patch('{route}', [RouteRegistryController::class, 'update'])->whereUuid('route')->name('update');
        Route::get('{route}/stops', [RouteRegistryController::class, 'stops'])->whereUuid('route')->name('stops');
        Route::put('{route}/stops', [RouteRegistryController::class, 'updateStops'])->whereUuid('route')->name('update-stops');
    });
    Route::get('manager/journeys', [JourneyAssignmentController::class, 'index'])
        ->middleware('role:'.UserRole::Manager->value)->name('manager.journeys.index');
    Route::middleware('role:'.UserRole::Supervisor->value)->prefix('supervisor/journeys')->name('supervisor.journeys.')->group(function () {
        Route::get('/', [JourneyAssignmentController::class, 'index'])->name('index');
        Route::get('options', [JourneyAssignmentController::class, 'options'])->name('options');
        Route::post('/', [JourneyAssignmentController::class, 'store'])->name('store');
        Route::patch('{assignment}', [JourneyAssignmentController::class, 'update'])->whereUuid('assignment')->name('update');
        Route::post('{assignment}/cancel', [JourneyAssignmentController::class, 'cancel'])->whereUuid('assignment')->name('cancel');
    });
    Route::middleware('role:'.UserRole::Driver->value)->prefix('driver')->name('driver.')->group(function () {
        Route::get('dashboard', [DriverRouteWorkspaceController::class, 'dashboard'])->name('dashboard');
        Route::get('routes', [DriverRouteWorkspaceController::class, 'index'])->name('routes.index');
        Route::get('routes/{assignment}/map', [DriverRouteWorkspaceController::class, 'map'])->whereUuid('assignment')->name('routes.map');
        Route::get('routes/{assignment}/directions', [DriverRouteWorkspaceController::class, 'directions'])->whereUuid('assignment')->middleware('throttle:30,1,driver-directions')->name('routes.directions');
        Route::post('routes/{assignment}/stops/{stop}/arrival', [DriverRouteWorkspaceController::class, 'arrival'])->whereUuid(['assignment', 'stop'])->name('routes.arrival');
        Route::post('routes/{assignment}/stops/{stop}/simulate-arrival', [DriverRouteWorkspaceController::class, 'simulateArrival'])->whereUuid(['assignment', 'stop'])->name('routes.simulate-arrival');
        Route::post('routes/{assignment}/stops/{stop}/complete', [DriverRouteWorkspaceController::class, 'completeStop'])->whereUuid(['assignment', 'stop'])->name('routes.complete-stop');
        Route::get('routes/{assignment}', [DriverRouteWorkspaceController::class, 'show'])->whereUuid('assignment')->name('routes.show');
        Route::post('routes/{assignment}/finish', [DriverRouteWorkspaceController::class, 'finish'])->whereUuid('assignment')->name('routes.finish');
        Route::post('routes/{assignment}/company-arrival', [CompanyReturnController::class, 'arrival'])->whereUuid('assignment')->name('routes.company-arrival');
        Route::post('routes/{assignment}/simulate-company-arrival', [CompanyReturnController::class, 'simulateArrival'])->whereUuid('assignment')->name('routes.simulate-company-arrival');
        Route::post('routes/{assignment}/company-return/{stock}', [CompanyReturnController::class, 'offer'])->whereUuid('assignment')->whereUuid('stock')->name('routes.company-return');
        Route::post('routes/{assignment}/start', [DriverRouteWorkspaceController::class, 'start'])->whereUuid('assignment')->name('routes.start');
    });
    Route::get('worker/dashboard', [WorkerMyNetsController::class, 'dashboard'])->middleware('role:'.UserRole::Worker->value)->name('worker.dashboard');
    Route::get('worker/my-nets', [WorkerMyNetsController::class, 'index'])->middleware('role:'.UserRole::Worker->value)->name('worker.my-nets');
    Route::middleware(['role:'.UserRole::Worker->value, EnableWorkerManufacturingProgress::class])->prefix('worker/my-nets')->name('worker.my-nets.')->group(function () {
        Route::patch('{itemId}/sections', [WorkerMyNetsController::class, 'save'])->whereUuid('itemId')->name('sections');
        Route::post('{itemId}/complete', [WorkerMyNetsController::class, 'complete'])->whereUuid('itemId')->name('complete');
    });
    Route::middleware('role:'.UserRole::Driver->value.','.UserRole::Worker->value.','.UserRole::Supervisor->value)->prefix('stock-receipts')->name('stock-receipts.')->group(function () {
        Route::get('/', [StockReceiptController::class, 'index'])->name('index');
        Route::get('{handover}', [StockReceiptController::class, 'show'])->whereUuid('handover')->name('show');
        Route::post('{handover}/confirm', [StockReceiptController::class, 'confirm'])->whereUuid('handover')->name('confirm');
    });
    Route::get('worker/stock-custody', [WorkerStockCustodyController::class, 'index'])->middleware('role:'.UserRole::Worker->value)->name('worker.stock-custody');
    Route::post('worker/stock-custody/{assignment}/{stock}/collection', [WorkerCollectionController::class, 'store'])
        ->whereUuid('assignment')->whereUuid('stock')->middleware('role:'.UserRole::Worker->value)->name('worker.stock-custody.collection');
    Route::post('worker/items/{itemId}/defects', [WorkerNetDiscrepancyController::class, 'store'])
        ->middleware(['role:'.UserRole::Worker->value, EnableWorkerManufacturingProgress::class])->whereUuid('itemId')->name('worker.net-defects.store');
    Route::middleware('role:'.UserRole::Worker->value)->prefix('worker/weekly-stock')->name('worker.weekly-stock.')->group(function () {
        Route::get('/', [WorkerWeeklyStockController::class, 'index'])->name('index');
        Route::patch('items/{itemId}/progress', [WorkerWeeklyStockController::class, 'update'])
            ->middleware(EnableWorkerManufacturingProgress::class)->whereUuid('itemId')->name('progress');
    });
});

require __DIR__.'/settings.php';
