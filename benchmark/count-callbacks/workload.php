<?php
declare(strict_types=1);

function countCallbacks(string $case, int $n): int
{
    $groups = [];
    $rows = [];
    for ($i = 0; $i < 64; ++$i) {
        $tags = array_fill(0, $i % 8, 'item');
        $ids = array_fill(0, $i % 7, 42);
        $groups[] = $tags;
        $row = [
            'id' => $i + 1, 'active' => $i % 3 !== 0, 'name' => str_repeat('x', $i % 5),
            'tags' => $tags, 'meta' => ['ids' => $ids],
        ];
        if ($i % 3 !== 0) {
            $row['extra'] = $i % 5 ? $tags : null;
        }
        $rows[] = $row;
    }
    $min = 2;
    $max = 5;
    $sum = 0;
    $out = [];
    if ($case === 'filterEmpty') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($groups, fn(array $s): bool => count($s) === 0);
            $sum += count($out);
        }
    } else if ($case === 'filterNonempty') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($groups, static function (array $s): bool { return sizeof($s) !== 0; });
            $sum += count($out);
        }
    } else if ($case === 'filterBound') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($groups, fn(array $s): bool => count($s) >= $min);
            $sum += count($out);
        }
    } else if ($case === 'filterRange') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($groups, static fn(array $s): bool => count($s) >= $min && count($s) <= $max);
            $sum += count($out);
        }
    } else if ($case === 'filterTags') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => count($r['tags']) > 2);
            $sum += count($out);
        }
    } else if ($case === 'filterNote') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return count($r['extra'] ?? []) > 0; });
            $sum += count($out);
        }
    } else if ($case === 'filterDeep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => sizeof($r['meta']['ids']) === 3);
            $sum += count($out);
        }
    } else if ($case === 'filterSame') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => count($r['tags']) == count($r['meta']['ids']));
            $sum += count($out);
        }
    } else if ($case === 'filterBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => $r['active'] && count($r['tags']) > $min);
            $sum += count($out);
        }
    } else if ($case === 'filterReverse') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r) use ($max): bool { return $max >= count($r['meta']['ids']); });
            $sum += count($out);
        }
    } else if ($case === 'filterSet') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => isset($r['extra']) && count($r['extra']) < $max);
            $sum += count($out);
        }
    } else if ($case === 'filterMix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => count($r['tags']) > strlen($r['name']));
            $sum += count($out);
        }
    } else if ($case === 'mapSize') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $s): int => count($s), $groups);
            $sum += count($out);
        }
    } else if ($case === 'mapAlias') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $s): int { return sizeof($s); }, $groups);
            $sum += count($out);
        }
    } else if ($case === 'mapTags') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => count($r['tags']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapDeep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => count($r['meta']['ids']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapNote') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => sizeof($r['extra'] ?? []), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapTwo') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return count($r['tags']) + count($r['meta']['ids']); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapTriple') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => count($r['tags']) * $min, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCap') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => min(count($r['meta']['ids']), $max), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapBool') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => count($r['tags']) >= $min, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapFlag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return count($r['extra'] ?? []) === 0 ? 0 : $r['id']; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => ['id' => $r['id'], 'total' => count($r['tags'])], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [count($r['tags']), count($r['extra'] ?? [])], $rows);
            $sum += count($out);
        }
    } else if ($case === 'anyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($groups, fn(array $s, int $k): bool => count($s) >= 6 && $k > 60);
        }
    } else if ($case === 'anyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static function (array $r, int $k): bool { return count($r['tags']) >= 10 && $k >= 0; });
        }
    } else if ($case === 'allFull') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, fn(array $r, int $k): bool => $k < 64 && count($r['meta']['ids']) <= 6);
        }
    } else if ($case === 'allLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => count($r['tags']) < 8 && $k !== 62);
        }
    } else if ($case === 'findLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, fn(array $r, int $k): bool => $k > 59 && count($r['tags']) > 2)['id'] ?? 0);
        }
    } else if ($case === 'findMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static function (array $r, int $k): bool { return sizeof($r['extra'] ?? []) > 8 || $k > 100; })['id'] ?? 0);
        }
    } else if ($case === 'keyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($groups, fn(array $s, int $k): bool => count($s) !== 0 && $k >= 62) ?? -1);
        }
    } else if ($case === 'keyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static fn(array $r, int $k): bool => count($r['tags']) > 20 || $k > 100) ?? -1);
        }
    } else if ($case === 'reduceTags') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + count($r['tags']), 0);
        }
    } else if ($case === 'reduceDeep') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r): int { return $sum + sizeof($r['meta']['ids']); }, 0);
        }
    } else if ($case === 'reduceDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + count($r['extra'] ?? []), 0);
        }
    } else if ($case === 'reduceMax') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => max($sum, count($r['tags'])), 0);
        }
    } else if ($case === 'reduceTwo') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + count($r['tags']) + count($r['meta']['ids']), 0);
        }
    } else if ($case === 'reduceCount') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r) use ($min): int { return $sum + (count($r['tags']) > $min ? 1 : 0); }, 0);
        }
    } else if ($case === 'reduceCost') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + count($r['tags']) * $max, 0);
        }
    } else if ($case === 'reduceMix') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + (count($r['tags']) !== count($r['meta']['ids']) ? $r['id'] : 0), 0);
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
        'filterEmpty', 'filterNonempty', 'filterBound', 'filterRange', 'filterTags', 'filterNote', 'filterDeep', 'filterSame',
        'filterBoth', 'filterReverse', 'filterSet', 'filterMix', 'mapSize', 'mapAlias', 'mapTags', 'mapDeep',
        'mapNote', 'mapTwo', 'mapTriple', 'mapCap', 'mapBool', 'mapFlag', 'mapRecord', 'mapPair',
        'anyLate', 'anyMiss', 'allFull', 'allLate', 'findLate', 'findMiss', 'keyLate', 'keyMiss',
        'reduceTags', 'reduceDeep', 'reduceDefault', 'reduceMax', 'reduceTwo', 'reduceCount', 'reduceCost', 'reduceMix',
    ];
    foreach ($cases as $case) {
        countCallbacks($case, 128);
        $start = hrtime(true);
        $checksum = countCallbacks($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
