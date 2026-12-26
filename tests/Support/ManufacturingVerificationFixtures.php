<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/WorkerManufacturingFixtures.php';

function verificationFixture(int $quantity = 1): array
{
    $fixture = workerManufacturingFixture($quantity);
    $item = $fixture['items'][0];
    DB::table('iomdms.stock_items')->where('item_id', $item)->update([
        'status' => 'completed', 'progress_percent' => 100, 'completed_at' => '2026-12-07T07:45:00+05:30',
    ]);
    $fixture['stock']->forceFill(['status' => $quantity === 1 ? 'completed' : 'in_progress'])->save();

    return $fixture + compact('item');
}

function verificationTransfer(array $fixture, string $depth = 'returned', array $collectionOverrides = [], array $returnOverrides = []): array
{
    $item = $fixture['item'];
    $transport = workerManufacturingDelivery($fixture, [$item => 'transferred']);
    if ($depth === 'delivery') {
        return $transport;
    }
    workerManufacturingDelivery($fixture, [$item => 'transferred'], [
        'protocol_version' => 1,
        'type' => 'worker_to_driver', 'from_user_id' => $fixture['worker']->user_id, 'to_user_id' => $transport['driver'],
        ...$collectionOverrides,
    ], $transport, '2026-12-07T08:00:00+05:30');
    if ($depth === 'collection') {
        return $transport;
    }
    workerManufacturingDelivery($fixture, [$item => 'transferred'], [
        'protocol_version' => 1,
        'type' => 'driver_to_company', 'route_stop_visit_id' => null, 'to_user_id' => $fixture['manager']->user_id,
        ...$returnOverrides,
    ], $transport, '2026-12-07T08:15:00+05:30');

    return $transport;
}

function verificationReportPayload(string $category = 'missing_item', string $description = 'The physical label did not match the shipment manifest.'): array
{
    return ['submission_id' => (string) Str::uuid(), 'category' => $category, 'description' => $description];
}
