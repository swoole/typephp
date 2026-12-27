<?php
declare(strict_types=1);

function lengthCallbacks(string $case, int $n): int
{
    $strings = [];
    $rows = [];
    $index = [];
    for ($i = 0; $i < 64; ++$i) {
        $text = str_repeat('x', $i % 12);
        $strings[] = $text;
        $index[$text . ':' . $i] = $i;
        $row = [
            'id' => $i + 1, 'active' => $i % 3 !== 0, 'name' => $text,
            'meta' => ['code' => str_repeat('a', $i % 7)],
        ];
        if ($i % 3 !== 0) {
            $row['note'] = $i % 5 ? $text : null;
        }
        $rows[] = $row;
    }
    $min = 3;
    $max = 8;
    $sum = 0;
    $out = [];
    if ($case === 'filterSize') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($strings, fn(string $s): bool => strlen($s) >= 6);
            $sum += count($out);
        }
    } else if ($case === 'filterLong') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($strings, static function (string $s) use ($min): bool { return strlen($s) > $min; });
            $sum += count($out);
        }
    } else if ($case === 'filterExact') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($strings, fn(string $s): bool => strlen($s) === 3);
            $sum += count($out);
        }
    } else if ($case === 'filterNonempty') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($strings, static fn(string $s): bool => strlen($s) !== 0);
            $sum += count($out);
        }
    } else if ($case === 'filterShort') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($strings, fn(string $s): bool => strlen($s) < 5);
            $sum += count($out);
        }
    } else if ($case === 'filterLimit') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($strings, static function (string $s) use ($max): bool { return strlen($s) <= $max; });
            $sum += count($out);
        }
    } else if ($case === 'filterRange') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($strings, fn(string $s): bool => strlen($s) >= $min && strlen($s) <= $max);
            $sum += count($out);
        }
    } else if ($case === 'filterEither') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($strings, static fn(string $s): bool => strlen($s) === 0 || strlen($s) >= 9);
            $sum += count($out);
        }
    } else if ($case === 'filterName') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => strlen($r['name']) >= $min);
            $sum += count($out);
        }
    } else if ($case === 'filterOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return strlen($r['note'] ?? '') > 0; });
            $sum += count($out);
        }
    } else if ($case === 'filterDeep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => strlen($r['meta']['code']) === 6);
            $sum += count($out);
        }
    } else if ($case === 'filterReverse') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => $min < strlen($r['name']));
            $sum += count($out);
        }
    } else if ($case === 'filterEqual') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => strlen($r['name']) == strlen($r['meta']['code']));
            $sum += count($out);
        }
    } else if ($case === 'filterActive') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return $r['active'] && strlen($r['name']) > 4; });
            $sum += count($out);
        }
    } else if ($case === 'filterSet') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => isset($r['note']) && strlen($r['note']) <= 5);
            $sum += count($out);
        }
    } else if ($case === 'filterKey') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($index, static fn(string $k): bool => strlen($k) > 5, ARRAY_FILTER_USE_KEY);
            $sum += count($out);
        }
    } else if ($case === 'mapEmpty') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(string $s): bool => strlen($s) === 0, $strings);
            $sum += count($out);
        }
    } else if ($case === 'mapLong') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (string $s) use ($min): bool { return strlen($s) > $min; }, $strings);
            $sum += count($out);
        }
    } else if ($case === 'mapFit') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(string $s): string => strlen($s) <= $max ? $s : 'long', $strings);
            $sum += count($out);
        }
    } else if ($case === 'mapName') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => strlen($r['name']) != 0, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapDeep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => strlen($r['meta']['code']) > $min, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): bool { return strlen($r['note'] ?? '') >= 4; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSame') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => strlen($r['name']) === strlen($r['meta']['code']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapBound') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => $max >= strlen($r['name']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapFlag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => strlen($r['name']) < 4 ? 0 : $r['id'], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r) use ($min): array { return ['id' => $r['id'], 'ok' => strlen($r['name']) >= $min]; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => $r['active'] && strlen($r['name']) > 0, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapTag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => strlen($r['note'] ?? '') === 0 ? 'none' : $r['note'], $rows);
            $sum += count($out);
        }
    } else if ($case === 'anyLong') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($strings, fn(string $s, int $k): bool => strlen($s) > 12 || $k === 63);
        }
    } else if ($case === 'anyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static function (array $r, int $k): bool { return strlen($r['name']) === 15 && $k > 0; });
        }
    } else if ($case === 'allShort') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($strings, fn(string $s, int $k): bool => $k < 64 && strlen($s) < 16);
        }
    } else if ($case === 'allLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => strlen($r['meta']['code']) < 8 && $k !== 62);
        }
    } else if ($case === 'findLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, fn(array $r, int $k): bool => $k >= 60 && strlen($r['name']) > 0)['id'] ?? 0);
        }
    } else if ($case === 'findMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static function (array $r, int $k): bool { return strlen($r['note'] ?? '') >= 20 || $k === 100; })['id'] ?? 0);
        }
    } else if ($case === 'keyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($strings, fn(string $s, int $k): bool => strlen($s) > 10 && $k > 60) ?? -1);
        }
    } else if ($case === 'keyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($strings, static fn(string $s, int $k): bool => strlen($s) === 90 || $k > 100) ?? -1);
        }
    } else if ($case === 'reduceCount') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (strlen($r['name']) >= $min ? 1 : 0), 0);
        }
    } else if ($case === 'reduceScore') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r): int { return $sum + (strlen($r['meta']['code']) >= 6 ? $r['id'] : 0); }, 0);
        }
    } else if ($case === 'reduceMissing') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (strlen($r['note'] ?? '') === 0 ? 1 : 0), 0);
        }
    } else if ($case === 'reduceDifferent') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + (strlen($r['name']) !== strlen($r['meta']['code']) ? 1 : 0), 0);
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
        'filterSize', 'filterLong', 'filterExact', 'filterNonempty', 'filterShort', 'filterLimit', 'filterRange', 'filterEither',
        'filterName', 'filterOptional', 'filterDeep', 'filterReverse', 'filterEqual', 'filterActive', 'filterSet', 'filterKey',
        'mapEmpty', 'mapLong', 'mapFit', 'mapName', 'mapDeep', 'mapDefault', 'mapSame', 'mapBound',
        'mapFlag', 'mapRecord', 'mapBoth', 'mapTag', 'anyLong', 'anyMiss', 'allShort', 'allLate',
        'findLate', 'findMiss', 'keyLate', 'keyMiss', 'reduceCount', 'reduceScore', 'reduceMissing', 'reduceDifferent',
    ];
    foreach ($cases as $case) {
        lengthCallbacks($case, 128);
        $start = hrtime(true);
        $checksum = lengthCallbacks($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
