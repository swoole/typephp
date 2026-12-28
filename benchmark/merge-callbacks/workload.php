<?php
declare(strict_types=1);

function mergeCallbacks(string $case, int $n): int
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
            'items' => $items, 'more' => $i === 63 ? [9, 2, 7, 1, 3] : $sets[($i + 5) % 8], 'patch' => ['id' => $i, 'ok' => 9, 4 => 8], 'fields' => $fields, 'meta' => ['fields' => $fields],
        ];
        if ($i % 3) {
            $row['extra'] = $i % 5 ? $fields : null;
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'mapList') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_merge($r['items'], $r['more']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapFields') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): array { return array_merge($r['fields'], $r['patch']); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPatch') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_replace($r['fields'], $r['patch']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSpread') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [...$r['items'], ...$r['more']], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => [...$r['fields'], ...$r['patch']], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapReplaceList') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): array { return array_replace($r['items'], $r['more']); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_merge(($r['extra'] ?? []), $r['items']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapOverride') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => array_merge($r['patch'], $r['fields']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_merge($r['meta']['fields'], $r['patch']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): array { return [...($r['extra'] ?? []), ...$r['items']]; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapReplaceDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_replace(($r['extra'] ?? []), $r['patch']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSpreadMixed') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [...$r['fields'], ...$r['items']], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => array_merge($r['items'], $r['more'])[0] ?? 0, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return array_merge($r['patch'], $r['fields'])['id'] ?? 0; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSecond') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => [...$r['items'], ...$r['more']][1] ?? 0, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCount') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => count(array_merge($r['fields'], $r['patch'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'filterList') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => count(array_merge($r['items'], $r['more'])) >= 6);
            $sum += count($out);
        }
    } else if ($case === 'filterMixed') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return count(array_merge($r['fields'], $r['patch'])) > 4; });
            $sum += count($out);
        }
    } else if ($case === 'filterReplace') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => count(array_replace($r['fields'], $r['patch'])) === 4);
            $sum += count($out);
        }
    } else if ($case === 'filterSpread') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => count([...$r['items'], ...$r['more']]) < 5);
            $sum += count($out);
        }
    } else if ($case === 'filterRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => count([...$r['fields'], ...$r['patch']]) !== 4);
            $sum += count($out);
        }
    } else if ($case === 'filterOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return count(array_merge(($r['extra'] ?? []), $r['items'])) >= 3; });
            $sum += count($out);
        }
    } else if ($case === 'filterDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => count([...($r['extra'] ?? []), ...$r['items']]) === 0);
            $sum += count($out);
        }
    } else if ($case === 'filterIndex') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => isset(array_merge($r['items'], $r['more'])[4]));
            $sum += count($out);
        }
    } else if ($case === 'filterSparse') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => isset(array_replace($r['fields'], $r['patch'])[8]));
            $sum += count($out);
        }
    } else if ($case === 'filterNamed') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return isset([...$r['fields'], ...$r['patch']]['name']); });
            $sum += count($out);
        }
    } else if ($case === 'filterBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => $r['active'] && count(array_replace($r['items'], $r['more'])) >= 4);
            $sum += count($out);
        }
    } else if ($case === 'filterCompare') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => count(array_merge($r['fields'], $r['patch'])) === count(array_replace($r['fields'], $r['patch'])));
            $sum += count($out);
        }
    } else if ($case === 'anyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, fn(array $r, int $k): bool => count(array_merge($r['items'], $r['more'])) >= 13 && $k > 0);
        }
    } else if ($case === 'anyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static function (array $r, int $k): bool { return isset(array_merge($r['fields'], $r['patch'])['missing']) || $k > 64; });
        }
    } else if ($case === 'allLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, fn(array $r, int $k): bool => count([...$r['items'], ...$r['more']]) < 13 && $k < 64);
        }
    } else if ($case === 'allFull') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => isset(array_replace($r['patch'], $r['fields'])['id']) && $k < 64);
        }
    } else if ($case === 'findLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, fn(array $r, int $k): bool => isset([...$r['fields'], ...$r['patch']]['final']) && $k > 0)['id'] ?? 0);
        }
    } else if ($case === 'keyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static function (array $r, int $k): bool { return count(array_replace($r['fields'], $r['patch'])) > 12 || $k > 64; }) ?? -1);
        }
    } else if ($case === 'reduceList') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + count(array_merge($r['items'], $r['more'])), 0);
        }
    } else if ($case === 'reduceMixed') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + count(array_merge($r['fields'], $r['patch'])), 0);
        }
    } else if ($case === 'reduceReplace') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + count(array_replace($r['fields'], $r['patch'])), 0);
        }
    } else if ($case === 'reduceFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r): int { return $sum + (array_merge($r['items'], $r['more'])[0] ?? 0); }, 0);
        }
    } else if ($case === 'reduceId') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (array_replace($r['patch'], $r['fields'])['id'] ?? 0), 0);
        }
    } else if ($case === 'reduceSelected') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + (isset([...$r['items'], ...$r['more']][3]) ? $r['id'] : 0), 0);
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
        'mapList', 'mapFields', 'mapPatch', 'mapSpread', 'mapRecord', 'mapReplaceList', 'mapDefault', 'mapOverride',
        'mapNested', 'mapOptional', 'mapReplaceDefault', 'mapSpreadMixed', 'mapFirst', 'mapId', 'mapSecond', 'mapCount',
        'filterList', 'filterMixed', 'filterReplace', 'filterSpread', 'filterRecord', 'filterOptional', 'filterDefault', 'filterIndex',
        'filterSparse', 'filterNamed', 'filterBoth', 'filterCompare', 'anyLate', 'anyMiss', 'allLate', 'allFull',
        'findLate', 'keyMiss', 'reduceList', 'reduceMixed', 'reduceReplace', 'reduceFirst', 'reduceId', 'reduceSelected',
    ];
    foreach ($cases as $case) {
        mergeCallbacks($case, 128);
        $start = hrtime(true);
        $checksum = mergeCallbacks($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
