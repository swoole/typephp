<?php
// Compile at -O2 with both compiler revisions. Compare medians after the
// first warm-up row. Times in ms cover guarded reads, early returns and
// forwarding a local result through another function, respectively.
#[Native]
class Sample {
    public int $id = 7;
}

function guarded(bool $bind, Sample $row, int $n): int {
    if ($bind) { $v = std::vector<Sample>([$row, $row]); }
    if (!isset($v) || count($v) < 2) { return 0; }
    $sum = std::int(0);
    for ($i = std::int(0); $i < $n; ++$i) {
        $sum += $v[$i & 1]->id;
    }
    return $sum;
}

#[Native]
function makeGrid(Sample $row, bool $short): std::array<Sample, 64> {
    $grid = std::array<Sample, 64>();
    $grid[0] = $row;
    if ($short) { return $grid; }
    $grid[63] = $row;
    return $grid;
}

#[Native]
function forwardGrid(Sample $row, bool $short): std::array<Sample, 64> {
    if ($short) { return makeGrid($row, true); }
    $result = makeGrid($row, false);
    $result[1] = $row;
    return $result;
}

function measure(Sample $row, bool $forward, int $n): int {
    $sum = std::int(0);
    for ($i = std::int(0); $i < $n; ++$i) {
        $short = ($i & 1) === 0;
        if ($forward) {
            $v = forwardGrid($row, $short);
        } else {
            $v = makeGrid($row, $short);
        }
        $sum += $v[$short ? 0 : 63]->id;
    }
    return $sum;
}

function main(): void {
    $row = new Sample();
    if (guarded(false, $row, 1) !== 0) { throw new RuntimeException('Unbound read'); }
    for ($i = 0; $i < 9; ++$i) {
        $start = hrtime(true);
        $a = guarded(true, $row, 2000000);
        $first = hrtime(true);
        $b = measure($row, false, 200000);
        $second = hrtime(true);
        $c = measure($row, true, 200000);
        $end = hrtime(true);
        if ($a !== 14000000 || $b !== 1400000 || $c !== 1400000) {
            throw new RuntimeException('Invalid checksum');
        }
        echo $a, ' ', $b, ' ', $c, ' ', ($first - $start) / 1e6, ' ',
            ($second - $first) / 1e6, ' ', ($end - $second) / 1e6, "\n";
    }
}
