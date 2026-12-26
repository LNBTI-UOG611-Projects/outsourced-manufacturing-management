<?php

namespace App\Distribution;

use App\BusinessClock;
use App\Models\Stock;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class DriverStopArrival
{
    public function simulationAllowed(): bool
    {
        if (! app()->environment(['local', 'testing']) || config('driver_journey.simulate_arrival') !== true) {
            return false;
        }

        return app(BusinessClock::class)->localDatabaseAllowed();
    }

    /** Operational GPS checks, not cryptographic or spoof-proof presence evidence.
     * @param  array{latitude: mixed, longitude: mixed, accuracy: mixed, captured_at: mixed}  $reading
     */
    public static function check(array $reading, float $latitude, float $longitude, CarbonImmutable $now, string $location = 'Worker manufacturing location'): float
    {
        $at = CarbonImmutable::parse($reading['captured_at']);
        $age = (float) $now->format('U.u') - (float) $at->format('U.u');
        if ($age < 0 || $age > config('driver_journey.maximum_reading_age_seconds') || $reading['accuracy'] > config('driver_journey.maximum_accuracy_m')) {
            throw ValidationException::withMessages(['location' => 'Use a fresh, accurate GPS reading (within 60 seconds and accuracy of 50 m or better).']);
        }
        $lat = deg2rad((float) $reading['latitude']);
        $targetLat = deg2rad($latitude);
        $a = sin(($targetLat - $lat) / 2) ** 2 + cos($lat) * cos($targetLat) * sin(deg2rad($longitude - (float) $reading['longitude']) / 2) ** 2;
        $distance = 6371000 * 2 * asin(sqrt(min(1, max(0, $a))));
        if ($distance > config('driver_journey.arrival_radius_m')) {
            throw ValidationException::withMessages(['location' => 'You must be within 100 m of this '.$location.' to confirm arrival.']);
        }

        return $distance;
    }

    /** @return array{id: string, status: string, saved: bool, stock: ?string, worker: string} */
    public function confirm(Request $request, string $assignmentId, string $stopId, bool $simulate = false): array
    {
        app(BusinessClock::class)->assertWritable();
        $data = $request->validate(['confirmed' => ['required', 'accepted'],
            'latitude' => [$simulate ? 'nullable' : 'required', 'numeric', 'between:-90,90'],
            'longitude' => [$simulate ? 'nullable' : 'required', 'numeric', 'between:-180,180'],
            'accuracy' => [$simulate ? 'nullable' : 'required', 'numeric', 'min:0'],
            'captured_at' => [$simulate ? 'nullable' : 'required', 'date']]);
        abort_if($simulate && ! $this->simulationAllowed(), 403);

        return DB::transaction(function () use ($request, $assignmentId, $stopId, $simulate, $data): array {
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
            $actor = app(ReceiverVerification::class)->actor($request, true);
            abort_unless($actor->supportedRole() === UserRole::Driver, 403);
            $execution = app(RouteExecution::class);
            $journey = $execution->lockedJourney($assignmentId, $actor->getKey(), CarbonImmutable::now());
            $stop = $journey['stops']->firstWhere('stop_id', $stopId);
            abort_unless($stop !== null && $execution->next($journey['stops'])?->stop_id === $stopId, 409);
            if ($journey['stops']->contains(fn ($prior) => $prior->stop_sequence < $stop->stop_sequence && $prior->status !== 'completed') && PreJourneyDispatch::hasInitialOffers($assignmentId)) {
                $execution->invalid('Complete every preceding stop before recording the next arrival.');
            }
            $worker = DB::table('iomdms.outside_workers')->where('user_id', $stop->outside_worker_id)->sharedLock()->firstOrFail();
            abort_unless($worker->zone_id === $stop->zone_id, 409);
            if (! $simulate) {
                if ($worker->latitude === null || $worker->longitude === null) {
                    throw ValidationException::withMessages(['location' => 'This Worker must set their manufacturing location before GPS arrival can be verified.']);
                }
                self::check($data, (float) $worker->latitude, (float) $worker->longitude, CarbonImmutable::now());
            }
            $result = app(StockHandover::class)->visit($actor->getKey(), $assignmentId, $stopId, 'arrive', null);
            if ($result['saved']) {
                DB::table('iomdms.audit_logs')->insert(['actor_user_id' => $actor->getKey(), 'entity_type' => 'route_stop_visit', 'entity_id' => $result['id'],
                    'action' => $simulate ? 'journey.arrival_simulated' : 'journey.arrival_gps_checked', 'timestamp' => CarbonImmutable::now()->format('Y-m-d H:i:s.uP'),
                    'new_values' => json_encode(['assignment' => $assignmentId, 'stop' => $stopId, 'mode' => $simulate ? 'local_simulation' : 'device_gps',
                        'gps_accuracy_m' => $simulate ? null : $data['accuracy'], 'captured_at' => $simulate ? null : $data['captured_at']], JSON_THROW_ON_ERROR)]);
            }
            $stock = DB::table('iomdms.stocks')->where('outside_worker_id', $stop->outside_worker_id)->whereDate('week_start_date', $journey['assignment']->schedule_date)
                ->whereIn('status', ['nets_assigned', 'in_progress', 'completed'])->value('stock_id');

            return $result + ['stock' => $stock, 'worker' => $stop->outside_worker_id];
        }, 3);
    }
}
