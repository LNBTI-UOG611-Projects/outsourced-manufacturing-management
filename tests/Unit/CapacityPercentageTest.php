<?php

use App\Http\Controllers\WeeklyCapacityRequestController;
use App\Manufacturing\CapacityPercentage;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class);
test('percentage capacity uses exact hundredths and floors each qualification independently', function (int $normal, string $percent, int $expected) {
    expect(CapacityPercentage::effective($normal, $percent))->toBe($expected);
})->with([[30, '85.71', 25], [25, '85.71', 21], [30, '70', 21], [25, '70', 17], [30, '0', 0], [30, '100', 30], [25, '99.99', 24], [1, '0.01', 0], [10000, '0.01', 1], [25, '50', 12]]);
test('invalid percentages cannot enter capacity calculations', function (string $percent) {
    expect(fn () => CapacityPercentage::basisPoints($percent))->toThrow(InvalidArgumentException::class);
})->with(['-1', '100.01', '101', '0.001', '85.711', 'bad', '1e2', '']);
test('only Workers can submit capacity requests before database access', function (?string $role) {
    $request = Request::create('/', 'POST');
    $request->setUserResolver(fn () => $role === null ? null : new User(['role' => $role]));
    try {
        app(WeeklyCapacityRequestController::class)->store($request);
        $this->fail('Expected denial');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(403);
    }
})->with([null, 'admin', 'manager', 'supervisor', 'delivery_staff']);
test('only Supervisors can review capacity requests', function (?string $role) {
    $request = Request::create('/', 'POST');
    $request->setUserResolver(fn () => $role === null ? null : new User(['role' => $role]));
    try {
        app(WeeklyCapacityRequestController::class)->decide($request, 'synthetic', 'approved');
        $this->fail('Expected denial');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(403);
    }
})->with([null, 'admin', 'manager', 'outside_worker', 'delivery_staff']);
