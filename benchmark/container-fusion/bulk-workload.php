<?php
// Compile at -O2. Times are milliseconds for 256 passes over 32768 integers.
// Ignore the first row. Both append loops reuse a preallocated destination.
function main(): void {
    $source = std::vector<int>();
    $dest = std::vector<int>();
    $source->reserve(32768);
    $dest->reserve(32768);
    for ($i = std::int(0); $i < 32768; ++$i) {
        $source[] = $i;
    }
    echo "foreach-sum sum foreach-push appendAll\n";
    for ($pass = 0; $pass < 7; ++$pass) {
        $a = std::int(0);
        $b = std::int(0);
        $c = std::int(0);
        $d = std::int(0);
        $t0 = hrtime(true);
        for ($k = std::int(0); $k < 256; ++$k) {
            $source[0] = $k;
            $total = std::int(0);
            foreach ($source as $n) {
                $total += $n;
            }
            $a += $total;
        }
        $t1 = hrtime(true);
        for ($k = std::int(0); $k < 256; ++$k) {
            $source[0] = $k;
            $b += $source->sum();
        }
        $t2 = hrtime(true);
        for ($k = std::int(0); $k < 256; ++$k) {
            $dest->clear();
            foreach ($source as $n) {
                $dest->push($n);
            }
            $c += $dest->count() + $dest[$k] + $dest->last();
        }
        $t3 = hrtime(true);
        for ($k = std::int(0); $k < 256; ++$k) {
            $dest->clear();
            $dest->appendAll($source);
            $d += $dest->count() + $dest[$k] + $dest->last();
        }
        $t4 = hrtime(true);
        if ($a !== 536854528 * 256 + 32640 || $a !== $b || $c !== 65535 * 256 + 32640 + 255 || $c !== $d) {
            throw new RuntimeException('Invalid bulk operation checksum');
        }
        echo ($t1 - $t0) / 1e6, ' ', ($t2 - $t1) / 1e6, ' ',
            ($t3 - $t2) / 1e6, ' ', ($t4 - $t3) / 1e6, "\n";
    }
}
