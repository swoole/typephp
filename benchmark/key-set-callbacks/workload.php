<?php
declare(strict_types=1);

function keySetCallbacks(string $case, int $n): int
{
    $rows = [];
    $sets = [[1, 2, 3, 4], [5, 2, 8], [2], [2, 3], [], [3, 0, 8, 5, 2], [4, -2, 1], [3, 6, 7, 2, 4, 0]];
    $groups = [
        ['id' => 1, 'name' => 0, 'rank' => 3], ['02' => 2, -4 => 1], [0, 1, 0],
        [4 => 5, 8 => null, 'ok' => 1], ['id' => 7], ['x' => null], [7 => 2, 'y' => 1], [1, 0],
    ];
    for ($i = 0; $i < 64; ++$i) {
        $items = $i === 63 ? [30, 40, 20, 5, 2, 8, 3, 1] : $sets[$i % 8];
        $fields = $i === 63 ? ['final' => 1, 1, 1, 1, 1] : $groups[$i % 8];
        $row = [
            'id' => $i + 1, 'active' => $i % 3 !== 0,
            'items' => $items, 'more' => $i === 63 ? [9, 2, 7, 1, 3] : $sets[($i + 5) % 8],
            'patch' => ['id' => $i, 'ok' => null, 4 => 8, -4 => 0], 'fields' => $fields, 'meta' => ['fields' => $fields],
        ];
        if ($i % 3) {
            $row['extra'] = $i % 5 ? $fields : null;
        }
        $rows[] = $row;
    }
    $allow = ['id' => true, 'name' => true, 'final' => null, '02' => 0, 4 => 1];
    $hidden = ['active' => 1, 'meta' => 1, 'patch' => 1, 'more' => null];
    $sum = 0;
    $out = [];
    if ($case === 'mapSelect') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_intersect_key($r['fields'], $r['patch']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapExclude') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): array { return array_diff_key($r['fields'], $r['patch']); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapList') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_intersect_key($r['items'], $r['more']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRemainder') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => array_diff_key($r['items'], $r['more']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapAllowed') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_intersect_key($r['fields'], $allow), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapHidden') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r) use ($hidden): array { return array_diff_key($r, $hidden); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRow') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_intersect_key($r, $allow), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapMissing') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => array_diff_key($r['patch'], $r['fields']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_intersect_key($r['meta']['fields'], $r['patch']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): array { return array_intersect_key(($r['extra'] ?? []), $r['patch']); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapExtra') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_diff_key(($r['extra'] ?? []), $allow), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [array_intersect_key($r['fields'], $r['patch']), array_diff_key($r['fields'], $r['patch'])], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => array_intersect_key($r['fields'], $r['patch'])['id'] ?? 0, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return array_diff_key($r['items'], $r['more'])[0] ?? 0; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSize') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => count(array_intersect_key($r['fields'], $allow)), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCount') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => count(array_diff_key($r['patch'], $r['fields'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'filterCommon') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => count(array_intersect_key($r['fields'], $r['patch'])) > 0);
            $sum += count($out);
        }
    } else if ($case === 'filterOther') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return count(array_diff_key($r['fields'], $r['patch'])) === 1; });
            $sum += count($out);
        }
    } else if ($case === 'filterList') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => count(array_intersect_key($r['items'], $r['more'])) >= 2);
            $sum += count($out);
        }
    } else if ($case === 'filterLeft') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => count(array_diff_key($r['items'], $r['more'])) !== 0);
            $sum += count($out);
        }
    } else if ($case === 'filterAllowed') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => count(array_intersect_key($r['fields'], $allow)) > 1);
            $sum += count($out);
        }
    } else if ($case === 'filterDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return count(array_intersect_key(($r['extra'] ?? []), $r['patch'])) === 0; });
            $sum += count($out);
        }
    } else if ($case === 'filterId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => isset(array_intersect_key($r['fields'], $r['patch'])['id']));
            $sum += count($out);
        }
    } else if ($case === 'filterName') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => isset(array_diff_key($r['fields'], $r['patch'])['name']));
            $sum += count($out);
        }
    } else if ($case === 'filterIndex') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => isset(array_intersect_key($r['items'], $r['more'])[1]));
            $sum += count($out);
        }
    } else if ($case === 'filterSparse') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return isset(array_diff_key($r['items'], $r['more'])[3]); });
            $sum += count($out);
        }
    } else if ($case === 'filterBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => $r['active'] && count(array_diff_key(($r['extra'] ?? []), $allow)) > 0);
            $sum += count($out);
        }
    } else if ($case === 'filterCompare') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => count(array_intersect_key($r['fields'], $r['patch'])) === count(array_diff_key($r['fields'], $r['patch'])));
            $sum += count($out);
        }
    } else if ($case === 'anyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, fn(array $r, int $k): bool => isset(array_intersect_key($r['fields'], $allow)['final']) && $k > 0);
        }
    } else if ($case === 'anyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static function (array $r, int $k): bool { return count(array_diff_key($r['fields'], $r['patch'])) > 8 || $k > 64; });
        }
    } else if ($case === 'allLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, fn(array $r, int $k): bool => count(array_intersect_key($r['items'], $r['more'])) < 5 && $k < 64);
        }
    } else if ($case === 'allFull') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => isset(array_intersect_key($r, $allow)['id']) && $k < 64);
        }
    } else if ($case === 'findLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, fn(array $r, int $k): bool => isset(array_diff_key($r['fields'], $r['patch'])['final']) && $k > 0)['id'] ?? 0);
        }
    } else if ($case === 'keyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static function (array $r, int $k): bool { return isset(array_diff_key($r['items'], $r['more'])[10]) || $k > 64; }) ?? -1);
        }
    } else if ($case === 'reduceCount') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + count(array_intersect_key($r['fields'], $r['patch'])), 0);
        }
    } else if ($case === 'reduceMissing') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + count(array_diff_key($r['patch'], $r['fields'])), 0);
        }
    } else if ($case === 'reduceDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + count(array_diff_key(($r['extra'] ?? []), $allow)), 0);
        }
    } else if ($case === 'reduceFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r): int { return $sum + (array_intersect_key($r['items'], $r['more'])[0] ?? 0); }, 0);
        }
    } else if ($case === 'reduceId') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (array_intersect_key($r['fields'], $allow)['id'] ?? 0), 0);
        }
    } else if ($case === 'reduceSelected') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + (isset(array_diff_key($r['fields'], $r['patch'])['name']) ? $r['id'] : 0), 0);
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
        'mapSelect', 'mapExclude', 'mapList', 'mapRemainder', 'mapAllowed', 'mapHidden', 'mapRow', 'mapMissing',
        'mapNested', 'mapDefault', 'mapExtra', 'mapPair', 'mapId', 'mapFirst', 'mapSize', 'mapCount',
        'filterCommon', 'filterOther', 'filterList', 'filterLeft', 'filterAllowed', 'filterDefault', 'filterId', 'filterName',
        'filterIndex', 'filterSparse', 'filterBoth', 'filterCompare', 'anyLate', 'anyMiss', 'allLate', 'allFull',
        'findLate', 'keyMiss', 'reduceCount', 'reduceMissing', 'reduceDefault', 'reduceFirst', 'reduceId', 'reduceSelected',
    ];
    foreach ($cases as $case) {
        keySetCallbacks($case, 128);
        $start = hrtime(true);
        $checksum = keySetCallbacks($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
