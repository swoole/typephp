<?php
// Compile the same file with both compilers. Vary the index on every call.
#[Native]
function readPosition(std::vector<uint16> $v, int $pos, bool $even): int {
    if ($even) {
        return $v->filter(fn(uint16 $n): bool => $n % 2 === 0)
                 ->map(fn(uint16 $n): uint16 => $n * 3)[$pos];
    }
    return $v->map(fn(uint16 $n): uint16 => $n * 3)[$pos];
}

function measurePosition(std::vector<uint16> $v, bool $even, int $start): void {
    $expected = 0;
    for ($i = 0; $i < 128; ++$i) {
        $index = ($start + $i) * ($even ? 2 : 1);
        $expected += ($index * 3) & 65535;
    }
    $samples = [];
    for ($batch = 0; $batch < 10; ++$batch) {
        $sum = 0;
        $time = hrtime(true);
        for ($j = 0; $j < 128; ++$j) {
            $sum += readPosition($v, $start + $j, $even);
        }
        $elapsed = hrtime(true) - $time;
        if ($sum !== $expected) {
            throw new RuntimeException('Indexed read checksum mismatch');
        }
        if ($batch > 0) {
            $samples[] = $elapsed / 128000.0;
        }
    }
    sort($samples);
    printf("%s %d %.4f us/query\n", $even ? 'filter-map' : 'map', $start, $samples[4]);
}

function main(): void {
    $v = std::vector<uint16>();
    for ($i = 0; $i < 262144; ++$i) {
        $v[] = $i & 65535;
    }
    measurePosition($v, false, 100000);
    measurePosition($v, true, 1024);
    measurePosition($v, true, 130944);
}
