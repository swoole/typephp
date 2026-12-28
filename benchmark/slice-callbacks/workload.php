<?php
declare(strict_types=1);

function sliceCallbacks(string $case, int $n): int
{
    $rows = [];
    $sets = [[1, 2, 3, 4], [5, 2, 8], [2], [2, 3], [], [3, 0, 8, 5, 2], [4, -2, 1], [3, 6, 7, 2, 4, 0]];
    $start = 1;
    $limit = 3;
    for ($i = 0; $i < 64; ++$i) {
        $items = $i === 63 ? [30, 40, 20, 5, 2, 8, 3, 1] : $sets[$i % 8];
        $row = [
            'id' => $i + 1, 'active' => $i % 3 !== 0,
            'items' => $items, 'meta' => ['items' => $items],
            'fields' => $i % 3 ? ['id' => $i, 7 => 4, 'name' => 'row', -2 => 9] : ['name' => 'row', 8 => 1],
            'offset' => $i % 6 - 2, 'size' => $i % 5 - 1,
        ];
        if ($i % 3) {
            $row['extra'] = $i % 5 ? $items : null;
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'mapHead') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_slice($r['items'], 0, 3), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapTail') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): array { return array_slice($r['items'], -2); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSkip') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_slice($r['items'], 1), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCut') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => array_slice($r['items'], 1, -1), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCapture') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_slice($r['items'], $start, $limit), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapField') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): array { return array_slice($r['items'], $r['offset'], $r['size']); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_slice($r['extra'] ?? [], 0, 2), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => array_slice($r['meta']['items'], -3, 2), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapAssoc') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_slice($r['fields'], 1, 2), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapKeep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): array { return array_slice($r['fields'], -2, null, true); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapKeepIds') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_slice($r['items'], 1, 3, true), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCount') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => count(array_slice($r['items'], 2, 4)), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSum') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => array_sum(array_slice($r['items'], -3)), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return array_slice($r['items'], 1, 2)[0] ?? 0; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapLast') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => array_slice($r['items'], -1)[0] ?? 0, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['id' => $r['id'], 'items' => array_slice($r['items'], 0, 2)], $rows);
            $sum += count($out);
        }
    } else if ($case === 'filterRest') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => count(array_slice($r['items'], 2)) > 0);
            $sum += count($out);
        }
    } else if ($case === 'filterHead') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return count(array_slice($r['items'], 0, 4)) === 4; });
            $sum += count($out);
        }
    } else if ($case === 'filterTail') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => sizeof(array_slice($r['items'], -2)) < 2);
            $sum += count($out);
        }
    } else if ($case === 'filterCut') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => count(array_slice($r['items'], 1, -1)) > 1);
            $sum += count($out);
        }
    } else if ($case === 'filterCapture') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => count(array_slice($r['items'], $start, $limit)) === $limit);
            $sum += count($out);
        }
    } else if ($case === 'filterField') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return count(array_slice($r['items'], $r['offset'], $r['size'])) > 1; });
            $sum += count($out);
        }
    } else if ($case === 'filterAssoc') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => count(array_slice($r['fields'], 1, 2, true)) === 2);
            $sum += count($out);
        }
    } else if ($case === 'filterDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => count(array_slice($r['extra'] ?? [], 1)) === 0);
            $sum += count($out);
        }
    } else if ($case === 'filterSum') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => array_sum(array_slice($r['items'], 0, 2)) > 6);
            $sum += count($out);
        }
    } else if ($case === 'filterProduct') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return array_product(array_slice($r['items'], -2)) !== 0; });
            $sum += count($out);
        }
    } else if ($case === 'filterBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => $r['active'] && count(array_slice($r['items'], 2)) >= 1);
            $sum += count($out);
        }
    } else if ($case === 'filterHas') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => isset(array_slice($r['items'], -3)[1]));
            $sum += count($out);
        }
    } else if ($case === 'anyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, fn(array $r, int $k): bool => count(array_slice($r['items'], 6)) > 0 && $k > 0);
        }
    } else if ($case === 'anyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static function (array $r, int $k): bool { return array_sum(array_slice($r['items'], -2)) > 200 || $k > 64; });
        }
    } else if ($case === 'allLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, fn(array $r, int $k): bool => array_sum(array_slice($r['items'], 0, 2)) < 50 && $k < 64);
        }
    } else if ($case === 'allFull') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => count(array_slice($r['items'], 2, 3)) <= 3 && $k < 64);
        }
    } else if ($case === 'findLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, fn(array $r, int $k): bool => count(array_slice($r['items'], -8)) === 8 && $k > 0)['id'] ?? 0);
        }
    } else if ($case === 'keyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static function (array $r, int $k): bool { return count(array_slice($r['extra'] ?? [], 7)) > 0 || $k > 64; }) ?? -1);
        }
    } else if ($case === 'reduceCount') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + count(array_slice($r['items'], 1)), 0);
        }
    } else if ($case === 'reduceField') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + count(array_slice($r['items'], $r['offset'], $r['size'])), 0);
        }
    } else if ($case === 'reduceSum') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + array_sum(array_slice($r['items'], 0, $limit)), 0);
        }
    } else if ($case === 'reduceProduct') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r): int { return $sum + array_product(array_slice($r['items'], 1, 2)); }, 0);
        }
    } else if ($case === 'reduceLast') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (array_slice($r['items'], -1)[0] ?? 0), 0);
        }
    } else if ($case === 'reduceMatch') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + (count(array_slice($r['items'], 1, 2)) === 2 ? $r['id'] : 0), 0);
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
        'mapHead', 'mapTail', 'mapSkip', 'mapCut', 'mapCapture', 'mapField', 'mapDefault', 'mapNested',
        'mapAssoc', 'mapKeep', 'mapKeepIds', 'mapCount', 'mapSum', 'mapFirst', 'mapLast', 'mapRecord',
        'filterRest', 'filterHead', 'filterTail', 'filterCut', 'filterCapture', 'filterField', 'filterAssoc', 'filterDefault',
        'filterSum', 'filterProduct', 'filterBoth', 'filterHas', 'anyLate', 'anyMiss', 'allLate', 'allFull',
        'findLate', 'keyMiss', 'reduceCount', 'reduceField', 'reduceSum', 'reduceProduct', 'reduceLast', 'reduceMatch',
    ];
    foreach ($cases as $case) {
        sliceCallbacks($case, 128);
        $start = hrtime(true);
        $checksum = sliceCallbacks($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
