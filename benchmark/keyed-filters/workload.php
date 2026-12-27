<?php
declare(strict_types=1);

function keyedFilters(string $case, int $n): int
{
    $named = [];
    $indexed = [];
    $mixed = [];
    for ($i = 0; $i < 64; ++$i) {
        $key = ($i % 2 ? 'tmp.' : 'user.') . $i . ($i % 3 ? '.name' : '.id');
        $row = ['amount' => $i - 24, 'active' => $i % 5 !== 2, 'meta' => ['ok' => $i % 2 === 1]];
        if ($i % 4) {
            $row['tag'] = 'x';
        }
        $named[$key] = $row;
        $indexed[] = $row;
        if ($i % 5 < 2) {
            $mixed[$key] = $row;
        } else {
            $mixed[$i] = $row;
        }
    }
    $sum = 0;
    $out = [];
    if ($case === 'prefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($named, static fn(string $k): bool => str_starts_with($k, 'user.'), ARRAY_FILTER_USE_KEY);
            $sum += count($out);
        }
    } else if ($case === 'suffix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($named, static fn(string $k): bool => str_ends_with($k, '.id'), ARRAY_FILTER_USE_KEY);
            $sum += count($out);
        }
    } else if ($case === 'contains') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($named, static fn(string $k): bool => str_contains($k, 'name'), ARRAY_FILTER_USE_KEY);
            $sum += count($out);
        }
    } else if ($case === 'except') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($named, static fn(string $k): bool => $k !== 'user.0.id', ARRAY_FILTER_USE_KEY);
            $sum += count($out);
        }
    } else if ($case === 'oneKey') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($named, static fn(string $k): bool => $k === 'user.0.id', ARRAY_FILTER_USE_KEY);
            $sum += count($out);
        }
    } else if ($case === 'either') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($named, static fn(string $k): bool => str_starts_with($k, 'user.') || str_ends_with($k, '.name'), ARRAY_FILTER_USE_KEY);
            $sum += count($out);
        }
    } else if ($case === 'notHidden') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($named, static fn(string $k): bool => !str_starts_with($k, 'tmp.'), ARRAY_FILTER_USE_KEY);
            $sum += count($out);
        }
    } else if ($case === 'allow') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($named, static fn(string $k): bool => in_array($k, ['user.0.id', 'tmp.1.name', 'user.4.name'], true), ARRAY_FILTER_USE_KEY);
            $sum += count($out);
        }
    } else if ($case === 'upper') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($indexed, static fn(int $k): bool => $k >= 32, ARRAY_FILTER_USE_KEY);
            $sum += count($out);
        }
    } else if ($case === 'lower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($indexed, static fn(int $k): bool => $k < 16, ARRAY_FILTER_USE_KEY);
            $sum += count($out);
        }
    } else if ($case === 'range') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($indexed, static fn(int $k): bool => $k >= 10 && $k < 30, ARRAY_FILTER_USE_KEY);
            $sum += count($out);
        }
    } else if ($case === 'edges') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($indexed, static fn(int $k): bool => $k < 5 || $k > 59, ARRAY_FILTER_USE_KEY);
            $sum += count($out);
        }
    } else if ($case === 'keepZero') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($indexed, static fn(int $k): bool => $k === 0, ARRAY_FILTER_USE_KEY);
            $sum += count($out);
        }
    } else if ($case === 'nonzero') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($indexed, static fn(int $k): bool => $k !== 0, ARRAY_FILTER_USE_KEY);
            $sum += count($out);
        }
    } else if ($case === 'choose') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($indexed, static fn(int $k): bool => in_array($k, [1, 3, 7, 31, 63], true), ARRAY_FILTER_USE_KEY);
            $sum += count($out);
        }
    } else if ($case === 'drop') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($indexed, static fn(int $k): bool => !in_array($k, [2, 4, 6], true), ARRAY_FILTER_USE_KEY);
            $sum += count($out);
        }
    } else if ($case === 'strings') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($mixed, static fn(mixed $k): bool => is_string($k), ARRAY_FILTER_USE_KEY);
            $sum += count($out);
        }
    } else if ($case === 'numbers') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($mixed, static fn(mixed $k): bool => is_int($k), ARRAY_FILTER_USE_KEY);
            $sum += count($out);
        }
    } else if ($case === 'stringId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($mixed, static fn(mixed $k): bool => is_string($k) && str_ends_with($k, '.id'), ARRAY_FILTER_USE_KEY);
            $sum += count($out);
        }
    } else if ($case === 'largeId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($mixed, static fn(mixed $k): bool => is_int($k) && $k >= 32, ARRAY_FILTER_USE_KEY);
            $sum += count($out);
        }
    } else if ($case === 'bothPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($named, static fn(array $r, string $k): bool => $r['active'] && str_starts_with($k, 'user.'), ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'bothSuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($named, static fn(array $r, string $k): bool => str_ends_with($k, '.id') && $r['amount'] > 0, ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'bothWord') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($named, static fn(array $r, string $k): bool => str_contains($k, 'name') && isset($r['tag']), ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'bothEither') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($named, static fn(array $r, string $k): bool => $r['amount'] > 20 || str_starts_with($k, 'tmp.'), ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'bothMatch') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($named, static fn(array $r, string $k): bool => $k !== 'user.0.id' && $r['active'], ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'bothTags') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($named, static fn(array $r, string $k): bool => isset($r['tag']) && !str_contains($k, 'tmp'), ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'bothDeep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($named, static fn(array $r, string $k): bool => $r['meta']['ok'] && str_ends_with($k, '.name'), ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'bothList') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($named, static fn(array $r, string $k): bool => in_array($k, ['user.0.id', 'user.4.name'], true) && $r['active'], ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'indexFlag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($indexed, static fn(array $r, int $k): bool => $k >= 10 && $r['active'], ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'indexLimit') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($indexed, static fn(array $r, int $k): bool => $r['amount'] > 0 && $k < 48, ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'indexBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($indexed, static fn(array $r, int $k): bool => $k >= 16 && $k < 48 && isset($r['tag']), ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'indexEither') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($indexed, static fn(array $r, int $k): bool => $k === 0 || $r['amount'] >= 30, ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'indexOdd') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($indexed, static fn(array $r, int $k): bool => $r['meta']['ok'] && $k !== 7, ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'indexList') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($indexed, static fn(array $r, int $k): bool => !in_array($k, [0, 1, 2], true) && $r['active'], ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'mixedKey') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($mixed, static fn(array $r, mixed $k): bool => is_string($k) && $r['active'], ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'mixedId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($mixed, static fn(array $r, mixed $k): bool => is_int($k) && $r['amount'] > 0, ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'mixedTag') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($mixed, static fn(array $r, mixed $k): bool => is_string($k) || isset($r['tag']), ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'mixedDeep') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($mixed, static fn(array $r, mixed $k): bool => $r['meta']['ok'] && is_int($k), ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'mixedName') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($mixed, static fn(array $r, mixed $k): bool => is_string($k) && str_contains($k, 'name') && $r['active'], ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'mixedHigh') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($mixed, static fn(array $r, mixed $k): bool => $r['amount'] > 0 && is_int($k) && $k > 30, ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'allowedRows') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($named, static fn(array $r, string $k): bool => str_starts_with($k, 'user.') && in_array($r['amount'], [0, 1, 2, 3], true), ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'activeRows') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($named, static fn(array $r, string $k): bool => $r['active'] && $r['meta']['ok'] && !str_ends_with($k, '.id'), ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'taggedRows') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($named, static fn(array $r, string $k): bool => str_contains($k, 'name') && is_string($r['tag'] ?? null) && $r['amount'] > 0, ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'selectedRows') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($named, static fn(array $r, string $k): bool => in_array($k, ['user.0.id', 'user.4.name', 'tmp.5.name'], true) || $r['meta']['ok'], ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'allowedIndex') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($indexed, static fn(array $r, int $k): bool => $k >= 8 && in_array($r['amount'], [0, 4, 8, 12], true), ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'selectedIndex') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($indexed, static fn(array $r, int $k): bool => $r['active'] && $r['meta']['ok'] && $k <= 48, ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'mixedActive') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($mixed, static fn(array $r, mixed $k): bool => is_string($k) && $r['active'] && $r['meta']['ok'], ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
        }
    } else if ($case === 'mixedStatus') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($mixed, static fn(array $r, mixed $k): bool => is_int($k) && in_array($r['amount'], [0, 3, 6, 9], true) && $r['active'], ARRAY_FILTER_USE_BOTH);
            $sum += count($out);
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
        'prefix', 'suffix', 'contains', 'except', 'oneKey', 'either', 'notHidden', 'allow',
        'upper', 'lower', 'range', 'edges', 'keepZero', 'nonzero', 'choose', 'drop',
        'strings', 'numbers', 'stringId', 'largeId', 'bothPrefix', 'bothSuffix', 'bothWord', 'bothEither',
        'bothMatch', 'bothTags', 'bothDeep', 'bothList', 'indexFlag', 'indexLimit', 'indexBoth', 'indexEither',
        'indexOdd', 'indexList', 'mixedKey', 'mixedId', 'mixedTag', 'mixedDeep', 'mixedName', 'mixedHigh',
        'allowedRows', 'activeRows', 'taggedRows', 'selectedRows', 'allowedIndex', 'selectedIndex', 'mixedActive', 'mixedStatus',
    ];
    foreach ($cases as $case) {
        keyedFilters($case, 500);
        $start = hrtime(true);
        $checksum = keyedFilters($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
