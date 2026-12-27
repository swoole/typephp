<?php
// Compile the same workload with phase 21 and phase 22.
#[Native]
class Sample {
    public uint16 $id;
    public function __construct(int $id) {
        $this->id = $id;
    }
}

function measure(int $mode, string $label): void {
    $rows = std::vector<Sample>();
    $rows->reserve(131072);
    for ($i = 0; $i < 131072; ++$i) {
        $rows->push(new Sample($i & 65535));
    }
    $samples = [];
    for ($batch = 0; $batch < 10; ++$batch) {
        $sum = 0;
        $expected = 0;
        for ($j = 0; $j < 16; ++$j) {
            $start = 256 + $batch * 16 + $j;
            if ($mode === 0) {
                $expected += $start;
            } elseif ($mode === 1) {
                $expected += 1024;
            } elseif ($mode === 2) {
                $expected += $start + 32;
            } else {
                $expected += 2 * (65536 - $start);
            }
        }
        $time = hrtime(true);
        for ($q = 0; $q < 16; ++$q) {
            $limit = 256 + $batch * 16 + $q;
            if ($mode === 0) {
                $first = $rows->filter(fn(Sample $r): bool => $r->id >= $limit)->first();
                $sum += $first->id;
            } elseif ($mode === 1) {
                $sum += $rows->filter(fn(Sample $r): bool => $r->id % 2 === 1)
                             ->slice($limit, 1024)->count();
            } elseif ($mode === 2) {
                $hit = $rows->filter(fn(Sample $r): bool => $r->id >= $limit)[32];
                $sum += $hit->id;
            } else {
                $sum += $rows->filter(fn(Sample $r): bool => $r->id >= $limit)->count();
            }
        }
        $elapsed = hrtime(true) - $time;
        if ($sum !== $expected) {
            throw new RuntimeException('Wrong Native query result');
        }
        if ($batch > 0) {
            $samples[] = $elapsed / 16000.0;
        }
    }
    sort($samples);
    printf("%s %d %.3f us/query\n", $label, $mode, $samples[4]);
}

function main(): void {
    measure(0, 'first');
    measure(1, 'page');
    measure(2, 'index');
    measure(3, 'full-count');
}
