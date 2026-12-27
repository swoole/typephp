<?php
// Compile this file with phases 22 and 23. The same inputs must give the same totals.
function measure(int $mode, string $label, std::vector<uint32> $ids): void {
    $samples = [];
    for ($batch = 0; $batch < 10; ++$batch) {
        $sum = 0;
        $expected = 0;
        for ($j = 0; $j < 32; ++$j) {
            $k = $batch * 32 + $j;
            if ($mode === 0 || $mode === 1) {
                ++$expected;
            } elseif ($mode === 2 && $k % 2 === 0) {
                ++$expected;
            } elseif ($mode === 3 && $k % 16 >= 10) {
                ++$expected;
            }
        }
        $start = hrtime(true);
        for ($q = 0; $q < 32; ++$q) {
            $x = $batch * 32 + $q;
            $limit = 256 + $x;
            if ($mode === 0) {
                $ok = $ids->filter(fn(uint32 $n): bool => $n >= $limit)->count() > 0;
            } elseif ($mode === 1) {
                $ok = count($ids->filter(fn(uint32 $n): bool => $n >= $limit)) >= 10;
            } elseif ($mode === 2) {
                $ceiling = $limit + 10 + $x % 2;
                $ok = $ids->filter(fn(uint32 $n): bool => $n >= $limit && $n < $ceiling)->count() === 10;
            } elseif ($mode === 3) {
                $late = 131072 - $x % 16;
                $ok = 10 <= $ids->filter(fn(uint32 $n): bool => $n >= $late)->count();
            } else {
                $absent = 131072 + $x;
                $ok = count($ids->filter(fn(uint32 $n): bool => $n >= $absent)) !== 0;
            }
            if ($ok) { ++$sum; }
        }
        $elapsed = hrtime(true) - $start;
        if ($sum !== $expected) {
            throw new RuntimeException('Wrong count comparison result');
        }
        if ($batch > 0) {
            $samples[] = $elapsed / 32000.0;
        }
    }
    sort($samples);
    printf("%s %d %.3f us/query\n", $label, $mode, $samples[4]);
}

function main(): void {
    $ids = std::vector<uint32>();
    $ids->reserve(131072);
    for ($i = 0; $i < 131072; ++$i) { $ids->push($i); }
    measure(0, 'first', $ids);
    measure(1, 'ten', $ids);
    measure(2, 'exact', $ids);
    measure(3, 'late', $ids);
    measure(4, 'miss', $ids);
}
