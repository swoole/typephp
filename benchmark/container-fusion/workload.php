<?php
// Compile with tpc --optimize 2. Both paths share the same input and typed callbacks.
function fusedPair(std::vector<uint16> $v): std::vector<uint16> {
    return $v->filter(fn(uint16 $x): bool => $x < 32768)
             ->map(fn(uint16 $x): uint16 => $x * 3);
}

function stagedPair(std::vector<uint16> $v): std::vector<uint16> {
    $keep = $v->filter(fn(uint16 $x): bool => $x < 32768);
    return $keep->map(fn(uint16 $x): uint16 => $x * 3);
}

function fusedChain(std::vector<uint16> $v): std::vector<uint16> {
    return $v->map(fn(uint16 $x): uint16 => $x * 5)
             ->filter(fn(uint16 $x): bool => $x < 32768)
             ->map(fn(uint16 $x): uint8 => $x + 11)
             ->filter(fn(uint8 $x): bool => $x < 128)
             ->map(fn(uint8 $x): uint16 => $x * 7);
}

function stagedChain(std::vector<uint16> $v): std::vector<uint16> {
    $a = $v->map(fn(uint16 $x): uint16 => $x * 5);
    $b = $a->filter(fn(uint16 $x): bool => $x < 32768);
    $c = $b->map(fn(uint16 $x): uint8 => $x + 11);
    $d = $c->filter(fn(uint8 $x): bool => $x < 128);
    return $d->map(fn(uint8 $x): uint16 => $x * 7);
}

// Keep filter/map fused in both baselines to isolate the cost of materializing the result.
function stagedSum(std::vector<uint16> $v): int {
    $values = $v->filter(fn(uint16 $x): bool => $x < 32768)
                ->map(fn(uint16 $x): uint16 => $x * 3);
    return $values->reduce(fn(int $s, uint16 $x): int => $s + $x, 0);
}

function fusedSum(std::vector<uint16> $v): int {
    return $v->filter(fn(uint16 $x): bool => $x < 32768)
             ->map(fn(uint16 $x): uint16 => $x * 3)
             ->reduce(fn(int $s, uint16 $x): int => $s + $x, 0);
}

function stagedCount(std::vector<uint16> $v): int {
    $values = $v->filter(fn(uint16 $x): bool => $x < 32768)
                ->map(fn(uint16 $x): uint16 => $x * 3);
    return $values->count();
}

function fusedCount(std::vector<uint16> $v): int {
    return $v->filter(fn(uint16 $x): bool => $x < 32768)
             ->map(fn(uint16 $x): uint16 => $x * 3)
             ->count();
}

function stagedIndex(std::vector<uint16> $v, int $needle): int {
    $values = $v->filter(fn(uint16 $x): bool => $x < 32768)
                ->map(fn(uint16 $x): uint16 => $x * 3);
    return $values->indexOf($needle);
}

function fusedIndex(std::vector<uint16> $v, int $needle): int {
    return $v->filter(fn(uint16 $x): bool => $x < 32768)
             ->map(fn(uint16 $x): uint16 => $x * 3)
             ->indexOf($needle);
}

function checkResults(std::vector<uint16> $a, std::vector<uint16> $b, int $expected): void {
    if ($a->count() !== $expected || $b->count() !== $expected) {
        throw new RuntimeException('Mismatched count');
    }
    for ($i = 0; $i < $expected; ++$i) {
        if ($a[$i] !== $b[$i]) {
            throw new RuntimeException('Mismatched element');
        }
    }
}

function observe(std::vector<uint16> $v): int {
    return $v->count() + $v->last();
}

function measure(std::vector<uint16> $v, string $case, bool $fused, int $iterations): float {
    $needle = $case === 'index hit' ? 32762 : 32768;
    $check = 0;
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        if ($case === 'index hit' || $case === 'index miss') {
            $index = $fused ? fusedIndex($v, $needle) : stagedIndex($v, $needle);
            $check += $index + 2;
        } elseif ($case === 'reduce') {
            $check += $fused ? fusedSum($v) : stagedSum($v);
        } elseif ($case === 'count') {
            $check += $fused ? fusedCount($v) : stagedCount($v);
        } elseif ($case === 'five stages') {
            if ($fused) {
                $check += observe(fusedChain($v));
            } else {
                $check += observe(stagedChain($v));
            }
        } elseif ($fused) {
            $check += observe(fusedPair($v));
        } else {
            $check += observe(stagedPair($v));
        }
    }
    $elapsed = hrtime(true) - $start;
    if ($check <= 0) {
        throw new RuntimeException('Invalid measurement');
    }
    return $elapsed / ($iterations * 1000000.0);
}

function comparePipelines(std::vector<uint16> $v, string $case): void {
    $fused = [];
    $staged = [];
    for ($i = 0; $i < 10; ++$i) {
        if (($i & 1) === 0) {
            $f = measure($v, $case, true, 12);
            $s = measure($v, $case, false, 12);
        } else {
            $s = measure($v, $case, false, 12);
            $f = measure($v, $case, true, 12);
        }
        if ($i > 0) {
            $fused[] = $f;
            $staged[] = $s;
        }
    }
    sort($fused);
    sort($staged);
    printf("%s  staged %.3f ms  fused %.3f ms  %.2fx\n",
        $case, $staged[4], $fused[4], $staged[4] / $fused[4]);
}

function main(): void {
    $v = std::vector<uint16>();
    $v->reserve(1048576);
    for ($i = 0; $i < 1048576; ++$i) {
        $v->push($i & 65535);
    }
    checkResults(fusedPair($v), stagedPair($v), 524288);
    checkResults(fusedChain($v), stagedChain($v), 262144);
    if (stagedSum($v) !== 14316470272 || fusedSum($v) !== 14316470272
        || stagedCount($v) !== 524288 || fusedCount($v) !== 524288) {
        throw new RuntimeException('Mismatched scalar result');
    }
    if (stagedIndex($v, 32762) !== 32766 || fusedIndex($v, 32762) !== 32766
        || stagedIndex($v, 32768) !== -1 || fusedIndex($v, 32768) !== -1) {
        throw new RuntimeException('Mismatched search result');
    }
    comparePipelines($v, 'two stages');
    comparePipelines($v, 'five stages');
    comparePipelines($v, 'reduce');
    comparePipelines($v, 'count');
    comparePipelines($v, 'index hit');
    comparePipelines($v, 'index miss');
}
