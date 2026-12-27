<?php
// Build the same workload with both versions. Keep reference results outside timing.
#[Native]
function sumWindow(std::vector<uint16> $v, int $offset, int $length, bool $literal): int {
    if ($literal) {
        return $v->filter(fn(uint16 $n): bool => $n % 2 === 0)->slice(-1024)
                 ->reduce(fn(int $sum, uint16 $n): int => $sum + $n, 0);
    }
    return $v->filter(fn(uint16 $n): bool => $n % 2 === 0)->slice($offset, $length)
             ->reduce(fn(int $sum, uint16 $n): int => $sum + $n, 0);
}

function measureWindow(std::vector<uint16> $v, int $offset, int $length, bool $literal): void {
    $matches = $v->filter(fn(uint16 $n): bool => $n % 2 === 0);
    $page = $matches->slice($offset, $length);
    $expected = 0;
    foreach ($page as $n) {
        $expected += $n;
    }
    $samples = [];
    for ($i = 0; $i < 10; ++$i) {
        $sum = 0;
        $time = hrtime(true);
        for ($j = 0; $j < 20; ++$j) {
            $sum += sumWindow($v, $offset, $length, $literal);
        }
        $elapsed = hrtime(true) - $time;
        if ($sum !== $expected * 20) {
            throw new RuntimeException('Filtered slice sum mismatch');
        }
        if ($i > 0) {
            $samples[] = $elapsed / 20000.0;
        }
    }
    sort($samples);
    printf("%s %d %d %.3f us/query\n", $literal ? 'literal' : 'runtime', $offset, $length, $samples[4]);
}

function main(): void {
    $v = std::vector<uint16>();
    for ($i = 0; $i < 262144; ++$i) {
        $v[] = $i & 65535;
    }
    measureWindow($v, -1024, 1024, true);
    measureWindow($v, -2048, -1024, false);
    measureWindow($v, 0, -1024, false);
    measureWindow($v, 1024, 1024, false);
}
