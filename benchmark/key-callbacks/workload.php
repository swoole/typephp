<?php
declare(strict_types=1);

function keyCallbacks(string $case, int $n): int
{
    $rows = [];
    $allowed = [];
    $names = ['tag' => null, 'label' => 1];
    $field = 'tag';
    $slot = 2;
    for ($i = 0; $i < 64; ++$i) {
        $meta = [];
        if ($i % 2) {
            $meta[2] = null;
            $allowed[$i] = null;
        }
        if ($i % 3) {
            $meta['02'] = false;
        }
        if ($i % 5) {
            $meta['x'] = 0;
        }
        $row = [
            'id' => $i + 1, 'field' => $i % 3 ? 'tag' : 'id', 'active' => $i % 2 === 0,
            'pos' => $i % 4, 'meta' => $meta,
        ];
        if ($i % 4) {
            $row['tag'] = $i % 2 ? 'label' : null;
        }
        if ($i % 3) {
            $row['extra'] = $i % 7 ? $meta : null;
        }
        if ($i === 63) {
            $row['last'] = null;
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'filterTag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => array_key_exists('tag', $r));
            $sum += count($out);
        }
    } else if ($case === 'filterAlias') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return key_exists('tag', $r); });
            $sum += count($out);
        }
    } else if ($case === 'filterMissing') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => !array_key_exists('tag', $r));
            $sum += count($out);
        }
    } else if ($case === 'filterNull') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => array_key_exists('tag', $r) && !isset($r['tag']));
            $sum += count($out);
        }
    } else if ($case === 'filterInt') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => array_key_exists(2, $r['meta']));
            $sum += count($out);
        }
    } else if ($case === 'filterNum') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return key_exists('2', $r['meta']); });
            $sum += count($out);
        }
    } else if ($case === 'filterZero') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => array_key_exists('02', $r['meta']));
            $sum += count($out);
        }
    } else if ($case === 'filterNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => array_key_exists('x', $r['meta']));
            $sum += count($out);
        }
    } else if ($case === 'filterMaybe') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => array_key_exists('x', $r['extra'] ?? []));
            $sum += count($out);
        }
    } else if ($case === 'filterBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return $r['active'] && array_key_exists('tag', $r); });
            $sum += count($out);
        }
    } else if ($case === 'filterDynamic') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => array_key_exists($r['field'], $r));
            $sum += count($out);
        }
    } else if ($case === 'filterSet') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => array_key_exists($r['id'], $allowed));
            $sum += count($out);
        }
    } else if ($case === 'filterCaptured') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => array_key_exists($field, $r));
            $sum += count($out);
        }
    } else if ($case === 'filterSlot') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r) use ($slot): bool { return array_key_exists($slot, $r['meta']); });
            $sum += count($out);
        }
    } else if ($case === 'mapTag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => array_key_exists('tag', $r), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapAlias') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => key_exists('x', $r['meta']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => key_exists('x', $r['extra'] ?? []), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCode') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): bool { return array_key_exists('02', $r['meta']); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSelected') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => array_key_exists('tag', $r) ? $r['id'] : 0, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => array_key_exists($field, $r) ? 1 : 0, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => [array_key_exists('tag', $r), isset($r['tag'])], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): array { return ['id' => $r['id'], 'found' => array_key_exists('tag', $r)]; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapInt') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => array_key_exists($r['pos'], $r['meta']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCaptured') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => key_exists($r['field'], $names), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapOptionalKey') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => array_key_exists($r['tag'] ?? 'none', $names), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): bool { return array_key_exists('tag', $r) || array_key_exists('x', $r['meta']); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'anyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, fn(array $r, int $k): bool => array_key_exists('last', $r) && $k > 0);
        }
    } else if ($case === 'anyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $k): bool => array_key_exists('absent', $r['meta']) || $k > 100);
        }
    } else if ($case === 'allFull') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, fn(array $r, int $k): bool => array_key_exists('id', $r) && $k < 64);
        }
    } else if ($case === 'allLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static function (array $r, int $k): bool { return !key_exists('last', $r) && $k < 64; });
        }
    } else if ($case === 'findLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, fn(array $r, int $k): bool => array_key_exists($k, $allowed) && array_key_exists('last', $r))['id'] ?? 0);
        }
    } else if ($case === 'findMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $k): bool => array_key_exists('bad', $r['extra'] ?? []) && $k >= 0)['id'] ?? 0);
        }
    } else if ($case === 'keyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, fn(array $r, int $k): bool => array_key_exists($k, $allowed) && $r['id'] > 61) ?? -1);
        }
    } else if ($case === 'keyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static function (array $r, int $k): bool { return array_key_exists('missing', $r) || $k > 100; }) ?? -1);
        }
    } else if ($case === 'reduceTag') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (array_key_exists('tag', $r) ? 1 : 0), 0);
        }
    } else if ($case === 'reduceValue') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + (key_exists('x', $r['meta']) ? $r['id'] : 0), 0);
        }
    } else if ($case === 'reduceNull') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (array_key_exists('tag', $r) && !isset($r['tag']) ? 1 : 0), 0);
        }
    } else if ($case === 'reduceMatch') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r): int { return $sum + (array_key_exists($r['field'], $r) ? 1 : 0); }, 0);
        }
    } else if ($case === 'reduceAllowed') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (array_key_exists($r['id'], $allowed) ? $r['id'] : 0), 0);
        }
    } else if ($case === 'reduceOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + (array_key_exists('x', $r['extra'] ?? []) ? 1 : 0), 0);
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
        'filterTag', 'filterAlias', 'filterMissing', 'filterNull', 'filterInt', 'filterNum', 'filterZero', 'filterNested',
        'filterMaybe', 'filterBoth', 'filterDynamic', 'filterSet', 'filterCaptured', 'filterSlot', 'mapTag', 'mapAlias',
        'mapOptional', 'mapCode', 'mapSelected', 'mapDefault', 'mapPair', 'mapRecord', 'mapInt', 'mapCaptured',
        'mapOptionalKey', 'mapBoth', 'anyLate', 'anyMiss', 'allFull', 'allLate', 'findLate', 'findMiss',
        'keyLate', 'keyMiss', 'reduceTag', 'reduceValue', 'reduceNull', 'reduceMatch', 'reduceAllowed', 'reduceOptional',
    ];
    foreach ($cases as $case) {
        keyCallbacks($case, 128);
        $start = hrtime(true);
        $checksum = keyCallbacks($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
