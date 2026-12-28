<?php
declare(strict_types=1);

function stringMetrics(string $case, int $n): int
{
    $rows = [];
    $paths = ['user/new/1', 'post/0', 'other', 'User/Admin', 'post/NEW', '/old/', '', 'user/old/4'];
    $needle = 'old';
    $label = 'post/NEW';
    for ($i = 0; $i < 64; ++$i) {
        $path = $i === 63 ? 'end/Last' : $paths[$i % 8];
        $row = [
            'id' => $i + 1, 'active' => $i % 3 !== 0,
            'path' => $path, 'token' => $i % 2 ? 'old' : '/',
            'label' => $i % 3 ? 'user/admin' : 'post/0',
        ];
        if ($i % 3) {
            $row['note'] = $i % 5 ? $path : null;
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'filterMany') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => substr_count($r['path'], '/') > 1);
            $sum += count($out);
        }
    } else if ($case === 'filterNone') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return substr_count($r['path'], 'old') === 0; });
            $sum += count($out);
        }
    } else if ($case === 'filterField') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => substr_count($r['path'], $r['token']) > 0);
            $sum += count($out);
        }
    } else if ($case === 'filterCapture') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => substr_count($r['path'], $needle) !== 0);
            $sum += count($out);
        }
    } else if ($case === 'filterDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => substr_count($r['note'] ?? '', '/') >= 1);
            $sum += count($out);
        }
    } else if ($case === 'filterEqual') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return strcmp($r['path'], 'post/0') === 0; });
            $sum += count($out);
        }
    } else if ($case === 'filterNot') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => strcasecmp($r['path'], 'USER/ADMIN') !== 0);
            $sum += count($out);
        }
    } else if ($case === 'filterLess') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => strcmp($r['path'], 'post') < 0);
            $sum += count($out);
        }
    } else if ($case === 'filterAfter') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => 0 < strcasecmp($r['path'], $label));
            $sum += count($out);
        }
    } else if ($case === 'filterSame') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return strcasecmp($r['path'], $r['label']) === 0; });
            $sum += count($out);
        }
    } else if ($case === 'filterOrder') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => strcmp($r['path'], $r['label']) >= 0);
            $sum += count($out);
        }
    } else if ($case === 'filterBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => $r['active'] && substr_count($r['path'], '/') === 1);
            $sum += count($out);
        }
    } else if ($case === 'filterCompare') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => substr_count($r['path'], '/') > substr_count($r['path'], 'old'));
            $sum += count($out);
        }
    } else if ($case === 'filterMixed') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return strlen($r['path']) > substr_count($r['path'], '/'); });
            $sum += count($out);
        }
    } else if ($case === 'mapCount') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => substr_count($r['path'], '/'), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapWide') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => substr_count($r['path'], 'old'), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapField') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => substr_count($r['path'], $r['token']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCapture') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r) use ($needle): int { return substr_count($r['path'], $needle); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => substr_count($r['note'] ?? '', '/'), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCmp') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => strcmp($r['path'], 'post/0'), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCase') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => strcasecmp($r['path'], $label), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapOrder') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return strcmp($r['path'], $r['label']); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCheck') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => substr_count($r['path'], '/') === 2, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSame') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => 0 === strcasecmp($r['path'], $r['label']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapAdd') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => 1 + substr_count($r['path'], '/'), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapChosen') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return strcmp($r['path'], 'post') < 0 ? $r['id'] : 0; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => [substr_count($r['path'], '/'), substr_count($r['path'], 'old')], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['id' => $r['id'], 'depth' => substr_count($r['path'], '/') + 1], $rows);
            $sum += count($out);
        }
    } else if ($case === 'anyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, fn(array $r, int $k): bool => substr_count($r['path'], 'Last') > 0 && $k > 0);
        }
    } else if ($case === 'anyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static function (array $r, int $k): bool { return substr_count($r['path'], '/') > 2 || $k > 64; });
        }
    } else if ($case === 'allLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, fn(array $r, int $k): bool => strcasecmp($r['path'], 'END/LAST') !== 0 && $k < 64);
        }
    } else if ($case === 'allFull') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => strcmp($r['path'], 'zz') < 0 && $k < 64);
        }
    } else if ($case === 'findLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, fn(array $r, int $k): bool => strcmp($r['path'], 'end/Last') === 0 && $k >= 0)['id'] ?? 0);
        }
    } else if ($case === 'keyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static function (array $r, int $k): bool { return substr_count($r['note'] ?? '', 'missing') !== 0 || $k > 64; }) ?? -1);
        }
    } else if ($case === 'reduceCount') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + substr_count($r['path'], '/'), 0);
        }
    } else if ($case === 'reduceField') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + substr_count($r['path'], $r['token']), 0);
        }
    } else if ($case === 'reduceCapture') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + substr_count($r['path'], $needle), 0);
        }
    } else if ($case === 'reduceMany') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r): int { return $sum + (substr_count($r['path'], '/') > 1 ? $r['id'] : 0); }, 0);
        }
    } else if ($case === 'reduceSame') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (strcasecmp($r['path'], $r['label']) === 0 ? 1 : 0), 0);
        }
    } else if ($case === 'reduceOrder') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + (strcmp($r['path'], $label) < 0 ? $r['id'] : 0), 0);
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
        'filterMany', 'filterNone', 'filterField', 'filterCapture', 'filterDefault', 'filterEqual', 'filterNot', 'filterLess',
        'filterAfter', 'filterSame', 'filterOrder', 'filterBoth', 'filterCompare', 'filterMixed', 'mapCount', 'mapWide',
        'mapField', 'mapCapture', 'mapOptional', 'mapCmp', 'mapCase', 'mapOrder', 'mapCheck', 'mapSame',
        'mapAdd', 'mapChosen', 'mapPair', 'mapRecord', 'anyLate', 'anyMiss', 'allLate', 'allFull',
        'findLate', 'keyMiss', 'reduceCount', 'reduceField', 'reduceCapture', 'reduceMany', 'reduceSame', 'reduceOrder',
    ];
    foreach ($cases as $case) {
        stringMetrics($case, 128);
        $start = hrtime(true);
        $checksum = stringMetrics($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
