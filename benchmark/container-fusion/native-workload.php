<?php
// The same Native objects and arithmetic are used on both paths.
#[Native]
class Sample {
    public uint16 $id;
    public function __construct(int $id) {
        $this->id = $id;
    }
}

#[Native]
function countRows(std::vector<Sample> $rows, bool $fused): int {
    if ($fused) {
        return $rows->filter(fn(Sample $r): bool => $r->id < 32768)->count();
    }
    $kept = $rows->filter(fn(Sample $r): bool => $r->id < 32768);
    return $kept->count();
}

#[Native]
function sumRows(std::vector<Sample> $rows, bool $fused): int {
    if ($fused) {
        return $rows->filter(fn(Sample $r): bool => $r->id < 32768)
                    ->map(fn(Sample $r): uint16 => $r->id * 3)
                    ->reduce(fn(int $s, uint16 $n): int => $s + $n, 0);
    }
    $kept = $rows->filter(fn(Sample $r): bool => $r->id < 32768);
    $ids = $kept->map(fn(Sample $r): uint16 => $r->id * 3);
    return $ids->reduce(fn(int $s, uint16 $n): int => $s + $n, 0);
}

function measureRows(std::vector<Sample> $rows, bool $sum, bool $fused): float {
    $check = 0;
    $start = hrtime(true);
    for ($i = 0; $i < 5; ++$i) {
        $check += $sum ? sumRows($rows, $fused) : countRows($rows, $fused);
    }
    $elapsed = hrtime(true) - $start;
    $expected = $sum ? 1789558784 : 65536;
    if ($check !== $expected * 5) {
        throw new RuntimeException('Native pipeline result mismatch');
    }
    return $elapsed / 5000000.0;
}

function compareRows(std::vector<Sample> $rows, bool $sum): void {
    $staged = [];
    $fused = [];
    for ($i = 0; $i < 10; ++$i) {
        if (($i & 1) === 0) {
            $s = measureRows($rows, $sum, false);
            $f = measureRows($rows, $sum, true);
        } else {
            $f = measureRows($rows, $sum, true);
            $s = measureRows($rows, $sum, false);
        }
        if ($i > 0) {
            $staged[] = $s;
            $fused[] = $f;
        }
    }
    sort($fused);
    sort($staged);
    printf("%s staged %.3f ms  fused %.3f ms  %.2fx\n",
        $sum ? 'Native sum' : 'Native count', $staged[4], $fused[4], $staged[4] / $fused[4]);
}

function main(): void {
    $rows = std::vector<Sample>();
    $rows->reserve(131072);
    for ($i = 0; $i < 131072; ++$i) {
        $rows->push(new Sample($i & 65535));
    }
    compareRows($rows, false);
    compareRows($rows, true);
}
