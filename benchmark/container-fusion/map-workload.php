<?php
// Compare against the same algorithms with explicit intermediate containers.
function projected(std::map<uint16, uint16> $map, bool $fused): int {
    if ($fused) {
        return $map->values()
                   ->filter(fn(uint16 $x): bool => $x < 32768)
                   ->map(fn(uint16 $x): uint16 => $x * 3)
                   ->reduce(fn(int $s, uint16 $x): int => $s + $x, 0);
    }
    $values = $map->values();
    return $values->filter(fn(uint16 $x): bool => $x < 32768)
                  ->map(fn(uint16 $x): uint16 => $x * 3)
                  ->reduce(fn(int $s, uint16 $x): int => $s + $x, 0);
}

function sumValues(std::map<uint16, uint16> $map, bool $fused): int {
    if ($fused) {
        return $map->values()->reduce(fn(int $s, uint16 $x): int => $s + $x, 0);
    }
    $values = $map->values();
    return $values->reduce(fn(int $s, uint16 $x): int => $s + $x, 0);
}

function ordered(std::orderedMap<uint16, uint16> $tree, bool $fused): int {
    if ($fused) {
        return $tree->filter(fn(uint16 $x): bool => $x < 32768)
                    ->map(fn(uint16 $x): uint16 => $x * 3)
                    ->reduce(fn(int $s, uint16 $x): int => $s + $x, 0);
    }
    $filtered = $tree->filter(fn(uint16 $x): bool => $x < 32768);
    $mapped = $filtered->map(fn(uint16 $x): uint16 => $x * 3);
    return $mapped->reduce(fn(int $s, uint16 $x): int => $s + $x, 0);
}

function measure(std::map<uint16, uint16> $map, std::orderedMap<uint16, uint16> $tree,
                 string $case, bool $fused): float {
    $check = 0;
    $start = hrtime(true);
    for ($i = 0; $i < 5; ++$i) {
        if ($case === 'Map sum') {
            $check += sumValues($map, $fused);
        } elseif ($case === 'OrderedMap') {
            $check += ordered($tree, $fused);
        } else {
            $check += projected($map, $fused);
        }
    }
    $elapsed = hrtime(true) - $start;
    $expected = $case === 'Map sum' ? 2147450880 : 894779392;
    if ($check !== $expected * 5) {
        throw new RuntimeException('Map pipeline result mismatch');
    }
    return $elapsed / 5000000.0;
}

function compareMaps(std::map<uint16, uint16> $map, std::orderedMap<uint16, uint16> $tree,
                     string $case): void {
    $staged = [];
    $fused = [];
    for ($i = 0; $i < 10; ++$i) {
        if (($i & 1) === 0) {
            $s = measure($map, $tree, $case, false);
            $f = measure($map, $tree, $case, true);
        } else {
            $f = measure($map, $tree, $case, true);
            $s = measure($map, $tree, $case, false);
        }
        if ($i > 0) {
            $staged[] = $s;
            $fused[] = $f;
        }
    }
    sort($staged);
    sort($fused);
    printf("%s staged %.3f ms  fused %.3f ms  %.2fx\n",
        $case, $staged[4], $fused[4], $staged[4] / $fused[4]);
}

function main(): void {
    $map = std::map<uint16, uint16>();
    $tree = std::orderedMap<uint16, uint16>();
    for ($i = 0; $i < 65536; ++$i) {
        $map[$i] = $i;
        $tree[$i] = $i;
    }
    compareMaps($map, $tree, 'Map sum');
    compareMaps($map, $tree, 'Map values');
    compareMaps($map, $tree, 'OrderedMap');
}
