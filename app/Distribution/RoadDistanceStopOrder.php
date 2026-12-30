<?php

namespace App\Distribution;

final class RoadDistanceStopOrder
{
    /**
     * @param  list<list<float>>  $matrix
     * @param  list<int>  $quantities  Includes zero for the warehouse.
     * @return list<list<int>>
     */
    public function balanced(array $matrix, int $routeCount, array $quantities): array
    {
        $count = count($matrix) - 1;
        if ($routeCount < 1 || $routeCount > $count || count($quantities) !== $count + 1) {
            throw new \InvalidArgumentException('Every configured route requires at least one Worker.');
        }
        $remaining = range(1, $count);
        $seeds = [];
        while (count($seeds) < $routeCount) {
            usort($remaining, function (int $a, int $b) use ($matrix, $seeds): int {
                $aCost = $seeds === [] ? $matrix[0][$a] : min(array_map(fn (int $seed): float => ($matrix[$seed][$a] + $matrix[$a][$seed]) / 2, $seeds));
                $bCost = $seeds === [] ? $matrix[0][$b] : min(array_map(fn (int $seed): float => ($matrix[$seed][$b] + $matrix[$b][$seed]) / 2, $seeds));

                return $bCost <=> $aCost ?: $a <=> $b;
            });
            $seed = array_shift($remaining);
            if ($seed === null) {
                throw new \LogicException('No Worker remains for this route.');
            }
            $seeds[] = $seed;
        }
        $routes = array_map(fn (int $seed): array => [$seed], $seeds);
        $targets = array_map(fn (int $index): int => intdiv($count, $routeCount) + ($index < $count % $routeCount ? 1 : 0), range(0, $routeCount - 1));
        usort($remaining, fn (int $a, int $b): int => $matrix[0][$b] <=> $matrix[0][$a] ?: $a <=> $b);
        foreach ($remaining as $worker) {
            $best = null;
            foreach ($routes as $index => $route) {
                if (count($route) >= $targets[$index]) {
                    continue;
                }
                $order = $this->insert($route, $worker, $matrix);
                $increment = $this->distance($order, $matrix) - $this->distance($route, $matrix);
                if ($best === null || $increment < $best['cost']) {
                    $best = ['route' => $index, 'order' => $order, 'cost' => $increment];
                }
            }
            if ($best === null) {
                throw new \LogicException('The balanced route capacities do not cover all Workers.');
            }
            $routes[$best['route']] = $best['order'];
        }
        $baseline = max(1.0, array_sum(array_map(fn (array $route): float => $this->distance($route, $matrix), $routes)));
        $score = $this->allocationScore($routes, $matrix, $quantities, $baseline);
        $budget = 6000;
        for ($pass = 0; $pass < 4 && $budget > 0; $pass++) {
            $bestRoutes = $routes;
            $bestScore = $score;
            foreach ($routes as $from => $source) {
                foreach ($source as $worker) {
                    foreach ($routes as $to => $destination) {
                        if ($from === $to) {
                            continue;
                        }
                        $reduced = array_values(array_diff($source, [$worker]));
                        $options = [null, ...$destination];
                        foreach ($options as $swap) {
                            if (--$budget < 0) {
                                break 4;
                            }
                            if ($swap === null && ($reduced === [] || count($destination) >= (int) ceil($count / $routeCount) + 1)) {
                                continue;
                            }
                            $candidate = $routes;
                            $candidate[$from] = $swap === null ? $reduced : $this->insert($reduced, $swap, $matrix);
                            $candidate[$to] = $this->insert(array_values(array_diff($destination, $swap === null ? [] : [$swap])), $worker, $matrix);
                            $value = $this->allocationScore($candidate, $matrix, $quantities, $baseline);
                            if ($value + 0.000001 < $bestScore) {
                                $bestScore = $value;
                                $bestRoutes = $candidate;
                            }
                        }
                    }
                }
            }
            if ($bestScore >= $score) {
                break;
            }
            $routes = $bestRoutes;
            $score = $bestScore;
        }
        foreach ($routes as $index => $route) {
            $indices = [0, ...$route];
            $submatrix = array_map(fn (int $from): array => array_map(fn (int $to): float => $matrix[$from][$to], $indices), $indices);
            $candidate = $routes;
            $candidate[$index] = array_map(fn (int $position): int => $indices[$position], $this->suggest($submatrix));
            $value = $this->allocationScore($candidate, $matrix, $quantities, $baseline);
            if ($value <= $score) {
                $routes = $candidate;
                $score = $value;
            }
        }

        return $routes;
    }

    /** @param list<list<int>> $routes
     * @param  list<list<float>>  $matrix
     * @param  list<int>  $quantities
     */
    public function allocationScore(array $routes, array $matrix, array $quantities, float $baseline): float
    {
        $distances = array_map(fn (array $route): float => $this->distance($route, $matrix), $routes);
        $counts = array_map(count(...), $routes);
        $loads = array_map(fn (array $route): int => array_sum(array_map(fn (int $worker): int => $quantities[$worker], $route)), $routes);

        return array_sum($distances) / max(1.0, $baseline) + 0.8 * $this->variation($distances)
            + 1.25 * $this->variation($counts) + 0.15 * $this->variation($loads);
    }

    /** @param list<int|float> $values */
    private function variation(array $values): float
    {
        $mean = array_sum($values) / count($values);

        return $mean > 0 ? array_sum(array_map(fn (int|float $value): float => (($value - $mean) / $mean) ** 2, $values)) / count($values) : 0.0;
    }

    /** @param list<int> $order
     * @param  list<list<float>>  $matrix
     * @return list<int>
     */
    private function insert(array $order, int $worker, array $matrix): array
    {
        $best = [];
        $cost = INF;
        for ($position = 0; $position <= count($order); $position++) {
            $candidate = $order;
            array_splice($candidate, $position, 0, [$worker]);
            $value = $this->distance($candidate, $matrix);
            if ($value < $cost) {
                $best = $candidate;
                $cost = $value;
            }
        }

        return $best;
    }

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
