<?php
// Compile this file with the phase 15 and phase 16 compilers.
#[Native]
class Sample {
    public uint16 $id;
    public function __construct(int $id) {
        $this->id = $id;
    }
}

#[Native]
function queryRows(std::vector<Sample> $rows, Sample $needle, int $mode): int {
    if ($mode === 0) {
        $first = $rows->filter(fn(Sample $r): bool => $r->id % 2 === 1)->first();
        return $first->id;
    }
    if ($mode === 1) {
        $last = $rows->filter(fn(Sample $r): bool => $r->id % 2 === 1)->last();
        return $last->id;
    }
    if ($mode === 2) {
        return $rows->filter(fn(Sample $r): bool => $r->id % 2 === 1)->isEmpty() ? 1 : 0;
    }
    if ($mode === 3) {
        return $rows->filter(fn(Sample $r): bool => $r->id % 2 === 1)->contains($needle) ? 1 : 0;
    }
    return $rows->filter(fn(Sample $r): bool => $r->id % 2 === 1)->indexOf($needle);
}

function measureRows(std::vector<Sample> $rows, Sample $needle, int $mode, string $name, int $expected): void {
    $samples = [];
    for ($batch = 0; $batch < 10; ++$batch) {
        $sum = 0;
        $time = hrtime(true);
        for ($i = 0; $i < 5; ++$i) {
            $sum += queryRows($rows, $needle, $mode);
        }
        $elapsed = hrtime(true) - $time;
        if ($sum !== $expected * 5) {
            throw new RuntimeException('Native query result mismatch');
        }
        if ($batch > 0) {
            $samples[] = $elapsed / 5000.0;
        }
    }
    sort($samples);
    printf("%s %d %.3f us/query\n", $name, $expected, $samples[4]);
}

function main(): void {
    $rows = std::vector<Sample>();
    $rows->reserve(131072);
    for ($i = 0; $i < 131072; ++$i) {
        $rows->push(new Sample($i & 65535));
    }
    $target = $rows[2047];
    measureRows($rows, $target, 0, 'first', 1);
    measureRows($rows, $target, 1, 'last', 65535);
    measureRows($rows, $target, 2, 'isEmpty', 0);
    measureRows($rows, $target, 3, 'contains', 1);
    measureRows($rows, $target, 4, 'indexOf', 1023);
    measureRows($rows, new Sample(2047), 4, 'indexOf-miss', -1);
}
