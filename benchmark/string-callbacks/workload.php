<?php
declare(strict_types=1);

function stringCallbacks(string $case, int $n): int
{
    $values = [];
    $rows = [];
    $paths = ['api/v1/a.php', 'assets/app.js', 'index.php', 'api/v2/list', 'app.css', 'img/', 'api/v1/', 'blog/post'];
    for ($i = 0; $i < 64; ++$i) {
        $path = $paths[$i % 8];
        $values[] = $path;
        $row = [
            'id' => $i + 1, 'path' => $path, 'label' => $i % 3 ? 'Read more' : 'Home',
            'event' => $i === 61 ? 'err:timeout' : 'http:ok', 'active' => ($i % 5) !== 0,
            'meta' => ['file' => $paths[7 - ($i % 8)]],
        ];
        if ($i % 3) {
            $row['tag'] = $i % 2 ? 'p:vip' : 'public';
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'filterPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => str_starts_with($r['path'], 'api/'));
            $sum += count($out);
        }
    } else if ($case === 'filterSuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => str_ends_with($r['path'], '.php'));
            $sum += count($out);
        }
    } else if ($case === 'filterHas') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => str_contains($r['path'], '/v1/'));
            $sum += count($out);
        }
    } else if ($case === 'filterByte') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => str_contains($r['path'], '.'));
            $sum += count($out);
        }
    } else if ($case === 'filterNoSpace') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => !str_contains($r['label'], ' '));
            $sum += count($out);
        }
    } else if ($case === 'filterOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => str_starts_with($r['tag'] ?? '', 'p:'));
            $sum += count($out);
        }
    } else if ($case === 'filterDeep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => str_ends_with($r['meta']['file'], '.js'));
            $sum += count($out);
        }
    } else if ($case === 'filterMiddle') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => str_contains($r['meta']['file'], 'app'));
            $sum += count($out);
        }
    } else if ($case === 'filterPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => str_starts_with($r['path'], 'api/') && str_ends_with($r['path'], '.php'));
            $sum += count($out);
        }
    } else if ($case === 'filterEither') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => str_ends_with($r['path'], '.js') || str_ends_with($r['path'], '.css'));
            $sum += count($out);
        }
    } else if ($case === 'filterEnabled') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => $r['active'] && str_contains($r['path'], '/'));
            $sum += count($out);
        }
    } else if ($case === 'filterTag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => str_contains($r['tag'] ?? 'none', 'vip'));
            $sum += count($out);
        }
    } else if ($case === 'mapPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => str_starts_with($r['path'], 'api/'), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => str_ends_with($r['path'], '.css'), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapHas') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => str_contains($r['path'], 'v1'), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapByte') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => str_ends_with($r['path'], '/'), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapDeep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => str_starts_with($r['meta']['file'], 'app'), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapOptional') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => str_contains($r['tag'] ?? '', 'vip'), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapChoice') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => str_contains($r['label'], ' ') ? $r['label'] : $r['path'], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapFlag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => str_ends_with($r['path'], '.php') ? 1 : 0, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRoute') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => str_starts_with($r['path'], 'api/') ? 'api' : 'web', $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): bool => str_contains($r['path'], '/') && !str_ends_with($r['path'], '/'), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['id' => $r['id'], 'api' => str_starts_with($r['path'], 'api/')], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapFile') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['path' => $r['path'], 'css' => str_ends_with($r['path'], '.css')], $rows);
            $sum += count($out);
        }
    } else if ($case === 'anyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $key): bool => str_starts_with($r['event'], 'err:'));
        }
    } else if ($case === 'anyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $key): bool => str_contains($r['path'], 'admin'));
        }
    } else if ($case === 'allFull') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $key): bool => !str_contains($r['path'], ' '));
        }
    } else if ($case === 'allLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $key): bool => str_ends_with($r['event'], ':ok'));
        }
    } else if ($case === 'findLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $key): bool => str_contains($r['event'], 'timeout'))['id'] ?? 0);
        }
    } else if ($case === 'findMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $key): bool => str_ends_with($r['path'], '.png'))['id'] ?? 0);
        }
    } else if ($case === 'keyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static fn(array $r, int $key): bool => str_ends_with($r['event'], 'out')) ?? -1);
        }
    } else if ($case === 'keyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static fn(array $r, int $key): bool => str_starts_with($r['path'], 'tmp/')) ?? -1);
        }
    } else if ($case === 'filterValueStart') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($values, static fn(string $v): bool => str_starts_with($v, 'api/'));
            $sum += count($out);
        }
    } else if ($case === 'filterValueEnd') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($values, static fn(string $v): bool => str_ends_with($v, '.js'));
            $sum += count($out);
        }
    } else if ($case === 'filterValuePart') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($values, static fn(string $v): bool => str_contains($v, 'app'));
            $sum += count($out);
        }
    } else if ($case === 'filterValuePair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($values, static fn(string $v): bool => str_contains($v, '/') && !str_starts_with($v, 'api/'));
            $sum += count($out);
        }
    } else if ($case === 'mapValueStart') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): bool => str_starts_with($v, 'api/'), $values);
            $sum += count($out);
        }
    } else if ($case === 'mapValueEnd') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): bool => str_ends_with($v, '.php'), $values);
            $sum += count($out);
        }
    } else if ($case === 'anyValueMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($values, static fn(string $v, int $key): bool => str_contains($v, 'admin'));
        }
    } else if ($case === 'allValuePass') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($values, static fn(string $v, int $key): bool => !str_ends_with($v, '.gif'));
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
        'filterPrefix', 'filterSuffix', 'filterHas', 'filterByte', 'filterNoSpace', 'filterOptional', 'filterDeep', 'filterMiddle',
        'filterPair', 'filterEither', 'filterEnabled', 'filterTag', 'mapPrefix', 'mapSuffix', 'mapHas', 'mapByte',
        'mapDeep', 'mapOptional', 'mapChoice', 'mapFlag', 'mapRoute', 'mapPair', 'mapRecord', 'mapFile',
        'anyLate', 'anyMiss', 'allFull', 'allLate', 'findLate', 'findMiss', 'keyLate', 'keyMiss',
        'filterValueStart', 'filterValueEnd', 'filterValuePart', 'filterValuePair', 'mapValueStart', 'mapValueEnd', 'anyValueMiss', 'allValuePass',
    ];
    foreach ($cases as $case) {
        stringCallbacks($case, 500);
        $start = hrtime(true);
        $checksum = stringCallbacks($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
