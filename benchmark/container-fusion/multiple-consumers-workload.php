<?php
// Compare the same pair of consumers with and without fusion.
function countAndSum(std::vector<uint16> $v, int $limit, int $expectedA, int $expectedB): void {
    $selected = $v->filter(fn(uint16 $n): bool => $n < $limit);
    $a = $selected->count();
    $b = $selected->reduce(fn(int $s, uint16 $n): int => $s + $n, 0);
    if ($a !== $expectedA || $b !== $expectedB) { throw new RuntimeException('bad countAndSum'); }
}

function twoSums(std::vector<uint16> $v, int $limit, int $expectedA, int $expectedB): void {
    $kept = $v->filter(fn(uint16 $x): bool => $x < $limit);
    $a = $kept->reduce(fn(int $s, uint16 $x): int => $s + $x, 0);
    $b = $kept->reduce(fn(int $s, uint16 $x): int => $s + $x * $x, 0);
    if ($a !== $expectedA || $b !== $expectedB) { throw new RuntimeException('bad twoSums'); }
}

function measure(std::vector<uint16> $v, int $limit, int $variant, int $count, int $sum, int $sq): int {
    $start = hrtime(true);
    for ($j = 0; $j < 8; ++$j) {
        if ($variant === 0) {
            countAndSum($v, $limit, $count, $sum);
        } else {
            twoSums($v, $limit, $sum, $sq);
        }
    }
    return hrtime(true) - $start;
}

function runCase(std::vector<uint16> $v, int $limit, int $variant): void {
    $count = 0;
    $sum = 0;
    $sq = 0;
    for ($i = 0; $i < 131072; ++$i) {
        $x = $v[$i];
        if ($x < $limit) {
            ++$count;
            $sum += $x;
            $sq += $x * $x;
        }
    }
    $times = [];
    for ($r = 0; $r < 10; ++$r) {
        $elapsed = measure($v, $limit, $variant, $count, $sum, $sq);
        if ($r > 0) { $times[] = $elapsed / 8000.0; }
    }
    sort($times);
    $label = $variant === 0 ? 'count-sum' : 'sum-squares';
    printf("%s %d %.3f us/query\n", $label, $limit, $times[4]);
}

function main(): void {
    $v = std::vector<uint16>();
    $v->reserve(131072);
    $state = 12345;
    for ($i = 0; $i < 131072; ++$i) {
        $state = ($state * 1664525 + 1013904223) & 4294967295;
        $v->push($state >> 20);
    }
    for ($k = 0; $k < 2; ++$k) {
        runCase($v, 0, $k);
        runCase($v, 41, $k);
        runCase($v, 2048, $k);
        runCase($v, 4096, $k);
    }
}
