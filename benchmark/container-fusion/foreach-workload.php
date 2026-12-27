<?php
// Build this same file before and after foreach fusion. Exclude setup and
// output from the timed section, and check every batch including warm-up.
#[Native]
function sumMatches(std::vector<uint16> $v, int $limit): int {
    $sum = 0;
    foreach ($v->filter(fn(uint16 $n): bool => $n < 32768)
               ->map(fn(uint16 $n): uint16 => $n * 3) as $i => $value) {
        $sum += $value;
        if ($i + 1 === $limit) {
            break;
        }
    }
    return $sum;
}

function measureMatches(std::vector<uint16> $v, int $limit, int $expected): void {
    $samples = [];
    for ($i = 0; $i < 10; ++$i) {
        $total = 0;
        $start = hrtime(true);
        for ($j = 0; $j < 40; ++$j) {
            $total += sumMatches($v, $limit);
        }
        $elapsed = hrtime(true) - $start;
        if ($total !== $expected * 40) {
            throw new RuntimeException('Foreach sum mismatch');
        }
        if ($i > 0) {
            $samples[] = $elapsed / 40000.0;
        }
    }
    sort($samples);
    printf("Vector %d %.3f us/query\n", $limit, $samples[4]);
}

function main(): void {
    $v = std::vector<uint16>();
    for ($i = 0; $i < 262144; ++$i) {
        $v[] = $i & 65535;
    }
    measureMatches($v, 0, 3579117568);
    measureMatches($v, 1024, 1571328);
}
