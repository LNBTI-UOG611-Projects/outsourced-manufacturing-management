<?php

namespace App\Distribution;

final class RoadDistanceStopOrder
{
    /** @param list<list<float>> $distances
     * @return list<int>
     */
    public function suggest(array $distances): array
    {
        $count = count($distances) - 1;
        if ($count < 2) {
            return $count === 1 ? [1] : [];
        }
        if ($count <= 12) {
            $cost = [];
            $parent = [];
            for ($last = 0; $last < $count; $last++) {
                $cost[1 << $last][$last] = $distances[0][$last + 1];
                $parent[1 << $last][$last] = -1;
            }
            $full = (1 << $count) - 1;
            for ($mask = 1; $mask <= $full; $mask++) {
                foreach ($cost[$mask] ?? [] as $last => $value) {
                    for ($next = 0; $next < $count; $next++) {
                        if (($mask & (1 << $next)) !== 0) {
                            continue;
                        }
                        $newMask = $mask | (1 << $next);
                        $newCost = $value + $distances[$last + 1][$next + 1];
                        if (! isset($cost[$newMask][$next]) || $newCost < $cost[$newMask][$next]) {
                            $cost[$newMask][$next] = $newCost;
                            $parent[$newMask][$next] = $last;
                        }
                    }
                }
            }
            $last = array_keys($cost[$full], min($cost[$full]), true)[0];
            $order = [];
            for ($mask = $full; $last !== -1;) {
                array_unshift($order, $last + 1);
                $previous = $parent[$mask][$last];
                $mask ^= 1 << $last;
                $last = $previous;
            }

            return $order;
        }
        $manual = range(1, $count);
        $best = $manual;
        $bestCost = $this->distance($best, $distances);
        $remaining = $manual;
        $greedy = [];
        $last = 0;
        while ($remaining !== []) {
            usort($remaining, fn (int $a, int $b): int => $distances[$last][$a] <=> $distances[$last][$b] ?: $a <=> $b);
            $last = array_shift($remaining);
            $greedy[] = $last;
        }
        if ($this->distance($greedy, $distances) < $bestCost) {
            $best = $greedy;
            $bestCost = $this->distance($best, $distances);
        }
        for ($pass = 0; $pass < 5; $pass++) {
            $improved = false;
            for ($from = 0; $from < $count; $from++) {
                for ($to = 0; $to < $count; $to++) {
                    $candidate = $best;
                    $stop = array_splice($candidate, $from, 1)[0];
                    array_splice($candidate, $to, 0, [$stop]);
                    $value = $this->distance($candidate, $distances);
                    if ($value + 0.01 < $bestCost) {
                        $best = $candidate;
                        $bestCost = $value;
                        $improved = true;
                    }
                }
            }
            if (! $improved) {
                break;
            }
        }

        return $best;
    }

    /** @param list<int> $order
     * @param  list<list<float>>  $distances
     */
    public function distance(array $order, array $distances): float
    {
        $total = 0.0;
        $last = 0;
        foreach ($order as $next) {
            $total += $distances[$last][$next];
            $last = $next;
        }

        return $total;
    }
}
