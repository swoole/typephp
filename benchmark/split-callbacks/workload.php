<?php
declare(strict_types=1);

function splitCallbacks(string $case, int $n): int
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
    if ($case === 'filterFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => explode(':', $r['path'])[0] === 'user');
            $sum += count($out);
        }
    } else if ($case === 'filterNot') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return explode(':', $r['path'], 2)[0] !== 'post'; });
            $sum += count($out);
        }
    } else if ($case === 'filterHas') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => isset(explode(':', $r['path'])[1]));
            $sum += count($out);
        }
    } else if ($case === 'filterMany') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => isset(explode(':', $r['path'])[2]));
            $sum += count($out);
        }
    } else if ($case === 'filterMissing') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => !isset(explode(':', $r['path'])[2]));
            $sum += count($out);
        }
    } else if ($case === 'filterEmpty') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return empty(explode(':', $r['path'])[1]); });
            $sum += count($out);
        }
    } else if ($case === 'filterValue') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => !empty(explode(':', $r['path'])[1]));
            $sum += count($out);
        }
    } else if ($case === 'filterSecond') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => (explode(':', $r['path'])[1] ?? '') === 'new');
            $sum += count($out);
        }
    } else if ($case === 'filterTail') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => (explode(':', $r['path'], 2)[1] ?? '') !== '');
            $sum += count($out);
        }
    } else if ($case === 'filterNull') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return (explode(':', $r['path'])[2] ?? null) === null; });
            $sum += count($out);
        }
    } else if ($case === 'filterLimit') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => isset(explode(':', $r['path'], -1)[1]));
            $sum += count($out);
        }
    } else if ($case === 'filterWide') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => (explode('::', $r['wide'])[1] ?? '-') === 'new');
            $sum += count($out);
        }
    } else if ($case === 'filterDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => isset(explode(':', $r['note'] ?? '')[1]));
            $sum += count($out);
        }
    } else if ($case === 'filterBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return $r['active'] && !empty(explode(':', $r['path'])[1]); });
            $sum += count($out);
        }
    } else if ($case === 'mapFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): string => explode(':', $r['path'])[0], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapHead') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => explode(':', $r['path'], 2)[0], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSecond') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): string => explode(':', $r['path'])[1] ?? '-', $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapThird') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): mixed { return explode(':', $r['path'])[2] ?? null; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapTail') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): string => explode(':', $r['path'], 2)[1] ?? '', $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapLimit') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => explode(':', $r['path'], -1)[1] ?? '-', $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapWide') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): string => explode('::', $r['wide'], 2)[1] ?? '', $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): string { return explode(':', $r['note'] ?? '')[1] ?? '-'; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapHas') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => isset(explode(':', $r['path'])[1]), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapEmpty') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => empty(explode(':', $r['path'])[1]), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCheck') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): bool => (explode(':', $r['path'])[1] ?? '') === 'new', $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapChosen') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): int { return isset(explode(':', $r['path'])[2]) ? $r['id'] : 0; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => [explode(':', $r['path'])[0], explode(':', $r['path'])[1] ?? '-'], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['id' => $r['id'], 'kind' => explode(':', $r['path'], 2)[0]], $rows);
            $sum += count($out);
        }
    } else if ($case === 'anyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, fn(array $r, int $k): bool => explode(':', $r['path'])[0] === 'end' && $k > 0);
        }
    } else if ($case === 'anyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static function (array $r, int $k): bool { return isset(explode(':', $r['path'])[4]) || $k > 64; });
        }
    } else if ($case === 'allLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, fn(array $r, int $k): bool => explode(':', $r['path'], 2)[0] !== 'end' && $k < 64);
        }
    } else if ($case === 'allFull') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => !isset(explode(':', $r['path'])[4]) && $k < 64);
        }
    } else if ($case === 'findLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, fn(array $r, int $k): bool => (explode(':', $r['path'])[1] ?? '') === 'last' && $k >= 0)['id'] ?? 0);
        }
    } else if ($case === 'keyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static function (array $r, int $k): bool { return (explode('::', $r['wide'])[2] ?? '') === 'bad' || $k > 100; }) ?? -1);
        }
    } else if ($case === 'reduceFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (explode(':', $r['path'])[0] === 'user' ? 1 : 0), 0);
        }
    } else if ($case === 'reduceHas') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + (isset(explode(':', $r['path'])[1]) ? $r['id'] : 0), 0);
        }
    } else if ($case === 'reduceEmpty') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + (empty(explode(':', $r['path'])[1]) ? 1 : 0), 0);
        }
    } else if ($case === 'reduceSecond') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r): int { return $sum + ((explode(':', $r['path'])[1] ?? '') === 'new' ? 1 : 0); }, 0);
        }
    } else if ($case === 'reduceTail') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + ((explode(':', $r['path'], 2)[1] ?? '') !== '' ? $r['id'] : 0), 0);
        }
    } else if ($case === 'reduceWide') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + (isset(explode('::', $r['wide'], -1)[1]) ? 1 : 0), 0);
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
        'filterFirst', 'filterNot', 'filterHas', 'filterMany', 'filterMissing', 'filterEmpty', 'filterValue', 'filterSecond',
        'filterTail', 'filterNull', 'filterLimit', 'filterWide', 'filterDefault', 'filterBoth', 'mapFirst', 'mapHead',
        'mapSecond', 'mapThird', 'mapTail', 'mapLimit', 'mapWide', 'mapOptional', 'mapHas', 'mapEmpty',
        'mapCheck', 'mapChosen', 'mapPair', 'mapRecord', 'anyLate', 'anyMiss', 'allLate', 'allFull',
        'findLate', 'keyMiss', 'reduceFirst', 'reduceHas', 'reduceEmpty', 'reduceSecond', 'reduceTail', 'reduceWide',
    ];
    foreach ($cases as $case) {
        splitCallbacks($case, 128);
        $start = hrtime(true);
        $checksum = splitCallbacks($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
