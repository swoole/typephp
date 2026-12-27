<?php
declare(strict_types=1);

function capturedCallbacks(
    string $case, int $n, int $minimum, int $maximum, int $wanted,
    string $kind, string $skip, string $prefix, string $suffix, string $needle,
): int {
    $rows = [];
    for ($i = 0; $i < 64; ++$i) {
        $rows[] = [
            'id' => $i + 32,
            'score' => $i,
            'kind' => $i === 57 ? 'staff' : ($i % 3 ? 'visitor' : 'member'),
            'name' => match ($i) {
                37 => 'id-37',
                41 => 'docs/a/x',
                47 => 'warnings.log',
                55 => 'id-55.log',
                default => 'record-' . $i,
            },
        ];
    }
    $sum = 0;
    $out = [];
    if ($case === 'filterThreshold') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => $r['score'] >= $minimum);
            $sum += count($out);
        }
    } else if ($case === 'filterRange') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => $r['score'] >= $minimum && $r['score'] < $maximum);
            $sum += count($out);
        }
    } else if ($case === 'filterId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => $r['id'] === $wanted);
            $sum += count($out);
        }
    } else if ($case === 'filterKind') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => $r['kind'] === $kind);
            $sum += count($out);
        }
    } else if ($case === 'filterExcept') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => $r['kind'] !== $skip && $r['score'] > $minimum);
            $sum += count($out);
        }
    } else if ($case === 'filterPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => str_starts_with($r['name'], $prefix));
            $sum += count($out);
        }
    } else if ($case === 'filterSuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => str_ends_with($r['name'], $suffix));
            $sum += count($out);
        }
    } else if ($case === 'filterContains') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($rows, static fn(array $r): bool => str_contains($r['name'], $needle));
            $sum += count($out);
        }
    } else if ($case === 'findThreshold') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $key): bool => $r['score'] >= $minimum)['id'] ?? 0);
        }
    } else if ($case === 'findRange') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $key): bool => $r['score'] >= $minimum && $r['score'] < $maximum)['id'] ?? 0);
        }
    } else if ($case === 'findId') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $key): bool => $r['id'] === $wanted)['id'] ?? 0);
        }
    } else if ($case === 'findKind') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $key): bool => $r['kind'] === $kind)['id'] ?? 0);
        }
    } else if ($case === 'findExcept') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $key): bool => $r['kind'] !== $skip && $r['score'] > $minimum)['id'] ?? 0);
        }
    } else if ($case === 'findPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $key): bool => str_starts_with($r['name'], $prefix))['id'] ?? 0);
        }
    } else if ($case === 'findSuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $key): bool => str_ends_with($r['name'], $suffix))['id'] ?? 0);
        }
    } else if ($case === 'findContains') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $key): bool => str_contains($r['name'], $needle))['id'] ?? 0);
        }
    } else if ($case === 'keyThreshold') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static fn(array $r, int $key): bool => $r['score'] >= $minimum) ?? -1);
        }
    } else if ($case === 'keyRange') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static fn(array $r, int $key): bool => $r['score'] >= $minimum && $r['score'] < $maximum) ?? -1);
        }
    } else if ($case === 'keyId') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static fn(array $r, int $key): bool => $r['id'] === $wanted) ?? -1);
        }
    } else if ($case === 'keyKind') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static fn(array $r, int $key): bool => $r['kind'] === $kind) ?? -1);
        }
    } else if ($case === 'keyExcept') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static fn(array $r, int $key): bool => $r['kind'] !== $skip && $r['score'] > $minimum) ?? -1);
        }
    } else if ($case === 'keyPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static fn(array $r, int $key): bool => str_starts_with($r['name'], $prefix)) ?? -1);
        }
    } else if ($case === 'keySuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static fn(array $r, int $key): bool => str_ends_with($r['name'], $suffix)) ?? -1);
        }
    } else if ($case === 'keyContains') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static fn(array $r, int $key): bool => str_contains($r['name'], $needle)) ?? -1);
        }
    } else if ($case === 'anyThreshold') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $key): bool => $r['score'] >= $minimum);
        }
    } else if ($case === 'anyRange') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $key): bool => $r['score'] >= $minimum && $r['score'] < $maximum);
        }
    } else if ($case === 'anyId') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $key): bool => $r['id'] === $wanted);
        }
    } else if ($case === 'anyKind') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $key): bool => $r['kind'] === $kind);
        }
    } else if ($case === 'anyExcept') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $key): bool => $r['kind'] !== $skip && $r['score'] > $minimum);
        }
    } else if ($case === 'anyPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $key): bool => str_starts_with($r['name'], $prefix));
        }
    } else if ($case === 'anySuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $key): bool => str_ends_with($r['name'], $suffix));
        }
    } else if ($case === 'anyContains') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $key): bool => str_contains($r['name'], $needle));
        }
    } else if ($case === 'allThreshold') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $key): bool => !($r['score'] >= $minimum));
        }
    } else if ($case === 'allRange') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $key): bool => !($r['score'] >= $minimum && $r['score'] < $maximum));
        }
    } else if ($case === 'allId') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $key): bool => !($r['id'] === $wanted));
        }
    } else if ($case === 'allKind') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $key): bool => !($r['kind'] === $kind));
        }
    } else if ($case === 'allExcept') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $key): bool => !($r['kind'] !== $skip && $r['score'] > $minimum));
        }
    } else if ($case === 'allPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $key): bool => !(str_starts_with($r['name'], $prefix)));
        }
    } else if ($case === 'allSuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $key): bool => !(str_ends_with($r['name'], $suffix)));
        }
    } else if ($case === 'allContains') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $key): bool => !(str_contains($r['name'], $needle)));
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
        'filterThreshold', 'filterRange', 'filterId', 'filterKind', 'filterExcept', 'filterPrefix', 'filterSuffix', 'filterContains',
        'findThreshold', 'findRange', 'findId', 'findKind', 'findExcept', 'findPrefix', 'findSuffix', 'findContains',
        'keyThreshold', 'keyRange', 'keyId', 'keyKind', 'keyExcept', 'keyPrefix', 'keySuffix', 'keyContains',
        'anyThreshold', 'anyRange', 'anyId', 'anyKind', 'anyExcept', 'anyPrefix', 'anySuffix', 'anyContains',
        'allThreshold', 'allRange', 'allId', 'allKind', 'allExcept', 'allPrefix', 'allSuffix', 'allContains',
    ];
    foreach ($cases as $case) {
        capturedCallbacks($case, 500, 44, 50, 87, 'staff', 'visitor', 'id-', '.log', '/a/');
        $start = hrtime(true);
        $checksum = capturedCallbacks($case, $n, 44, 50, 87, 'staff', 'visitor', 'id-', '.log', '/a/');
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
