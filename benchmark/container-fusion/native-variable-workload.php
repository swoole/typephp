<?php
// Compile the same workload with phase 23 and phase 25.
#[Native]
class Sample {
    public uint16 $id;
}

function measure(int $mode, string $label, Sample $seed): void {
    $rows = std::vector<Sample>();
    $rows->reserve(131072);
    for ($i = 0; $i < 131072; ++$i) {
        $row = new Sample();
        $row->id = $i & 65535;
        $rows->push($row);
    }
    $shared = std::vector<Sample>(131072);
    $shared->fill($seed);
    // Keep the first hit away from the timer's resolution.
    $zero = new Sample();
    $zero->id = 0;
    for ($k = 0; $k < 1024; ++$k) {
        $shared[$k] = $zero;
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
            } elseif ($mode === 4) {
                $expected += 1000;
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
            } elseif ($mode === 4) {
                $match = $shared->filter(fn(Sample $r): bool => $r->id >= $limit)->first();
                $sum += $match->id;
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
    $seed = new Sample();
    $seed->id = 1000;
    measure(0, 'first', $seed);
    measure(1, 'page', $seed);
    measure(2, 'index', $seed);
    measure(3, 'full-count', $seed);
    measure(4, 'parameter', $seed);
}
