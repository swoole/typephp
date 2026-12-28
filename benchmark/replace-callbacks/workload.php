<?php
declare(strict_types=1);

function replaceCallbacks(string $case, int $n): int
{
    $rows = [];
    $paths = ['user/new/1', 'post/0', 'other', 'User/Admin', 'post/NEW', '/old/', '', 'user/old/4'];
    $needle = 'old';
    $label = 'new';
    for ($i = 0; $i < 64; ++$i) {
        $path = $i === 63 ? 'end/Last/Item' : $paths[$i % 8];
        $row = [
            'id' => $i + 1, 'active' => $i % 3 !== 0,
            'path' => $path, 'token' => $i % 2 ? 'old' : '/',
            'label' => $i % 3 ? '-' : 'new',
        ];
        if ($i % 3) {
            $row['note'] = $i % 5 ? $path : null;
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'mapPath') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): string => str_replace('/', '-', $r['path']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapClean') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): string { return str_replace('/', '', $r['path']); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapGrow') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): string => str_replace('/', '%2F', $r['path']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapWide') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => str_replace('user/', 'u/', $r['path']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapWords') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): string => str_replace('old', 'new', $r['path']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): string { return str_replace('/', '.', $r['note'] ?? ''); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapField') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): string => str_replace($r['token'], '', $r['path']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapValue') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => str_replace('/', $r['label'], $r['path']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): string => str_replace($r['token'], $r['label'], $r['path']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCapture') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r) use ($needle, $label): string { return str_replace($needle, $label, $r['path']); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRemoveSize') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => strlen(str_replace('/', '', $r['path'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapGrowSize') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => strlen(str_replace('/', '%2F', $r['path'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapFieldSize') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => strlen(str_replace($r['token'], $r['label'], $r['path'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCheck') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): bool { return strlen(str_replace('old', '', $r['path'])) > 5; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => [str_replace('/', '-', $r['path']), str_replace('/', '', $r['path'])], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['id' => $r['id'], 'slug' => str_replace('/', '-', $r['path'])], $rows);
            $sum += count($out);
        }
    } else if ($case === 'filterClean') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => strlen(str_replace('/', '', $r['path'])) > 4);
            $sum += count($out);
        }
    } else if ($case === 'filterShort') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return strlen(str_replace('user/', '', $r['path'])) <= 5; });
            $sum += count($out);
        }
    } else if ($case === 'filterGrow') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => strlen(str_replace('/', '%2F', $r['path'])) >= 10);
            $sum += count($out);
        }
    } else if ($case === 'filterZero') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => strlen(str_replace('other', '', $r['path'])) === 0);
            $sum += count($out);
        }
    } else if ($case === 'filterDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => strlen(str_replace('/', '', $r['note'] ?? '')) !== 0);
            $sum += count($out);
        }
    } else if ($case === 'filterField') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return strlen(str_replace($r['token'], '', $r['path'])) >= 4; });
            $sum += count($out);
        }
    } else if ($case === 'filterValue') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => strlen(str_replace('/', $r['label'], $r['path'])) > 6);
            $sum += count($out);
        }
    } else if ($case === 'filterBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => strlen(str_replace($r['token'], $r['label'], $r['path'])) < 6);
            $sum += count($out);
        }
    } else if ($case === 'filterCapture') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => strlen(str_replace($needle, '', $r['path'])) === 5);
            $sum += count($out);
        }
    } else if ($case === 'filterCompare') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return strlen(str_replace('/', '', $r['path'])) < strlen($r['path']); });
            $sum += count($out);
        }
    } else if ($case === 'filterActive') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => $r['active'] && strlen(str_replace('/', '', $r['path'])) > 3);
            $sum += count($out);
        }
    } else if ($case === 'filterWords') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => 6 < strlen(str_replace('old', 'legacy', $r['path'])));
            $sum += count($out);
        }
    } else if ($case === 'anyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, fn(array $r, int $k): bool => strlen(str_replace('/', '', $r['path'])) > 9 && $k > 0);
        }
    } else if ($case === 'anyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static function (array $r, int $k): bool { return strlen(str_replace('/', '%2F', $r['path'])) > 20 || $k > 64; });
        }
    } else if ($case === 'allLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, fn(array $r, int $k): bool => strlen(str_replace('/', '-', $r['path'])) < 12 && $k < 64);
        }
    } else if ($case === 'allFull') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => strlen(str_replace($r['token'], '', $r['path'])) <= 12 && $k < 64);
        }
    } else if ($case === 'findLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, fn(array $r, int $k): bool => strlen(str_replace('/', '', $r['path'])) === 11 && $k >= 0)['id'] ?? 0);
        }
    } else if ($case === 'keyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static function (array $r, int $k): bool { return strlen(str_replace('old', '', $r['note'] ?? '')) > 12 || $k > 64; }) ?? -1);
        }
    } else if ($case === 'reduceClean') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + strlen(str_replace('/', '', $r['path'])), 0);
        }
    } else if ($case === 'reduceGrow') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + strlen(str_replace('/', '%2F', $r['path'])), 0);
        }
    } else if ($case === 'reduceWide') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + strlen(str_replace('user/', '', $r['path'])), 0);
        }
    } else if ($case === 'reduceBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r): int { return $sum + strlen(str_replace($r['token'], $r['label'], $r['path'])); }, 0);
        }
    } else if ($case === 'reduceCapture') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + strlen(str_replace($needle, $label, $r['path'])), 0);
        }
    } else if ($case === 'reduceMatch') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + (strlen(str_replace('/', '', $r['path'])) > 4 ? $r['id'] : 0), 0);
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
        'mapPath', 'mapClean', 'mapGrow', 'mapWide', 'mapWords', 'mapDefault', 'mapField', 'mapValue',
        'mapBoth', 'mapCapture', 'mapRemoveSize', 'mapGrowSize', 'mapFieldSize', 'mapCheck', 'mapPair', 'mapRecord',
        'filterClean', 'filterShort', 'filterGrow', 'filterZero', 'filterDefault', 'filterField', 'filterValue', 'filterBoth',
        'filterCapture', 'filterCompare', 'filterActive', 'filterWords', 'anyLate', 'anyMiss', 'allLate', 'allFull',
        'findLate', 'keyMiss', 'reduceClean', 'reduceGrow', 'reduceWide', 'reduceBoth', 'reduceCapture', 'reduceMatch',
    ];
    foreach ($cases as $case) {
        replaceCallbacks($case, 128);
        $start = hrtime(true);
        $checksum = replaceCallbacks($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
