<?php
// Compile the same chains with phase 9 and phase 10. Keep table construction
// and the reference projection for this particular hash layout outside timing.
#[Native]
function sumPage(std::map<uint16, uint16> $map, std::orderedMap<uint16, uint16> $tree,
                 bool $keys, int $offset): int {
    if ($keys) {
        return $tree->keys()->slice($offset, 1024)
                    ->reduce(fn(int $s, uint16 $k): int => $s + $k, 0);
    }
    return $map->values()->slice($offset, 1024)
               ->reduce(fn(int $s, uint16 $v): int => $s + $v, 0);
}

function measurePage(std::map<uint16, uint16> $map, std::orderedMap<uint16, uint16> $tree,
                     bool $keys, int $offset, int $expected): void {
    $samples = [];
    for ($i = 0; $i < 10; ++$i) {
        $total = 0;
        $start = hrtime(true);
        for ($j = 0; $j < 10; ++$j) {
            $total += sumPage($map, $tree, $keys, $offset);
        }
        $elapsed = hrtime(true) - $start;
        if ($total !== $expected * 10) {
            throw new RuntimeException('Projected slice sum mismatch');
        }
        if ($i > 0) {
            $samples[] = $elapsed / 10000.0;
        }
    }
    sort($samples);
    printf("%s %d %.3f us/query\n", $keys ? 'OrderedMap-keys' : 'Map-values', $offset, $samples[4]);
}

function main(): void {
    $map = std::map<uint16, uint16>();
    $tree = std::orderedMap<uint16, uint16>();
    for ($i = 0; $i < 65536; ++$i) {
        $map[$i] = 65535 - $i;
        $tree[$i] = $i;
    }
    $values = $map->values();
    $early = 0;
    $tail = 0;
    for ($i = 0; $i < 1024; ++$i) {
        $early += $values[512 + $i];
        $tail += $values[64512 + $i];
    }
    measurePage($map, $tree, false, 512, $early);
    measurePage($map, $tree, false, -1024, $tail);
    measurePage($map, $tree, true, 512, 1048064);
    measurePage($map, $tree, true, -1024, 66584064);
}
