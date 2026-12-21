<?php

namespace App\Distribution;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final class RouteNameSuggestion
{
    /** @param list<string> $existingNames */
    public function next(string $zone, string $date, array $existingNames, int $scheduledRoutes): string
    {
        $prefix = trim($zone).' – '.CarbonImmutable::parse($date)->format('d M Y').' – R';
        $highest = max(0, $scheduledRoutes);
        $used = [];
        foreach ($existingNames as $name) {
            $used[mb_strtolower(trim($name))] = true;
            if (preg_match('/\A'.preg_quote($prefix, '/').'([0-9]+)\z/iu', trim($name), $matches)) {
                if (strlen($matches[1]) > 9) {
                    throw ValidationException::withMessages(['route_name' => 'The existing route numbering needs review. Enter a unique custom name.']);
                }
                $highest = max($highest, (int) $matches[1]);
            }
        }
        do {
            $highest++;
            $candidate = $prefix.sprintf('%02d', $highest);
        } while (isset($used[mb_strtolower($candidate)]));
        if (mb_strlen($candidate) > 180) {
            throw ValidationException::withMessages(['route_name' => 'The suggested name is too long. Enter a shorter unique route name.']);
        }

        return $candidate;
    }

    /** @param list<string> $existingNames */
    public function resolve(string $name, bool $automatic, string $zone, string $date, array $existingNames, int $scheduledRoutes): string
    {
        if ($automatic) {
            return $this->next($zone, $date, $existingNames, $scheduledRoutes);
        }
        $name = trim($name);
        foreach ($existingNames as $existing) {
            if (mb_strtolower(trim($existing)) === mb_strtolower($name)) {
                throw ValidationException::withMessages(['route_name' => 'This route name is already used in your zone. Enter a different name.']);
            }
        }

        return $name;
    }
}
