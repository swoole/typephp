<?php
declare(strict_types=1);

function searchCallbacks(string $case, int $n): int
{
    $rows = [];
    $paths = ['user/new/1', 'post/0', 'other', 'User/Admin', 'post/NEW', '/old/', '', 'user/old/4'];
    $needle = 'new';
    for ($i = 0; $i < 64; ++$i) {
        $path = $i === 63 ? 'end/Last' : $paths[$i % 8];
        $row = [
            'id' => $i + 1, 'active' => $i % 3 !== 0,
            'path' => $path, 'token' => $i % 2 ? 'old' : 'new', 'prefix' => $i % 3 ? 'user' : 'post',
        ];
        if ($i % 3) {
            $row['note'] = $i % 5 ? $path : null;
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'filterHas') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => strpos($r['path'], 'new') !== false);
            $sum += count($out);
        }
    } else if ($case === 'filterMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return strpos($r['path'], '/') === false; });
            $sum += count($out);
        }
    } else if ($case === 'filterStart') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => strpos($r['path'], 'user') === 0);
            $sum += count($out);
        }
    } else if ($case === 'filterSkip') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => strpos($r['path'], 'post') !== 0);
            $sum += count($out);
        }
    } else if ($case === 'filterIHas') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => stripos($r['path'], 'new') !== false);
            $sum += count($out);
        }
    } else if ($case === 'filterIStart') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return stripos($r['path'], 'user') === 0; });
            $sum += count($out);
        }
    } else if ($case === 'filterLast') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => strrpos($r['path'], '/') !== false);
            $sum += count($out);
        }
    } else if ($case === 'filterStr') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => strstr($r['path'], 'old') !== false);
            $sum += count($out);
        }
    } else if ($case === 'filterDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => strpos($r['note'] ?? '', 'user') === 0);
            $sum += count($out);
        }
    } else if ($case === 'filterField') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return strpos($r['path'], $r['token']) !== false; });
            $sum += count($out);
        }
    } else if ($case === 'filterPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => stripos($r['path'], $r['prefix']) === 0);
            $sum += count($out);
        }
    } else if ($case === 'filterCapture') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => stripos($r['path'], $needle) !== false);
            $sum += count($out);
        }
    } else if ($case === 'filterBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => $r['active'] && strpos($r['path'], '/') !== false);
            $sum += count($out);
        }
    } else if ($case === 'filterEither') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return strpos($r['path'], 'new') !== false || stripos($r['path'], 'admin') !== false; });
            $sum += count($out);
        }
    } else if ($case === 'mapFound') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => false !== strpos($r['path'], 'old'), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => stripos($r['path'], 'user') === false, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapStart') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => 0 === strpos($r['path'], 'user'), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapNotStart') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): bool { return stripos($r['path'], 'post') !== 0; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapLast') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => strrpos($r['path'], '/') === false, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapStr') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => strstr($r['path'], 'old') === false, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapField') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => stripos($r['path'], $r['token']) !== false, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapContains') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): bool { return str_contains($r['path'], $r['token']); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCapture') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => strpos($r['path'], $needle) !== false, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapChosen') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => strpos($r['path'], 'post') === 0 ? $r['id'] : 0, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => [strpos($r['path'], '/') !== false, stripos($r['path'], 'user') === 0], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): array { return ['id' => $r['id'], 'new' => stripos($r['path'], 'new') !== false]; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'anyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, fn(array $r, int $k): bool => strpos($r['path'], 'end/') === 0 && $k > 0);
        }
    } else if ($case === 'anyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $k): bool => stripos($r['path'], 'missing') !== false || $k > 64);
        }
    } else if ($case === 'allLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, fn(array $r, int $k): bool => stripos($r['path'], 'last') === false && $k < 64);
        }
    } else if ($case === 'allFull') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static function (array $r, int $k): bool { return strpos($r['path'], 'bad') !== 0 && $k < 64; });
        }
    } else if ($case === 'findLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, fn(array $r, int $k): bool => strstr($r['path'], 'Last') !== false && $k >= 0)['id'] ?? 0);
        }
    } else if ($case === 'findMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $k): bool => strrpos($r['path'], 'bad') !== false || $k > 64)['id'] ?? 0);
        }
    } else if ($case === 'keyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, fn(array $r, int $k): bool => stripos($r['path'], 'END') === 0 && $k > 0) ?? -1);
        }
    } else if ($case === 'keyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static function (array $r, int $k): bool { return strpos($r['note'] ?? '', 'missing') !== false || $k > 64; }) ?? -1);
        }
    } else if ($case === 'reduceHas') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (strpos($r['path'], '/') !== false ? 1 : 0), 0);
        }
    } else if ($case === 'reduceStart') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + (stripos($r['path'], 'user') === 0 ? $r['id'] : 0), 0);
        }
    } else if ($case === 'reduceMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (strrpos($r['path'], '/') === false ? 1 : 0), 0);
        }
    } else if ($case === 'reduceField') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r): int { return $sum + (strpos($r['path'], $r['token']) !== false ? 1 : 0); }, 0);
        }
    } else if ($case === 'reduceCapture') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (stripos($r['path'], $needle) !== false ? $r['id'] : 0), 0);
        }
    } else if ($case === 'reduceStr') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + (strstr($r['path'], 'old') !== false ? $r['id'] : 0), 0);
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
        'filterHas', 'filterMiss', 'filterStart', 'filterSkip', 'filterIHas', 'filterIStart', 'filterLast', 'filterStr',
        'filterDefault', 'filterField', 'filterPrefix', 'filterCapture', 'filterBoth', 'filterEither', 'mapFound', 'mapMiss',
        'mapStart', 'mapNotStart', 'mapLast', 'mapStr', 'mapField', 'mapContains', 'mapCapture', 'mapChosen',
        'mapPair', 'mapRecord', 'anyLate', 'anyMiss', 'allLate', 'allFull', 'findLate', 'findMiss',
        'keyLate', 'keyMiss', 'reduceHas', 'reduceStart', 'reduceMiss', 'reduceField', 'reduceCapture', 'reduceStr',
    ];
    foreach ($cases as $case) {
        searchCallbacks($case, 128);
        $start = hrtime(true);
        $checksum = searchCallbacks($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
