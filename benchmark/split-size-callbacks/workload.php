<?php
declare(strict_types=1);

function splitSizeCallbacks(string $case, int $n): int
{
    $rows = [];
    $paths = ['user:new:1', 'post:0', 'other', 'user::2', 'post:new', ':old:', '', 'user:old:4'];
    for ($i = 0; $i < 64; ++$i) {
        $path = $i === 63 ? 'end:last' : $paths[$i % 8];
        $row = [
            'id' => $i + 1, 'active' => $i % 3 !== 0,
            'path' => $path, 'wide' => str_replace(':', '::', $path),
        ];
        if ($i % 3) {
            $row['note'] = $i % 5 ? $path : null;
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'filterCount') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => count(explode(':', $r['path'])) > 1);
            $sum += count($out);
        }
    } else if ($case === 'filterFew') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return count(explode(':', $r['path'])) <= 2; });
            $sum += count($out);
        }
    } else if ($case === 'filterExact') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => sizeof(explode(':', $r['path'])) === 3);
            $sum += count($out);
        }
    } else if ($case === 'filterWide') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => count(explode('::', $r['wide'])) !== 2);
            $sum += count($out);
        }
    } else if ($case === 'filterLimit') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => count(explode(':', $r['path'], 2)) === 2);
            $sum += count($out);
        }
    } else if ($case === 'filterDrop') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return count(explode(':', $r['path'], -1)) >= 1; });
            $sum += count($out);
        }
    } else if ($case === 'filterFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => strlen(explode(':', $r['path'])[0]) === 4);
            $sum += count($out);
        }
    } else if ($case === 'filterSecond') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => strlen(explode(':', $r['path'])[1] ?? '') > 0);
            $sum += count($out);
        }
    } else if ($case === 'filterTail') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => strlen(explode(':', $r['path'], 2)[1] ?? '') > 3);
            $sum += count($out);
        }
    } else if ($case === 'filterMissing') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return strlen(explode(':', $r['path'])[2] ?? '-') === 1; });
            $sum += count($out);
        }
    } else if ($case === 'filterDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => count(explode(':', $r['note'] ?? '')) > 1);
            $sum += count($out);
        }
    } else if ($case === 'filterOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => strlen(explode(':', $r['note'] ?? '')[1] ?? '') >= 2);
            $sum += count($out);
        }
    } else if ($case === 'filterBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => $r['active'] && count(explode(':', $r['path'])) === 2);
            $sum += count($out);
        }
    } else if ($case === 'filterCompare') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return strlen(explode(':', $r['path'])[0]) > strlen(explode(':', $r['path'])[1] ?? ''); });
            $sum += count($out);
        }
    } else if ($case === 'mapCount') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => count(explode(':', $r['path'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapLimited') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => sizeof(explode(':', $r['path'], 2)), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapWide') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => count(explode('::', $r['wide'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapDrop') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return count(explode(':', $r['path'], -1)); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => count(explode(':', $r['note'] ?? '')), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => strlen(explode(':', $r['path'])[0]), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSecond') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => strlen(explode(':', $r['path'])[1] ?? '-'), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapTail') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return strlen(explode(':', $r['path'], 2)[1] ?? ''); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSpan') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => strlen(explode('::', $r['wide'], 2)[1] ?? ''), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapThird') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => strlen(explode(':', $r['path'], -1)[1] ?? ''), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCheck') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => count(explode(':', $r['path'])) > 1, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapChosen') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return strlen(explode(':', $r['path'])[1] ?? '') > 0 ? $r['id'] : 0; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => [count(explode(':', $r['path'])), strlen(explode(':', $r['path'])[0])], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['id' => $r['id'], 'size' => count(explode(':', $r['path']))], $rows);
            $sum += count($out);
        }
    } else if ($case === 'anyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, fn(array $r, int $k): bool => strlen(explode(':', $r['path'])[1] ?? '') === 4 && $k > 0);
        }
    } else if ($case === 'anyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static function (array $r, int $k): bool { return count(explode(':', $r['path'])) > 3 || $k > 64; });
        }
    } else if ($case === 'allLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, fn(array $r, int $k): bool => strlen(explode(':', $r['path'])[1] ?? '') < 4 && $k < 64);
        }
    } else if ($case === 'allFull') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => count(explode('::', $r['wide'])) <= 3 && $k < 64);
        }
    } else if ($case === 'findLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, fn(array $r, int $k): bool => strlen(explode('::', $r['wide'])[1] ?? '') >= 4 && $k >= 0)['id'] ?? 0);
        }
    } else if ($case === 'keyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static function (array $r, int $k): bool { return count(explode(':', $r['path'], -1)) >= 3 || $k > 100; }) ?? -1);
        }
    } else if ($case === 'reduceCount') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + count(explode(':', $r['path'])), 0);
        }
    } else if ($case === 'reduceSize') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + sizeof(explode('::', $r['wide'], 2)), 0);
        }
    } else if ($case === 'reduceFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + strlen(explode(':', $r['path'])[0]), 0);
        }
    } else if ($case === 'reduceSecond') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r): int { return $sum + strlen(explode(':', $r['path'])[1] ?? ''); }, 0);
        }
    } else if ($case === 'reduceTail') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + strlen(explode(':', $r['path'], 2)[1] ?? ''), 0);
        }
    } else if ($case === 'reduceMatch') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + (count(explode(':', $r['path'])) >= 2 ? $r['id'] : 0), 0);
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
        'filterCount', 'filterFew', 'filterExact', 'filterWide', 'filterLimit', 'filterDrop', 'filterFirst', 'filterSecond',
        'filterTail', 'filterMissing', 'filterDefault', 'filterOptional', 'filterBoth', 'filterCompare', 'mapCount', 'mapLimited',
        'mapWide', 'mapDrop', 'mapOptional', 'mapFirst', 'mapSecond', 'mapTail', 'mapSpan', 'mapThird',
        'mapCheck', 'mapChosen', 'mapPair', 'mapRecord', 'anyLate', 'anyMiss', 'allLate', 'allFull',
        'findLate', 'keyMiss', 'reduceCount', 'reduceSize', 'reduceFirst', 'reduceSecond', 'reduceTail', 'reduceMatch',
    ];
    foreach ($cases as $case) {
        splitSizeCallbacks($case, 128);
        $start = hrtime(true);
        $checksum = splitSizeCallbacks($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
