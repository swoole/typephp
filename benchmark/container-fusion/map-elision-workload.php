<?php
// Build the same file with the two TPC revisions. Both already fuse the chain.
#[Native]
function query(std::vector<uint16> $ids, std::vector<string> $labels, int $mode, int $offset): int {
    if ($mode === 0) {
        return $ids->map(fn(uint16 $n): uint16 => $n * 10)->count();
    }
    if ($mode === 1) {
        return $labels->map(fn(string $s): bool => $s === 'ok')->slice($offset)->count();
    }
    return $ids->filter(fn(uint16 $n): bool => $n < 32768)
               ->map(fn(uint16 $n): string => 'kept')->count();
}

function batch(std::vector<uint16> $ids, std::vector<string> $labels, int $mode, int $runs): int {
    $sum = 0;
    $start = hrtime(true);
    for ($i = 0; $i < $runs; ++$i) {
        $sum += query($ids, $labels, $mode, $i & 1);
    }
    $elapsed = hrtime(true) - $start;
    $expected = $runs * ($mode === 2 ? 131072 : 262144);
    if ($mode === 1) {
        $expected -= $runs >> 1;
    }
    if ($sum !== $expected) {
        throw new RuntimeException('Unexpected query result');
    }
    return $elapsed;
}

function measure(std::vector<uint16> $ids, std::vector<string> $labels, int $mode, string $name): void {
    $runs = 2;
    while (batch($ids, $labels, $mode, $runs) < 5000000 && $runs < 1048576) {
        $runs *= 2;
    }
    $samples = [];
    for ($i = 0; $i < 9; ++$i) {
        $samples[] = batch($ids, $labels, $mode, $runs) / ($runs * 1.0);
    }
    sort($samples);
    printf("%s %.2f ns/query (%d calls per batch)\n", $name, $samples[4], $runs);
}

function main(): void {
    $ids = std::vector<uint16>();
    $labels = std::vector<string>();
    $ids->reserve(262144);
    $labels->reserve(262144);
    for ($i = 0; $i < 262144; ++$i) {
        $ids->push($i & 65535);
        $labels->push(($i & 1) === 0 ? 'ok' : 'skip');
    }
    measure($ids, $labels, 0, 'numeric-map-count');
    measure($ids, $labels, 1, 'string-map-slice-count');
    measure($ids, $labels, 2, 'filter-map-count');
}
