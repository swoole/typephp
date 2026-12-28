<?php
declare(strict_types=1);

function lookupCallbacks(string $case, int $n): int
{
    $rows = [];
    $flags = [];
    $rates = [];
    $prices = [];
    $last = [63 => true];
    $absent = ['unused' => true];
    $labels = ['a' => 'Alpha', 'b' => null, '02' => 'Zero', 2 => 'Two', 'c' => '0'];
    $keys = ['a', 'b', '02', '2', 'c', 'missing'];
    for ($i = 0; $i < 64; ++$i) {
        $prices[$i] = $i + 10;
        if ($i % 3) {
            $flags[$i] = $i % 5 ? $i % 2 : null;
            $rates[$i] = $i % 7 ? $i * 2 : null;
        }
        $row = [
            'id' => $i, 'num' => (string) $i, 'code' => $keys[$i % 6], 'active' => $i % 2 === 0,
            'meta' => ['key' => $keys[$i % 6]], 'qty' => $i % 4 + 1,
        ];
        if ($i % 4) {
            $row['alias'] = $i % 5 ? $keys[$i % 6] : null;
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'filterId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => isset($flags[$r['id']]));
            $sum += count($out);
        }
    } else if ($case === 'filterNot') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r) use ($flags): bool { return !isset($flags[$r['id']]); });
            $sum += count($out);
        }
    } else if ($case === 'filterFlag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => !empty($flags[$r['id']]));
            $sum += count($out);
        }
    } else if ($case === 'filterZero') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => empty($flags[$r['id']]));
            $sum += count($out);
        }
    } else if ($case === 'filterCode') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => isset($labels[$r['code']]));
            $sum += count($out);
        }
    } else if ($case === 'filterName') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r) use ($labels): bool { return !empty($labels[$r['code']]); });
            $sum += count($out);
        }
    } else if ($case === 'filterNum') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => isset($flags[$r['num']]));
            $sum += count($out);
        }
    } else if ($case === 'filterAlias') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => isset($labels[$r['alias'] ?? 'none']));
            $sum += count($out);
        }
    } else if ($case === 'filterNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => isset($labels[$r['meta']['key']]));
            $sum += count($out);
        }
    } else if ($case === 'filterBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r) use ($flags): bool { return $r['active'] && isset($flags[$r['id']]); });
            $sum += count($out);
        }
    } else if ($case === 'filterEither') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => !empty($flags[$r['id']]) || !empty($labels[$r['code']]));
            $sum += count($out);
        }
    } else if ($case === 'filterWith') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => isset($flags[$r['id']]) && isset($labels[$r['code']]));
            $sum += count($out);
        }
    } else if ($case === 'mapFlag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => isset($flags[$r['id']]), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapEmpty') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r) use ($flags): bool { return empty($flags[$r['num']]); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCode') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => isset($labels[$r['code']]), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSelected') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => isset($flags[$r['id']]) ? $r['id'] : 0, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapLabel') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): string => $labels[$r['code']] ?? 'unknown', $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapName') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r) use ($labels): string { return $labels[$r['alias'] ?? 'none'] ?? ''; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => $rates[$r['id']] ?? 0, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => $labels[$r['meta']['key']] ?? '-', $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapNumber') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => $rates[$r['num']] ?? 10, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapDirect') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r) use ($prices): int { return $prices[$r['id']]; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapProduct') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => ($rates[$r['id']] ?? 0) * $r['qty'], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapFee') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => $prices[$r['id']] + 1, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => [$rates[$r['id']] ?? 0, $labels[$r['code']] ?? ''], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r) use ($labels): array { return ['id' => $r['id'], 'name' => $labels[$r['code']] ?? '']; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'anyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, fn(array $r, int $k): bool => isset($last[$r['id']]) && $k >= 0);
        }
    } else if ($case === 'anyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $k): bool => isset($absent[$r['code']]) || $k > 64);
        }
    } else if ($case === 'allFull') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, fn(array $r, int $k): bool => isset($prices[$r['id']]) && $k < 64);
        }
    } else if ($case === 'allLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static function (array $r, int $k) use ($last): bool { return empty($last[$r['id']]) && $k < 64; });
        }
    } else if ($case === 'findLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, fn(array $r, int $k): bool => !empty($last[$r['id']]) && $k >= 0)['id'] ?? 0);
        }
    } else if ($case === 'findMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $k): bool => !empty($absent[$r['code']]) || $k > 100)['id'] ?? 0);
        }
    } else if ($case === 'keyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, fn(array $r, int $k): bool => isset($last[$k]) && $k > 0) ?? -1);
        }
    } else if ($case === 'keyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static function (array $r, int $k) use ($absent): bool { return isset($absent[$k]) || $r['id'] > 100; }) ?? -1);
        }
    } else if ($case === 'reduceCount') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (isset($flags[$r['id']]) ? 1 : 0), 0);
        }
    } else if ($case === 'reduceEnabled') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + (!empty($flags[$r['id']]) ? $r['id'] : 0), 0);
        }
    } else if ($case === 'reduceCode') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (isset($labels[$r['code']]) ? $r['qty'] : 0), 0);
        }
    } else if ($case === 'reduceDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r) use ($rates): int { return $sum + ($rates[$r['id']] ?? 0); }, 0);
        }
    } else if ($case === 'reducePrice') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + $prices[$r['id']], 0);
        }
    } else if ($case === 'reduceTotal') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + ($rates[$r['num']] ?? 0) * $r['qty'], 0);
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
        'filterId', 'filterNot', 'filterFlag', 'filterZero', 'filterCode', 'filterName', 'filterNum', 'filterAlias',
        'filterNested', 'filterBoth', 'filterEither', 'filterWith', 'mapFlag', 'mapEmpty', 'mapCode', 'mapSelected',
        'mapLabel', 'mapName', 'mapDefault', 'mapNested', 'mapNumber', 'mapDirect', 'mapProduct', 'mapFee',
        'mapPair', 'mapRecord', 'anyLate', 'anyMiss', 'allFull', 'allLate', 'findLate', 'findMiss',
        'keyLate', 'keyMiss', 'reduceCount', 'reduceEnabled', 'reduceCode', 'reduceDefault', 'reducePrice', 'reduceTotal',
    ];
    foreach ($cases as $case) {
        lookupCallbacks($case, 128);
        $start = hrtime(true);
        $checksum = lookupCallbacks($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
