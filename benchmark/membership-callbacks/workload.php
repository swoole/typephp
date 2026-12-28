<?php
declare(strict_types=1);

function membershipCallbacks(string $case, int $n): int
{
    $rows = [];
    $ids = [3, 6, 9, 12, 15, 21, 33, 42, 51, 60];
    $last = [63, 64];
    $codes = ['active', 'ok', 'review'];
    $numbers = ['2', '4', '6'];
    $mixed = ['ok', false, 6, '4', null, 'active', 23];
    $many = range(16, 47);
    $states = ['active', 'ok', 'new', 'review', 'blocked', 'done'];
    for ($i = 0; $i < 64; ++$i) {
        $code = $states[$i % 6];
        $tags = ['base', $i % 3 ? 'tag' : 'alt', $i % 2 ? $code : 'ok'];
        $row = [
            'id' => $i + 1, 'code' => $code, 'active' => $i % 2 === 0,
            'tags' => $tags, 'groups' => [$i % 7, $i % 4, $i % 5],
            'num' => $i % 3 ? '0' . ($i % 8) : (string) ($i % 8),
        ];
        if ($i % 4) {
            $row['status'] = $i % 5 ? $code : null;
        }
        if ($i % 3) {
            $row['extra'] = $i % 7 ? $tags : null;
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'filterId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => in_array($r['id'], $ids, true));
            $sum += count($out);
        }
    } else if ($case === 'filterMissing') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r) use ($ids): bool { return !in_array($r['id'], $ids, true); });
            $sum += count($out);
        }
    } else if ($case === 'filterLoose') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => in_array($r['id'], $ids));
            $sum += count($out);
        }
    } else if ($case === 'filterCode') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => in_array($r['code'], $codes, true));
            $sum += count($out);
        }
    } else if ($case === 'filterNumeric') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => in_array($r['num'], $numbers, false));
            $sum += count($out);
        }
    } else if ($case === 'filterZero') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r) use ($numbers): bool { return in_array($r['num'], $numbers, true); });
            $sum += count($out);
        }
    } else if ($case === 'filterMixed') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => in_array($r['id'], $mixed, true));
            $sum += count($out);
        }
    } else if ($case === 'filterTag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => in_array('tag', $r['tags'], true));
            $sum += count($out);
        }
    } else if ($case === 'filterGroup') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => in_array(2, $r['groups'], true));
            $sum += count($out);
        }
    } else if ($case === 'filterDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return in_array('tag', $r['extra'] ?? [], true); });
            $sum += count($out);
        }
    } else if ($case === 'filterValue') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => in_array($r['code'], $r['tags'], true));
            $sum += count($out);
        }
    } else if ($case === 'filterActive') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => $r['active'] && in_array($r['code'], $codes, true));
            $sum += count($out);
        }
    } else if ($case === 'filterEither') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => in_array($r['code'], $codes, true) || in_array($r['id'], $ids, true));
            $sum += count($out);
        }
    } else if ($case === 'filterOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r) use ($codes): bool { return in_array($r['status'] ?? 'new', $codes, true); });
            $sum += count($out);
        }
    } else if ($case === 'mapId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => in_array($r['id'], $ids, true), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCode') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => in_array($r['code'], $codes, true), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapLoose') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => in_array($r['code'], $codes), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapMixed') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r) use ($mixed): bool { return in_array($r['code'], $mixed, true); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => in_array($r['code'], $r['tags'], true), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => in_array(5, $r['groups'], true) ? 1 : 0, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => in_array('tag', $r['extra'] ?? [], true), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapStatus') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r) use ($codes): bool { return in_array($r['status'] ?? 'new', $codes, true); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSelected') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => in_array($r['code'], $codes, true) ? $r['id'] : 0, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => [in_array($r['id'], $ids, true), in_array($r['code'], $codes, true)], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => ['id' => $r['id'], 'ok' => in_array('tag', $r['tags'], true)], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapLong') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r) use ($many): bool { return in_array($r['id'], $many, true); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'anyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, fn(array $r, int $k): bool => in_array($r['id'], $last, true) && $k > 0);
        }
    } else if ($case === 'anyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $k): bool => in_array('absent', $r['tags'], true) || $k > 64);
        }
    } else if ($case === 'allLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, fn(array $r, int $k): bool => !in_array($r['id'], $last, true) && $k < 64);
        }
    } else if ($case === 'allFull') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static function (array $r, int $k): bool { return in_array('base', $r['tags'], true) && $k >= 0; });
        }
    } else if ($case === 'findLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, fn(array $r, int $k): bool => in_array($k, $last, true) || $r['id'] > 63)['id'] ?? 0);
        }
    } else if ($case === 'findMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $k): bool => in_array(100, $r['groups'], true) || $k > 100)['id'] ?? 0);
        }
    } else if ($case === 'keyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, fn(array $r, int $k): bool => in_array('bad', $r['extra'] ?? [], true) && $k >= 0) ?? -1);
        }
    } else if ($case === 'keyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static function (array $r, int $k) use ($ids): bool { return in_array($k, $ids, true) && $r['id'] > 58; }) ?? -1);
        }
    } else if ($case === 'reduceCount') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (in_array($r['id'], $ids, true) ? 1 : 0), 0);
        }
    } else if ($case === 'reduceValue') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + (in_array($r['code'], $codes, true) ? $r['id'] : 0), 0);
        }
    } else if ($case === 'reduceTag') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (in_array('tag', $r['tags'], true) ? 1 : 0), 0);
        }
    } else if ($case === 'reduceOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r): int { return $sum + (in_array('tag', $r['extra'] ?? [], true) ? $r['id'] : 0); }, 0);
        }
    } else if ($case === 'reduceLoose') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (in_array($r['num'], $numbers) ? 1 : 0), 0);
        }
    } else if ($case === 'reduceBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + ($r['active'] && in_array($r['code'], $codes, true) ? $r['id'] : 0), 0);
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
        'filterId', 'filterMissing', 'filterLoose', 'filterCode', 'filterNumeric', 'filterZero', 'filterMixed', 'filterTag',
        'filterGroup', 'filterDefault', 'filterValue', 'filterActive', 'filterEither', 'filterOptional', 'mapId', 'mapCode',
        'mapLoose', 'mapMixed', 'mapNested', 'mapDefault', 'mapOptional', 'mapStatus', 'mapSelected', 'mapPair',
        'mapRecord', 'mapLong', 'anyLate', 'anyMiss', 'allLate', 'allFull', 'findLate', 'findMiss',
        'keyMiss', 'keyLate', 'reduceCount', 'reduceValue', 'reduceTag', 'reduceOptional', 'reduceLoose', 'reduceBoth',
    ];
    foreach ($cases as $case) {
        membershipCallbacks($case, 128);
        $start = hrtime(true);
        $checksum = membershipCallbacks($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
