<?php
declare(strict_types=1);

function transformCallbacks(string $case, int $n): int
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
            'items' => $items, 'fields' => $fields, 'meta' => ['fields' => $fields],
        ];
        if ($i % 3) {
            $row['extra'] = $i % 5 ? $fields : null;
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'mapKeys') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_keys($r['fields']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapValues') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): array { return array_values($r['fields']); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapReverse') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_reverse($r['items']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapKeep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => array_reverse($r['fields'], true), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapMixed') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_reverse($r['fields']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapList') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): array { return array_values($r['items']); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_keys($r['extra'] ?? []), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => array_values($r['meta']['fields']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapIndexes') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_keys($r['items']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapMatch') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): array { return array_keys($r['fields'], 1, true); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => [array_keys($r['fields']), array_values($r['fields'])], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['id' => $r['id'], 'values' => array_values($r['fields'])], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapFirstKey') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): mixed => array_keys($r['fields'])[0] ?? null, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSecond') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return array_values($r['fields'])[1] ?? 0; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapLast') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => array_reverse($r['items'])[0] ?? 0, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCount') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => count(array_keys($r['fields'], 0, true)), $rows);
            $sum += count($out);
        }
    } else if ($case === 'filterKeys') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => count(array_keys($r['fields'])) > 2);
            $sum += count($out);
        }
    } else if ($case === 'filterValues') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return count(array_values($r['fields'])) === 1; });
            $sum += count($out);
        }
    } else if ($case === 'filterReverse') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => count(array_reverse($r['items'])) >= 4);
            $sum += count($out);
        }
    } else if ($case === 'filterMatch') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => count(array_keys($r['fields'], 1, true)) > 0);
            $sum += count($out);
        }
    } else if ($case === 'filterNull') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => count(array_keys($r['fields'], null, true)) !== 0);
            $sum += count($out);
        }
    } else if ($case === 'filterDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return count(array_values($r['extra'] ?? [])) === 0; });
            $sum += count($out);
        }
    } else if ($case === 'filterIndex') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => isset(array_keys($r['fields'])[2]));
            $sum += count($out);
        }
    } else if ($case === 'filterSecond') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => isset(array_values($r['fields'])[1]));
            $sum += count($out);
        }
    } else if ($case === 'filterFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => array_keys($r['fields'])[0] === 'id');
            $sum += count($out);
        }
    } else if ($case === 'filterTail') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return isset(array_reverse($r['items'])[1]); });
            $sum += count($out);
        }
    } else if ($case === 'filterBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => $r['active'] && count(array_keys($r['fields'])) > 1);
            $sum += count($out);
        }
    } else if ($case === 'filterCompare') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => count(array_keys($r['fields'])) === count(array_values($r['items'])));
            $sum += count($out);
        }
    } else if ($case === 'anyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, fn(array $r, int $k): bool => array_keys($r['fields'])[0] === 'final' && $k > 0);
        }
    } else if ($case === 'anyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static function (array $r, int $k): bool { return count(array_values($r['fields'])) > 20 || $k > 64; });
        }
    } else if ($case === 'allLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, fn(array $r, int $k): bool => count(array_keys($r['fields'], 1, true)) < 5 && $k < 64);
        }
    } else if ($case === 'allFull') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => isset(array_keys($r['fields'])[0]) && $k < 64);
        }
    } else if ($case === 'findLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, fn(array $r, int $k): bool => count(array_reverse($r['items'])) === 8 && $k > 0)['id'] ?? 0);
        }
    } else if ($case === 'keyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static function (array $r, int $k): bool { return count(array_keys($r['extra'] ?? [])) > 10 || $k > 64; }) ?? -1);
        }
    } else if ($case === 'reduceKeys') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + count(array_keys($r['fields'])), 0);
        }
    } else if ($case === 'reduceValues') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + count(array_values($r['extra'] ?? [])), 0);
        }
    } else if ($case === 'reduceMatch') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + count(array_keys($r['fields'], 1, true)), 0);
        }
    } else if ($case === 'reduceFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r): int { return $sum + (array_values($r['fields'])[0] ?? 0); }, 0);
        }
    } else if ($case === 'reduceLast') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (array_reverse($r['items'])[0] ?? 0), 0);
        }
    } else if ($case === 'reduceSelected') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + (isset(array_values($r['fields'])[2]) ? $r['id'] : 0), 0);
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
        'mapKeys', 'mapValues', 'mapReverse', 'mapKeep', 'mapMixed', 'mapList', 'mapDefault', 'mapNested',
        'mapIndexes', 'mapMatch', 'mapPair', 'mapRecord', 'mapFirstKey', 'mapSecond', 'mapLast', 'mapCount',
        'filterKeys', 'filterValues', 'filterReverse', 'filterMatch', 'filterNull', 'filterDefault', 'filterIndex', 'filterSecond',
        'filterFirst', 'filterTail', 'filterBoth', 'filterCompare', 'anyLate', 'anyMiss', 'allLate', 'allFull',
        'findLate', 'keyMiss', 'reduceKeys', 'reduceValues', 'reduceMatch', 'reduceFirst', 'reduceLast', 'reduceSelected',
    ];
    foreach ($cases as $case) {
        transformCallbacks($case, 128);
        $start = hrtime(true);
        $checksum = transformCallbacks($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
