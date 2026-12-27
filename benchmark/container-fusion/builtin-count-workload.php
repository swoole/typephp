<?php
// Compile this same workload with phase 18 and phase 19.
#[Native]
class Sample {
    public uint16 $id;
    public function __construct(int $id) {
        $this->id = $id;
    }
}

function query(std::vector<uint16> $ids, std::vector<Sample> $rows, int $mode, int $offset): int {
    if ($mode === 0) {
        return count($ids->filter(fn(uint16 $n): bool => $n % 2 === 1));
    }
    if ($mode === 1) {
        return count($ids->map(fn(uint16 $n): uint8 => $n * 3)
                         ->filter(fn(uint8 $n): bool => $n < 64));
    }
    if ($mode === 2) {
        return count($ids->filter(fn(uint16 $n): bool => $n % 2 === 1)
                         ->slice($offset, 1024));
    }
    if ($mode === 3) {
        return count($rows->filter(fn(Sample $r): bool => $r->id % 2 === 1));
    }
    return count($rows->filter(fn(Sample $r): bool => $r->id % 2 === 1)
                      ->slice($offset, 1024));
}

function measure(std::vector<uint16> $ids, std::vector<Sample> $rows,
                 int $mode, string $label, int $offset, int $expected): void {
    $samples = [];
    for ($batch = 0; $batch < 10; ++$batch) {
        $sum = 0;
        $time = hrtime(true);
        for ($i = 0; $i < 5; ++$i) {
            $sum += query($ids, $rows, $mode, $offset);
        }
        $elapsed = hrtime(true) - $time;
        if ($sum !== $expected * 5) {
            throw new RuntimeException('Wrong count');
        }
        if ($batch > 0) {
            $samples[] = $elapsed / 5000.0;
        }
    }
    sort($samples);
    printf("%s %d %.3f us/query\n", $label, $expected, $samples[4]);
}

function main(): void {
    $ids = std::vector<uint16>();
    $rows = std::vector<Sample>();
    $ids->reserve(131072);
    $rows->reserve(131072);
    for ($i = 0; $i < 131072; ++$i) {
        $ids->push($i & 65535);
        $rows->push(new Sample($i & 65535));
    }
    measure($ids, $rows, 0, 'filter', 0, 65536);
    // Multiplication by 3 permutes the low eight bits. One quarter are below 64.
    measure($ids, $rows, 1, 'map-filter', 0, 32768);
    measure($ids, $rows, 2, 'early', 1024, 1024);
    measure($ids, $rows, 3, 'native', 0, 65536);
    measure($ids, $rows, 4, 'native-early', 1024, 1024);
    measure($ids, $rows, 4, 'native-tail', -1024, 1024);
}
