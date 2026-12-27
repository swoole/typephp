<?php
declare(strict_types=1);

function scalarCallbacks(string $case, int $n): int
{
    $numbers = [];
    $strings = [];
    for ($i = 0; $i < 64; ++$i) {
        $numbers[] = $i - 32;
        $strings[] = match ($i) {
            37 => 'id-37',
            41 => 'docs/a/x',
            47 => 'warnings.log',
            55 => 'id-55.log',
            default => $i % 5 ? ' Row' . $i . ' ' : '',
        };
    }
    $sum = 0;
    $out = [];
    if ($case === 'mapPlus') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(int $v): int => $v + 1, $numbers);
            $sum += count($out);
        }
    } else if ($case === 'mapTimes') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(int $v): int => $v * 2, $numbers);
            $sum += count($out);
        }
    } else if ($case === 'mapSquare') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(int $v): int => $v * $v, $numbers);
            $sum += count($out);
        }
    } else if ($case === 'mapAffine') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(int $v): int => 3 * $v - 2, $numbers);
            $sum += count($out);
        }
    } else if ($case === 'mapTrim') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): string => trim($v), $strings);
            $sum += count($out);
        }
    } else if ($case === 'mapLower') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): string => strtolower($v), $strings);
            $sum += count($out);
        }
    } else if ($case === 'mapUpper') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): string => strtoupper($v), $strings);
            $sum += count($out);
        }
    } else if ($case === 'mapLength') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_map(static fn(string $v): int => strlen($v), $strings);
            $sum += count($out);
        }
    } else if ($case === 'filterPositive') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($numbers, static fn(int $v): bool => $v > 0);
            $sum += count($out);
        }
    } else if ($case === 'filterRange') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($numbers, static fn(int $v): bool => $v >= 0 && $v < 10);
            $sum += count($out);
        }
    } else if ($case === 'filterNonzero') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($numbers, static fn(int $v): bool => $v !== 0);
            $sum += count($out);
        }
    } else if ($case === 'filterNonempty') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($strings, static fn(string $v): bool => $v !== '');
            $sum += count($out);
        }
    } else if ($case === 'filterLength') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($strings, static fn(string $v): bool => strlen($v) > 8);
            $sum += count($out);
        }
    } else if ($case === 'filterPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($strings, static fn(string $v): bool => str_starts_with($v, 'id-'));
            $sum += count($out);
        }
    } else if ($case === 'filterSuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($strings, static fn(string $v): bool => str_ends_with($v, '.log'));
            $sum += count($out);
        }
    } else if ($case === 'filterContains') {
        for ($i = 0; $i < $n; ++$i) {
            $out = array_filter($strings, static fn(string $v): bool => str_contains($v, '/a/'));
            $sum += count($out);
        }
    } else if ($case === 'findLarge') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($numbers, static fn(int $v, int $key): bool => $v > 30) ?? 0);
        }
    } else if ($case === 'findAbsent') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($numbers, static fn(int $v, int $key): bool => $v === 77) ?? 0);
        }
    } else if ($case === 'findLength') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += strlen(array_find($strings, static fn(string $v, int $key): bool => strlen($v) > 8) ?? '');
        }
    } else if ($case === 'findPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += strlen(array_find($strings, static fn(string $v, int $key): bool => str_starts_with($v, 'id-')) ?? '');
        }
    } else if ($case === 'findSuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += strlen(array_find($strings, static fn(string $v, int $key): bool => str_ends_with($v, '.log')) ?? '');
        }
    } else if ($case === 'findContains') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += strlen(array_find($strings, static fn(string $v, int $key): bool => str_contains($v, '/a/')) ?? '');
        }
    } else if ($case === 'keyLarge') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($numbers, static fn(int $v, int $key): bool => $v > 30) ?? -1);
        }
    } else if ($case === 'keyAbsent') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($numbers, static fn(int $v, int $key): bool => $v === 77) ?? -1);
        }
    } else if ($case === 'keyLength') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($strings, static fn(string $v, int $key): bool => strlen($v) > 8) ?? -1);
        }
    } else if ($case === 'keyPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($strings, static fn(string $v, int $key): bool => str_starts_with($v, 'id-')) ?? -1);
        }
    } else if ($case === 'keySuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($strings, static fn(string $v, int $key): bool => str_ends_with($v, '.log')) ?? -1);
        }
    } else if ($case === 'keyContains') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($strings, static fn(string $v, int $key): bool => str_contains($v, '/a/')) ?? -1);
        }
    } else if ($case === 'anyLarge') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($numbers, static fn(int $v, int $key): bool => $v > 30);
        }
    } else if ($case === 'anyAbsent') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($numbers, static fn(int $v, int $key): bool => $v === 77);
        }
    } else if ($case === 'anyLength') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($strings, static fn(string $v, int $key): bool => strlen($v) > 8);
        }
    } else if ($case === 'anyPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($strings, static fn(string $v, int $key): bool => str_starts_with($v, 'id-'));
        }
    } else if ($case === 'anySuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($strings, static fn(string $v, int $key): bool => str_ends_with($v, '.log'));
        }
    } else if ($case === 'anyContains') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($strings, static fn(string $v, int $key): bool => str_contains($v, '/a/'));
        }
    } else if ($case === 'allLarge') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($numbers, static fn(int $v, int $key): bool => !($v > 30));
        }
    } else if ($case === 'allAbsent') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($numbers, static fn(int $v, int $key): bool => !($v === 77));
        }
    } else if ($case === 'allLength') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($strings, static fn(string $v, int $key): bool => !(strlen($v) > 8));
        }
    } else if ($case === 'allPrefix') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($strings, static fn(string $v, int $key): bool => !(str_starts_with($v, 'id-')));
        }
    } else if ($case === 'allSuffix') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($strings, static fn(string $v, int $key): bool => !(str_ends_with($v, '.log')));
        }
    } else if ($case === 'allContains') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($strings, static fn(string $v, int $key): bool => !(str_contains($v, '/a/')));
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
        'mapPlus', 'mapTimes', 'mapSquare', 'mapAffine', 'mapTrim', 'mapLower', 'mapUpper', 'mapLength',
        'filterPositive', 'filterRange', 'filterNonzero', 'filterNonempty', 'filterLength', 'filterPrefix', 'filterSuffix', 'filterContains',
        'findLarge', 'findAbsent', 'findLength', 'findPrefix', 'findSuffix', 'findContains', 'keyLarge', 'keyAbsent',
        'keyLength', 'keyPrefix', 'keySuffix', 'keyContains', 'anyLarge', 'anyAbsent', 'anyLength', 'anyPrefix',
        'anySuffix', 'anyContains', 'allLarge', 'allAbsent', 'allLength', 'allPrefix', 'allSuffix', 'allContains',
    ];
    foreach ($cases as $case) {
        scalarCallbacks($case, 500);
        $start = hrtime(true);
        $checksum = scalarCallbacks($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}
