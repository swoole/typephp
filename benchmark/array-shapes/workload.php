<?php
declare(strict_types=1);

function arrayShapes(string $case, int $n): int
{
    $rows = [];
    $sets = [[1, 2, 3, 4], [5, 2, 8], [2], [2, 3], [], [3, 0, 8, 5, 2], [4, -2, 1], [3, 6, 7, 2, 4, 0]];
    $columns = ['id', 'name', 'rank', 'flags'];
    for ($i = 0; $i < 64; ++$i) {
        $items = $i === 63 ? [30, 40, 20, 5, 2, 8, 3, 1] : $sets[$i % 8];
        $fields = ['id' => $i, 5 => 1, 'name' => 'row', 9 => null];
        $keys = $i % 3 ? $columns : ['02', '7', 7, 'id'];
        $values = [$i, 'name', 3, null];
        $row = [
            'id' => $i + 1, 'items' => $items, 'fields' => $fields,
            'keys' => $keys, 'values' => $values,
            'meta' => ['items' => $items, 'keys' => $keys, 'values' => $values],
        ];
        if ($i % 3) {
            $row['extra'] = $i % 5 ? $items : null;
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'mapChunk') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_chunk($r['items'], 2), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPage') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): array { return array_chunk($r['meta']['items'], 3); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapKeep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_chunk($r['fields'], 2, true), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapReset') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => array_chunk($r['fields'], 3, false), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_chunk($r['extra'] ?? [], 4), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPad') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): array { return array_pad($r['items'], 4, 0); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapLeft') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_pad($r['items'], -5, null), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => array_pad($r['meta']['items'], 3, -1), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapMissing') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_pad($r['extra'] ?? [], 2, ''), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPadKeys') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): array { return array_pad($r['fields'], 6, false); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapColumns') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_combine($columns, $r['values']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCombine') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => array_combine($r['keys'], $r['values']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapZip') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_combine($r['meta']['keys'], $r['meta']['values']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapFlip') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): array { return array_combine($r['items'], $r['items']); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapKeys') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => array_combine($r['keys'], $r['fields']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapExtra') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => array_combine($r['extra'] ?? [], $r['extra'] ?? []), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSizeChunk') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => count(array_chunk($r['items'], 2)), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSizePage') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return count(array_chunk($r['meta']['items'], 3)); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSizeKeep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => count(array_chunk($r['fields'], 2, true)), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSizeReset') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => count(array_chunk($r['fields'], 3, false)), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSizeOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => count(array_chunk($r['extra'] ?? [], 4)), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSizePad') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return count(array_pad($r['items'], 4, 0)); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSizeLeft') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => count(array_pad($r['items'], -5, null)), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSizeNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => count(array_pad($r['meta']['items'], 3, -1)), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSizeMissing') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => count(array_pad($r['extra'] ?? [], 2, '')), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSizePadKeys') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return count(array_pad($r['fields'], 6, false)); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSizeColumns') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => count(array_combine($columns, $r['values'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSizeCombine') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => count(array_combine($r['keys'], $r['values'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'filterChunk') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => count(array_chunk($r['items'], 2)) > 1);
            $sum += count($out);
        }
    } else if ($case === 'filterMissing') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return count(array_chunk($r['extra'] ?? [], 4)) === 0; });
            $sum += count($out);
        }
    } else if ($case === 'filterPadded') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => count(array_pad($r['items'], -5, null)) > 5);
            $sum += count($out);
        }
    } else if ($case === 'filterCombine') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => count(array_combine($r['keys'], $r['values'])) === 4);
            $sum += count($out);
        }
    } else if ($case === 'filterDistinct') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => count(array_combine($r['items'], $r['items'])) >= 3);
            $sum += count($out);
        }
    } else if ($case === 'filterExtra') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return count(array_combine($r['extra'] ?? [], $r['extra'] ?? [])) > 0; });
            $sum += count($out);
        }
    } else if ($case === 'anyLarge') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, fn(array $r, int $k): bool => count(array_chunk($r['items'], 2)) > 3);
        }
    } else if ($case === 'allShort') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => count(array_chunk($r['meta']['items'], 3)) <= 2);
        }
    } else if ($case === 'findLong') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, fn(array $r, int $k): bool => count(array_pad($r['items'], 4, 0)) > 6)['id'] ?? 0);
        }
    } else if ($case === 'keyLong') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static function (array $r, int $k): bool { return count(array_combine($r['items'], $r['items'])) > 6; }) ?? -1);
        }
    } else if ($case === 'anyEmpty') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, fn(array $r, int $k): bool => count(array_combine($r['extra'] ?? [], $r['extra'] ?? [])) === 0);
        }
    } else if ($case === 'allValid') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => count(array_combine($r['meta']['keys'], $r['meta']['values'])) >= 3);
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
        'mapChunk', 'mapPage', 'mapKeep', 'mapReset', 'mapOptional', 'mapPad', 'mapLeft', 'mapNested',
        'mapMissing', 'mapPadKeys', 'mapColumns', 'mapCombine', 'mapZip', 'mapFlip', 'mapKeys', 'mapExtra',
        'mapSizeChunk', 'mapSizePage', 'mapSizeKeep', 'mapSizeReset', 'mapSizeOptional', 'mapSizePad', 'mapSizeLeft', 'mapSizeNested',
        'mapSizeMissing', 'mapSizePadKeys', 'mapSizeColumns', 'mapSizeCombine', 'filterChunk', 'filterMissing', 'filterPadded', 'filterCombine',
        'filterDistinct', 'filterExtra', 'anyLarge', 'allShort', 'findLong', 'keyLong', 'anyEmpty', 'allValid',
    ];
    foreach ($cases as $case) {
        arrayShapes($case, 128);
        $start = hrtime(true);
        $checksum = arrayShapes($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
