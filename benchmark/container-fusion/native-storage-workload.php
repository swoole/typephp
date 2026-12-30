<?php
// Compile this workload with each TypePHP / PHPX pair at -O2. The first line
// checks both exits of guarded(). Discard the first timing row and compare
// medians for the same column across builds. Times are in milliseconds.
// Columns: three checksums, fresh vector, explicit clear, fixed-array return.

#[Native]
class Sample {
    public int $id = 7;
}

function fresh(int $n, Sample $row): int {
    $sum = std::int(0);
    for ($i = std::int(0); $i < $n; ++$i) {
        $v = std::vector<Sample>();
        $v[] = $row;
        $sum += $v[0]->id;
    }
    return $sum;
}

function reuse(int $n, Sample $row): int {
    $sum = std::int(0);
    $v = std::vector<Sample>();
    for ($i = std::int(0); $i < $n; ++$i) {
        $v->clear();
        $v[] = $row;
        $sum += $v[0]->id;
    }
    return $sum;
}

#[Native]
function fixed(Sample $row): std::array<Sample, 64> {
    $a = std::array<Sample, 64>();
    $a[63] = $row;
    return $a;
}

function arrays(int $n, Sample $row): int {
    $sum = std::int(0);
    for ($i = std::int(0); $i < $n; ++$i) {
        $a = fixed($row);
        $sum += $a[63]->id;
    }
    return $sum;
}

function guarded(bool $flag, Sample $row): int {
    if ($flag) { $v = std::vector<Sample>([$row]); }
    if (!isset($v)) { return 0; }
    return count($v) + $v[0]->id;
}

function main(): void {
    $row = new Sample();
    echo guarded(false, $row), ' ', guarded(true, $row), "\n";
    for ($i = 0; $i < 9; $i++) {
        $t0 = microtime(true);
        $a = fresh(500000, $row);
        $t1 = microtime(true);
        $b = reuse(500000, $row);
        $t2 = microtime(true);
        $c = arrays(200000, $row);
        $t3 = microtime(true);
        if ($a !== 3500000 || $b !== 3500000 || $c !== 1400000) {
            throw new RuntimeException('Invalid container checksum');
        }
        echo $a, ' ', $b, ' ', $c, ' ', ($t1 - $t0) * 1000, ' ',
            ($t2 - $t1) * 1000, ' ', ($t3 - $t2) * 1000, "\n";
    }
}
