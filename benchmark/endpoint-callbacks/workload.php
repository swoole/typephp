<?php
declare(strict_types=1);

function endpointCallbacks(string $case, int $n): int
{
    $rows = [];
    $sets = [
        ['name' => 1, 'id' => 2], ['id' => 4, 'name' => 7], [3, 6], [],
        ['02' => 8], [-4 => 9, 'id' => 2], [1 => 3, 7 => 5], ['name' => null],
    ];
    $target = 1;
    for ($i = 0; $i < 64; ++$i) {
        $items = $i === 63 ? ['final' => 17, 'end' => 18] : $sets[$i % 8];
        $row = [
            'id' => $i + 1, 'active' => $i % 3 !== 0,
            'items' => $items, 'values' => $items ?: ['id' => null],
            'meta' => ['items' => $items],
            'ids' => $i % 2 ? [$i, $i + 1] : [$i, $i + 1, 4 => $i + 2],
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
            $out = array_map(fn(array $r): mixed => array_first($r['items']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapTail') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): mixed { return array_last($r['items']); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): mixed => array_last($r['meta']['items']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): mixed => array_first($r['extra'] ?? []), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => array_last($r['extra'] ?? []) ?? 0, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapTyped') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return array_first($r['ids']); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCheck') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => array_last($r['items']) === 2, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapEmpty') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => array_first($r['items']) === null, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => [array_first($r['items']), array_last($r['items'])], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): array { return ['id' => $r['id'], 'last' => array_last($r['items'])]; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSpan') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => array_last($r['ids']) - array_first($r['ids']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapChoice') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): mixed => $r['active'] ? array_first($r['items']) : array_last($r['items']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapFirstKey') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): mixed => array_first(array_keys($r['items'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapMatch') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): mixed { return array_last(array_keys($r['items'], 2, true)); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapReverse') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): mixed => array_first(array_reverse($r['items'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSlice') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): mixed => array_last(array_slice($r['items'], 0, 2)), $rows);
            $sum += count($out);
        }
    } else if ($case === 'filterHead') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => array_first($r['items']) === 1);
            $sum += count($out);
        }
    } else if ($case === 'filterTail') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return array_last($r['items']) !== 2; });
            $sum += count($out);
        }
    } else if ($case === 'filterNull') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => array_last($r['items']) === null);
            $sum += count($out);
        }
    } else if ($case === 'filterOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => array_first($r['extra'] ?? []) !== null);
            $sum += count($out);
        }
    } else if ($case === 'filterNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => array_last($r['meta']['items']) === 2);
            $sum += count($out);
        }
    } else if ($case === 'filterCapture') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r) use ($target): bool { return array_first($r['items']) === $target; });
            $sum += count($out);
        }
    } else if ($case === 'filterBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => array_first($r['items']) === 1 && array_last($r['items']) === 2);
            $sum += count($out);
        }
    } else if ($case === 'filterActive') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => $r['active'] && array_last($r['items']) !== null);
            $sum += count($out);
        }
    } else if ($case === 'filterLarge') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => array_last($r['ids']) > 31);
            $sum += count($out);
        }
    } else if ($case === 'filterValues') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return array_first(array_values($r['items'])) === 1; });
            $sum += count($out);
        }
    } else if ($case === 'filterSlice') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => array_first(array_slice($r['items'], -2)) === null);
            $sum += count($out);
        }
    } else if ($case === 'filterKeyName') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => array_last(array_keys($r['items'])) === 'id');
            $sum += count($out);
        }
    } else if ($case === 'anyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, fn(array $r, int $k): bool => array_last($r['items']) === 18 && $k > 0);
        }
    } else if ($case === 'anyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static function (array $r, int $k): bool { return array_first($r['items']) === 90 || $k > 64; });
        }
    } else if ($case === 'allLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, fn(array $r, int $k): bool => array_first($r['items']) !== 17 && $k < 64);
        }
    } else if ($case === 'allFull') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => array_last($r['ids']) > 0 && $k < 64);
        }
    } else if ($case === 'findLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, fn(array $r, int $k): bool => array_last($r['items']) === 18 && $k > 0)['id'] ?? 0);
        }
    } else if ($case === 'keyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static function (array $r, int $k): bool { return array_last($r['extra'] ?? []) === 90 || $k > 64; }) ?? -1);
        }
    } else if ($case === 'reduceHead') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + array_first($r['ids']), 0);
        }
    } else if ($case === 'reduceTail') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + array_last($r['ids']), 0);
        }
    } else if ($case === 'reduceDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (array_first($r['items']) ?? 0), 0);
        }
    } else if ($case === 'reduceOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r): int { return $sum + (array_last($r['extra'] ?? []) ?? 0); }, 0);
        }
    } else if ($case === 'reduceSlice') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (array_first(array_slice($r['ids'], 1)) ?? 0), 0);
        }
    } else if ($case === 'reduceMatch') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + (array_last($r['items']) === 2 ? $r['id'] : 0), 0);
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
        'mapHead', 'mapTail', 'mapNested', 'mapOptional', 'mapDefault', 'mapTyped', 'mapCheck', 'mapEmpty',
        'mapPair', 'mapRecord', 'mapSpan', 'mapChoice', 'mapFirstKey', 'mapMatch', 'mapReverse', 'mapSlice',
        'filterHead', 'filterTail', 'filterNull', 'filterOptional', 'filterNested', 'filterCapture', 'filterBoth', 'filterActive',
        'filterLarge', 'filterValues', 'filterSlice', 'filterKeyName', 'anyLate', 'anyMiss', 'allLate', 'allFull',
        'findLate', 'keyMiss', 'reduceHead', 'reduceTail', 'reduceDefault', 'reduceOptional', 'reduceSlice', 'reduceMatch',
    ];
    foreach ($cases as $case) {
        endpointCallbacks($case, 128);
        $start = hrtime(true);
        $checksum = endpointCallbacks($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
