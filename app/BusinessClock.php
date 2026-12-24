<?php

namespace App;

use Carbon\CarbonImmutable;
use Dotenv\Dotenv;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

final class BusinessClock
{
    /** @return array{requested: bool, enabled: bool, datetime: ?string, error: ?string} */
    public function state(): array
    {
        $enabled = config('business_clock.enabled', false);
        $datetime = config('business_clock.datetime');
        $file = base_path('.env.business-clock.local');
        if (is_file($file) && app()->environment('local') && config('business_clock.read_private_file', true)) {
            try {
                $content = file_get_contents($file);
                if ($content === false) {
                    throw new \RuntimeException('Private clock file cannot be read.');
                }
                $values = Dotenv::parse($content);
                $enabled = $values['IOMDMS_TEST_CLOCK_ENABLED'] ?? $enabled;
                $datetime = $values['IOMDMS_TEST_DATETIME'] ?? $datetime;
            } catch (Throwable) {
                return ['requested' => true, 'enabled' => false, 'datetime' => null, 'error' => 'Invalid private business-clock configuration.'];
            }
        }
        $requested = filter_var($enabled, FILTER_VALIDATE_BOOLEAN);
        $permitted = (app()->environment('local') && config('app.debug') === true) || (app()->environment('testing') && config('business_clock.allow_in_tests') === true && config('app.debug') === true);
        if (! $requested) {
            return ['requested' => false, 'enabled' => false, 'datetime' => null, 'error' => null];
        }
        if (! $permitted) {
            return ['requested' => true, 'enabled' => false, 'datetime' => null, 'error' => 'Test clock requires local debug mode (or explicitly isolated test configuration).'];
        }
        try {
            if (! is_string($datetime) || ! preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/D', $datetime)) {
                throw new \RuntimeException('Invalid time');
            }
            $parsed = CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $datetime, 'Asia/Colombo');
            if ($parsed === null || $parsed->format('Y-m-d H:i:s') !== $datetime) {
                throw new \RuntimeException('Invalid time');
            }
        } catch (Throwable) {
            return ['requested' => true, 'enabled' => false, 'datetime' => null, 'error' => 'Set a valid IOMDMS_TEST_DATETIME in Asia/Colombo.'];
        }

        return ['requested' => true, 'enabled' => true, 'datetime' => $datetime, 'error' => null];
    }

    public function now(): CarbonImmutable
    {
        $s = $this->state();

        return $s['enabled'] ? CarbonImmutable::parse($s['datetime'], 'Asia/Colombo') : CarbonImmutable::now('Asia/Colombo');
    }

    public function today(): CarbonImmutable
    {
        return $this->now()->startOfDay();
    }

    public function localDatabaseAllowed(): bool
    {
        $db = DB::connection();

        return $db->getDriverName() === 'pgsql' && $db->getConfig('host') === '127.0.0.1' && (string) $db->getConfig('port') === '5432'
            && in_array($db->getDatabaseName(), app()->environment('testing') ? ['iomdms_test'] : ['iomdms_avishka_journey_demo'], true) && $db->scalar('select current_database()') === $db->getDatabaseName()
            && $db->scalar('select host(inet_server_addr())') === '127.0.0.1' && (int) $db->scalar('select inet_server_port()') === 5432;
    }

    public function writeBlockReason(): ?string
    {
        $s = $this->state();
        if (! $s['requested']) {
            return null;
        }
        if (! $s['enabled']) {
            return $s['error'];
        }

        return $this->localDatabaseAllowed() ? null : 'Simulated time is read-only here. Journey writes require an allowlisted local database; Neon is blocked.';
    }

    public function assertWritable(): void
    {
        if (($reason = $this->writeBlockReason()) !== null) {
            throw ValidationException::withMessages(['operation' => $reason]);
        }
    }

    /** @return array{simulated: bool, effective_at: string, timezone: string} */
    public function context(): array
    {
        return ['simulated' => $this->state()['enabled'], 'effective_at' => $this->now()->toIso8601String(), 'timezone' => 'Asia/Colombo'];
    }

    /** @return array<string, mixed> */
    public function metadata(): array
    {
        return $this->context() + ['error' => $this->state()['error'], 'write_block_reason' => $this->writeBlockReason()];
    }

    public function startDateMatches(string $assignment, string $date, string $startedAt): bool
    {
        if (CarbonImmutable::parse($startedAt)->setTimezone('Asia/Colombo')->toDateString() === $date) {
            return true;
        }
        if (! $this->state()['enabled'] || $this->writeBlockReason() !== null) {
            return false;
        }
        $audit = DB::table('iomdms.audit_logs')->where('entity_type', 'route_assignments')->where('entity_id', $assignment)->where('action', 'journey.started')->orderBy('timestamp')->first();
        if ($audit === null) {
            return false;
        }
        $facts = json_decode($audit->new_values, true);

        return ($facts['business_clock']['simulated'] ?? false) === true && CarbonImmutable::parse($facts['business_clock']['effective_at'])->setTimezone('Asia/Colombo')->toDateString() === $date
            && CarbonImmutable::parse($facts['started_at'])->equalTo(CarbonImmutable::parse($startedAt));
    }
}
