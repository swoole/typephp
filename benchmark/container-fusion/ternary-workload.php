<?php
// Compile the same workload with phase 19 and phase 20.
#[Native]
class Sample {
    public uint16 $id;
    public function __construct(int $id) {
        $this->id = $id;
    }
}

function query(std::vector<uint16> $ids, std::vector<Sample> $rows, int $mode, int $limit): int {
    if ($mode === 0) {
        return $ids->filter(fn(uint16 $n): bool => $n % 2 === 1)
                   ->map(fn(uint16 $n): int => $n > $limit ? $limit : $n)
                   ->reduce(fn(int $s, int $x): int => $s + $x, 0);
    }
    if ($mode === 1) {
        return count($ids->map(fn(uint16 $n): uint8 => $n > $limit ? $n * 3 : $n + 7)
                         ->filter(fn(uint8 $x): bool => $x < 64));
    }
    if ($mode === 2) {
        return $ids->filter(fn(uint16 $n): bool => $n > $limit ? $n % 2 === 0 : $n % 4 === 0)
                   ->reduce(fn(int $best, uint16 $x): int => $x > $best ? $x : $best, 0);
    }
    if ($mode === 3) {
        return $rows->filter(fn(Sample $r): bool => $r->id % 2 === 1)
                    ->map(fn(Sample $r): int => $r->id > $limit ? $limit : $r->id)
                    ->reduce(fn(int $s, int $x): int => $s + $x, 0);
    }
    return $rows->map(fn(Sample $r): int => $r->id > $limit ? $limit : $r->id)
                ->filter(fn(int $x): bool => $x >= 1024)->first();
}

function measure(std::vector<uint16> $ids, std::vector<Sample> $rows,
                 int $mode, string $label, int $expected): void {
    $samples = [];
    for ($batch = 0; $batch < 10; ++$batch) {
        $sum = 0;
        $time = hrtime(true);
        for ($i = 0; $i < 5; ++$i) {
            $sum += query($ids, $rows, $mode, 32767);
        }
        $elapsed = hrtime(true) - $time;
        if ($sum !== $expected * 5) {
            throw new RuntimeException('Wrong conditional pipeline result');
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
    // Sum of the first 16,384 odd IDs, then 16,384 copies of the cap, twice.
    $sum = 2 * (16384 * 16384 + 16384 * 32767);
    measure($ids, $rows, 0, 'clamp', $sum);
    // Each branch permutes the low byte, so one quarter of the IDs pass.
    measure($ids, $rows, 1, 'narrow', 32768);
    measure($ids, $rows, 2, 'maximum', 65534);
    measure($ids, $rows, 3, 'native-clamp', $sum);
    measure($ids, $rows, 4, 'native-first', 1024);
}
