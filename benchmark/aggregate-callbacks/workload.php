<?php
declare(strict_types=1);

function aggregateCallbacks(string $case, int $n): int
{
    $rows = [];
    $sets = [[3, -2, 5], [1, 6], [7], [0, 3, 0, 2], [4, 4, 4], [9, 8], [-1, 4, -3], [1, 2, 3, 4, 5]];
    $limit = 6;
    $bonus = 2;
    for ($i = 0; $i < 64; ++$i) {
        $scores = $i === 63 ? [20, 25, 30] : $sets[$i % 8];
        $row = [
            'id' => $i + 1, 'active' => $i % 3 !== 0, 'weight' => 1 + $i % 4,
            'scores' => $scores, 'meta' => ['scores' => $scores],
        ];
        if ($i % 3) {
            $row['extra'] = $i % 5 ? [$i % 7, $i % 4] : null;
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'mapSum') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => array_sum($r['scores']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapMin') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return min($r['scores']); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapMax') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => max($r['scores']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapProduct') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => array_product($r['scores']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => array_sum($r['meta']['scores']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapExtra') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return array_sum($r['extra'] ?? []); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapScale') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => array_product($r['extra'] ?? []), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRange') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => max($r['scores']) - min($r['scores']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapWeighted') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => array_sum($r['scores']) * $r['weight'], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapBonus') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r) use ($bonus): int { return array_sum($r['scores']) + $bonus; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCheck') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => array_sum($r['scores']) > 10, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapBound') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => min($limit, max($r['scores'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => [min($r['scores']), max($r['scores'])], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): array { return ['id' => $r['id'], 'sum' => array_sum($r['scores'])]; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapTotal') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => array_sum($r['scores']) + array_sum($r['extra'] ?? []), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapAbsolute') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => array_sum(array_map('abs', $r['scores'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'filterSum') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => array_sum($r['scores']) > 10);
            $sum += count($out);
        }
    } else if ($case === 'filterMin') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return min($r['scores']) >= 0; });
            $sum += count($out);
        }
    } else if ($case === 'filterMax') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => max($r['scores']) > $limit);
            $sum += count($out);
        }
    } else if ($case === 'filterProduct') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => array_product($r['scores']) !== 0);
            $sum += count($out);
        }
    } else if ($case === 'filterExtra') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => array_sum($r['extra'] ?? []) === 0);
            $sum += count($out);
        }
    } else if ($case === 'filterScale') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return array_product($r['extra'] ?? []) > 1; });
            $sum += count($out);
        }
    } else if ($case === 'filterNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => min($r['meta']['scores']) < 3);
            $sum += count($out);
        }
    } else if ($case === 'filterCount') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => array_sum($r['scores']) > count($r['scores']));
            $sum += count($out);
        }
    } else if ($case === 'filterEqual') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => max($r['scores']) === min($r['scores']));
            $sum += count($out);
        }
    } else if ($case === 'filterActive') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r) use ($limit): bool { return $r['active'] && array_sum($r['scores']) >= $limit; });
            $sum += count($out);
        }
    } else if ($case === 'filterBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => min($r['scores']) > 0 && max($r['scores']) < 8);
            $sum += count($out);
        }
    } else if ($case === 'filterAbsolute') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => array_sum(array_map('abs', $r['scores'])) > 12);
            $sum += count($out);
        }
    } else if ($case === 'anyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, fn(array $r, int $k): bool => array_sum($r['scores']) > 50 && $k > 0);
        }
    } else if ($case === 'anyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static function (array $r, int $k): bool { return max($r['scores']) > 100 || $k >= 64; });
        }
    } else if ($case === 'allLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, fn(array $r, int $k): bool => min($r['scores']) < 20 && $k < 64);
        }
    } else if ($case === 'allFull') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => array_product($r['scores']) < 100000 && $k < 64);
        }
    } else if ($case === 'findLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, fn(array $r, int $k): bool => max($r['scores']) >= 30 && $k >= 0)['id'] ?? 0);
        }
    } else if ($case === 'keyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static function (array $r, int $k): bool { return array_sum($r['extra'] ?? []) > 40 || $k > 64; }) ?? -1);
        }
    } else if ($case === 'reduceSum') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + array_sum($r['scores']), 0);
        }
    } else if ($case === 'reduceProduct') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + array_product($r['scores']), 0);
        }
    } else if ($case === 'reduceMin') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + min($r['scores']), 0);
        }
    } else if ($case === 'reduceMax') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r): int { return $sum + max($r['scores']); }, 0);
        }
    } else if ($case === 'reduceRange') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (max($r['scores']) - min($r['scores'])), 0);
        }
    } else if ($case === 'reduceMatch') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + (array_sum($r['scores']) > $limit ? $r['id'] : 0), 0);
        }
    } else {
        return -1;
    }
    return $sum + crc32(serialize($out));
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $cases = [
        'mapSum', 'mapMin', 'mapMax', 'mapProduct', 'mapNested', 'mapExtra', 'mapScale', 'mapRange',
        'mapWeighted', 'mapBonus', 'mapCheck', 'mapBound', 'mapPair', 'mapRecord', 'mapTotal', 'mapAbsolute',
        'filterSum', 'filterMin', 'filterMax', 'filterProduct', 'filterExtra', 'filterScale', 'filterNested', 'filterCount',
        'filterEqual', 'filterActive', 'filterBoth', 'filterAbsolute', 'anyLate', 'anyMiss', 'allLate', 'allFull',
        'findLate', 'keyMiss', 'reduceSum', 'reduceProduct', 'reduceMin', 'reduceMax', 'reduceRange', 'reduceMatch',
    ];
    foreach ($cases as $case) {
        aggregateCallbacks($case, 128);
        $start = hrtime(true);
        $checksum = aggregateCallbacks($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
