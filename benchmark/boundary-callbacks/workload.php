<?php
declare(strict_types=1);

function boundaryCallbacks(string $case, int $n): int
{
    $rows = [];
    $sets = [
        ['name' => 1, 'id' => 2], ['id' => 4, 'name' => 7], [3, 6], [],
        ['02' => 8], [-4 => 9, 'id' => 2], [1 => 3, 7 => 5], ['name' => null],
    ];
    $target = 'id';
    for ($i = 0; $i < 64; ++$i) {
        $items = $i === 63 ? ['final' => 2, 'end' => 8] : $sets[$i % 8];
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
    if ($case === 'mapFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): mixed => array_key_first($r['items']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapLast') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): mixed { return array_key_last($r['items']); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): mixed => array_key_last($r['meta']['items']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): mixed => array_key_first($r['extra'] ?? []), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapIndex') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => array_key_last($r['ids']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapStart') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return array_key_first($r['ids']); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapHead') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => $r['values'][array_key_first($r['values'])] ?? 0, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapTail') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => $r['values'][array_key_last($r['values'])] ?? 0, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapFirstId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => $r['ids'][array_key_first($r['ids'])], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapLastId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return $r['ids'][array_key_last($r['ids'])]; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCheck') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => array_key_first($r['items']) === 'name', $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapEmpty') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => array_key_last($r['items']) === null, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => [array_key_first($r['items']), array_key_last($r['items'])], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): array { return ['id' => $r['id'], 'last' => array_key_last($r['items'])]; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSpan') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => array_key_last($r['ids']) - array_key_first($r['ids']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapChoice') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): mixed => $r['active'] ? array_key_last($r['items']) : array_key_first($r['items']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'filterFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => array_key_first($r['items']) === 'name');
            $sum += count($out);
        }
    } else if ($case === 'filterLast') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return array_key_last($r['items']) !== 'id'; });
            $sum += count($out);
        }
    } else if ($case === 'filterStart') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => array_key_first($r['items']) === 0);
            $sum += count($out);
        }
    } else if ($case === 'filterIndex') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => array_key_last($r['ids']) >= 2);
            $sum += count($out);
        }
    } else if ($case === 'filterMissing') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => array_key_last($r['items']) === null);
            $sum += count($out);
        }
    } else if ($case === 'filterPresent') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return array_key_first($r['extra'] ?? []) !== null; });
            $sum += count($out);
        }
    } else if ($case === 'filterNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => array_key_first($r['meta']['items']) !== '02');
            $sum += count($out);
        }
    } else if ($case === 'filterCapture') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => array_key_last($r['items']) === $target);
            $sum += count($out);
        }
    } else if ($case === 'filterBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => array_key_first($r['items']) === 'id' && array_key_last($r['items']) === 'name');
            $sum += count($out);
        }
    } else if ($case === 'filterActive') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return $r['active'] && array_key_last($r['items']) !== null; });
            $sum += count($out);
        }
    } else if ($case === 'filterTail') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => $r['ids'][array_key_last($r['ids'])] > 31);
            $sum += count($out);
        }
    } else if ($case === 'filterHead') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => isset($r['values'][array_key_first($r['values'])]));
            $sum += count($out);
        }
    } else if ($case === 'anyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, fn(array $r, int $k): bool => array_key_first($r['items']) === 'final' && $k > 0);
        }
    } else if ($case === 'anyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static function (array $r, int $k): bool { return array_key_last($r['items']) === 'absent' || $k > 64; });
        }
    } else if ($case === 'allLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, fn(array $r, int $k): bool => array_key_last($r['items']) !== 'end' && $k < 64);
        }
    } else if ($case === 'allFull') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => array_key_first($r['ids']) === 0 && $k < 64);
        }
    } else if ($case === 'findLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, fn(array $r, int $k): bool => array_key_last($r['items']) === 'end' && $k > 0)['id'] ?? 0);
        }
    } else if ($case === 'keyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static function (array $r, int $k): bool { return array_key_first($r['extra'] ?? []) === 'absent' || $k > 64; }) ?? -1);
        }
    } else if ($case === 'reduceFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + array_key_first($r['ids']), 0);
        }
    } else if ($case === 'reduceLast') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + array_key_last($r['ids']), 0);
        }
    } else if ($case === 'reduceHead') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + $r['ids'][array_key_first($r['ids'])], 0);
        }
    } else if ($case === 'reduceTail') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r): int { return $sum + $r['ids'][array_key_last($r['ids'])]; }, 0);
        }
    } else if ($case === 'reduceDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + ($r['values'][array_key_last($r['values'])] ?? 0), 0);
        }
    } else if ($case === 'reduceMatch') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + (array_key_first($r['items']) === 'name' ? $r['id'] : 0), 0);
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
        'mapFirst', 'mapLast', 'mapNested', 'mapDefault', 'mapIndex', 'mapStart', 'mapHead', 'mapTail',
        'mapFirstId', 'mapLastId', 'mapCheck', 'mapEmpty', 'mapPair', 'mapRecord', 'mapSpan', 'mapChoice',
        'filterFirst', 'filterLast', 'filterStart', 'filterIndex', 'filterMissing', 'filterPresent', 'filterNested', 'filterCapture',
        'filterBoth', 'filterActive', 'filterTail', 'filterHead', 'anyLate', 'anyMiss', 'allLate', 'allFull',
        'findLate', 'keyMiss', 'reduceFirst', 'reduceLast', 'reduceHead', 'reduceTail', 'reduceDefault', 'reduceMatch',
    ];
    foreach ($cases as $case) {
        boundaryCallbacks($case, 128);
        $start = hrtime(true);
        $checksum = boundaryCallbacks($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
