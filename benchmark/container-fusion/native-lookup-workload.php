<?php
// Compile this file with the phase 16 and phase 17 compilers.
#[Native]
class Sample {
    public uint16 $id;
    public function __construct(int $id) {
        $this->id = $id;
    }
}

#[Native]
function lookup(std::vector<Sample> $rows, std::map<uint32, Sample> $table,
                Sample $fallback, int $mode, int $key): int {
    if ($mode === 0) {
        return $rows->map(fn(Sample $r): uint16 => $r->id * 3)[$key];
    }
    if ($mode === 1) {
        $hit = $rows->filter(fn(Sample $r): bool => $r->id % 2 === 1)[$key];
        return $hit->id;
    }
    if ($mode === 2) {
        return $rows->filter(fn(Sample $r): bool => $r->id % 2 === 1)->keyExists($key) ? 1 : 0;
    }
    if ($mode === 3) {
        $value = $rows->filter(fn(Sample $r): bool => $r->id % 2 === 1)->getOrDefault($key, $fallback);
        return $value->id;
    }
    if ($mode === 4) {
        $item = $table->filter(fn(Sample $r): bool => $r->id % 2 === 1)[$key];
        return $item->id;
    }
    return $table->filter(fn(Sample $r): bool => $r->id % 2 === 1)->keyExists($key) ? 1 : 0;
}

function measure(std::vector<Sample> $rows, std::map<uint32, Sample> $table,
                 int $mode, string $name, int $key, int $expected): void {
    $fallback = new Sample(42);
    $samples = [];
    for ($batch = 0; $batch < 10; ++$batch) {
        $sum = 0;
        $start = hrtime(true);
        for ($i = 0; $i < 5; ++$i) {
            $sum += lookup($rows, $table, $fallback, $mode, $key);
        }
        $elapsed = hrtime(true) - $start;
        if ($sum !== $expected * 5) {
            throw new RuntimeException('Native lookup result mismatch');
        }
        if ($batch > 0) {
            $samples[] = $elapsed / 5000.0;
        }
    }
    sort($samples);
    printf("%s %d %.3f us/query\n", $name, $key, $samples[4]);
}

function main(): void {
    $rows = std::vector<Sample>();
    $table = std::map<uint32, Sample>();
    $rows->reserve(131072);
    for ($i = 0; $i < 131072; ++$i) {
        $row = new Sample($i & 65535);
        $rows->push($row);
        if ($i < 32768) {
            $table[$i] = $row;
        }
    }
    measure($rows, $table, 0, 'mapped', 32768, 32768);
    measure($rows, $table, 1, 'filtered', 1023, 2047);
    measure($rows, $table, 2, 'exists', 1023, 1);
    measure($rows, $table, 3, 'default-hit', 1023, 2047);
    measure($rows, $table, 3, 'default-miss', 65536, 42);
    measure($rows, $table, 4, 'map-hit', 2047, 2047);
    measure($rows, $table, 5, 'map-rejected', 2048, 0);
}
