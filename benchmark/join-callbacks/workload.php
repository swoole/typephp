<?php
declare(strict_types=1);

function joinCallbacks(string $case, int $n): int
{
    $rows = [];
    $sets = [['user', 'new', '1'], ['post', '0'], ['other'], ['a', '', 'b'], ['post', 'NEW'], [], [''], ['x', 'y', 'z']];
    $glue = ', ';
    for ($i = 0; $i < 64; ++$i) {
        $tags = $i === 63 ? ['final', 'long', 'item'] : $sets[$i % 8];
        $row = [
            'id' => $i + 1, 'active' => $i % 3 !== 0,
            'tags' => $tags, 'meta' => ['tags' => $tags],
            'ids' => [$i, $i + 1, $i + 2], 'sep' => $i % 3 ? '/' : '::',
        ];
        if ($i % 3) {
            $row['labels'] = $i % 5 ? $tags : null;
        }
        $rows[] = $row;
    }
    $sum = 0;
    $out = [];
    if ($case === 'mapTags') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): string => implode(',', $r['tags']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapAlias') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): string { return join(':', $r['tags']); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapBare') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): string => implode($r['tags']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapWide') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => implode(' / ', $r['tags']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): string => implode('/', $r['meta']['tags']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): string { return implode(',', $r['labels'] ?? []); }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapField') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): string => implode($r['sep'], $r['tags']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCapture') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): string => join($glue, $r['tags']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapIds') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): string => implode(',', $r['ids']), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapChosen') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): string { return $r['active'] ? implode('-', $r['tags']) : ''; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapSize') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => strlen(implode(',', $r['tags'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapWideSize') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): int => strlen(join('::', $r['tags'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapFieldSize') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): int => strlen(implode($r['sep'], $r['tags'])), $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapCheck') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static function (array $r): bool { return strlen(implode($r['tags'])) > 4; }, $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapPair') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(fn(array $r): array => [implode('/', $r['tags']), implode(',', $r['ids'])], $rows);
            $sum += count($out);
        }
    } else if ($case === 'mapRecord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(array $r): array => ['id' => $r['id'], 'label' => implode(' ', $r['tags'])], $rows);
            $sum += count($out);
        }
    } else if ($case === 'filterLong') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => strlen(implode(',', $r['tags'])) > 5);
            $sum += count($out);
        }
    } else if ($case === 'filterBare') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return strlen(implode($r['tags'])) === 0; });
            $sum += count($out);
        }
    } else if ($case === 'filterShort') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => strlen(join('-', $r['tags'])) <= 4);
            $sum += count($out);
        }
    } else if ($case === 'filterWide') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => strlen(implode(' / ', $r['tags'])) >= 8);
            $sum += count($out);
        }
    } else if ($case === 'filterField') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => strlen(implode($r['sep'], $r['tags'])) > 6);
            $sum += count($out);
        }
    } else if ($case === 'filterCapture') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r) use ($glue): bool { return strlen(implode($glue, $r['tags'])) < 7; });
            $sum += count($out);
        }
    } else if ($case === 'filterDefault') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => strlen(implode(',', $r['labels'] ?? [])) !== 0);
            $sum += count($out);
        }
    } else if ($case === 'filterNested') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => strlen(implode('/', $r['meta']['tags'])) === 5);
            $sum += count($out);
        }
    } else if ($case === 'filterIds') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => strlen(implode(',', $r['ids'])) >= 8);
            $sum += count($out);
        }
    } else if ($case === 'filterCompare') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static function (array $r): bool { return strlen(implode('-', $r['tags'])) > count($r['tags']); });
            $sum += count($out);
        }
    } else if ($case === 'filterBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, fn(array $r): bool => $r['active'] && strlen(join(':', $r['tags'])) > 3);
            $sum += count($out);
        }
    } else if ($case === 'filterMulti') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => strlen(implode(',', $r['tags'])) > strlen(implode($r['tags'])));
            $sum += count($out);
        }
    } else if ($case === 'anyLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, fn(array $r, int $k): bool => strlen(implode('/', $r['tags'])) > 10 && $k > 0);
        }
    } else if ($case === 'anyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static function (array $r, int $k) use ($glue): bool { return strlen(join($glue, $r['tags'])) > 20 || $k > 64; });
        }
    } else if ($case === 'allLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, fn(array $r, int $k): bool => strlen(implode($r['tags'])) < 12 && $k < 64);
        }
    } else if ($case === 'allFull') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => strlen(implode($r['sep'], $r['tags'])) <= 20 && $k < 64);
        }
    } else if ($case === 'findLate') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, fn(array $r, int $k): bool => strlen(join('/', $r['tags'])) === 15 && $k >= 0)['id'] ?? 0);
        }
    } else if ($case === 'keyMiss') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static function (array $r, int $k): bool { return strlen(implode(',', $r['labels'] ?? [])) > 19 || $k > 64; }) ?? -1);
        }
    } else if ($case === 'reduceTags') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + strlen(implode(',', $r['tags'])), 0);
        }
    } else if ($case === 'reduceBare') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + strlen(implode($r['tags'])), 0);
        }
    } else if ($case === 'reduceField') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + strlen(implode($r['sep'], $r['tags'])), 0);
        }
    } else if ($case === 'reduceCapture') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static function (int $sum, array $r) use ($glue): int { return $sum + strlen(join($glue, $r['tags'])); }, 0);
        }
    } else if ($case === 'reduceIds') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, fn(int $sum, array $r): int => $sum + strlen(implode(',', $r['ids'])), 0);
        }
    } else if ($case === 'reduceMatch') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += array_reduce($rows, static fn(int $sum, array $r): int => $sum + (strlen(implode('/', $r['tags'])) > 4 ? $r['id'] : 0), 0);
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
        'mapTags', 'mapAlias', 'mapBare', 'mapWide', 'mapNested', 'mapDefault', 'mapField', 'mapCapture',
        'mapIds', 'mapChosen', 'mapSize', 'mapWideSize', 'mapFieldSize', 'mapCheck', 'mapPair', 'mapRecord',
        'filterLong', 'filterBare', 'filterShort', 'filterWide', 'filterField', 'filterCapture', 'filterDefault', 'filterNested',
        'filterIds', 'filterCompare', 'filterBoth', 'filterMulti', 'anyLate', 'anyMiss', 'allLate', 'allFull',
        'findLate', 'keyMiss', 'reduceTags', 'reduceBare', 'reduceField', 'reduceCapture', 'reduceIds', 'reduceMatch',
    ];
    foreach ($cases as $case) {
        joinCallbacks($case, 128);
        $start = hrtime(true);
        $checksum = joinCallbacks($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
