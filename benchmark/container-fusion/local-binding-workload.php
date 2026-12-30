<?php
// Each column times 200,000 loop iterations in ms. Discard the first row.
function vectorLoop(int $n): int {
    $sum = std::int(0);
    for ($i = std::int(0); $i < $n; ++$i) {
        $v = std::vector<int>();
        $v[] = $i;
        $sum += $v[0];
    }
    return $sum;
}

function arrayLoop(int $n): int {
    $sum = std::int(0);
    for ($i = std::int(0); $i < $n; ++$i) {
        $a = std::array<int, 64>();
        $a[$i & 63] = $i;
        $sum += $a[$i & 63] + $a[($i + 1) & 63];
        unset($a);
    }
    return $sum;
}

function mapLoop(int $n): int {
    $sum = std::int(0);
    for ($i = std::int(0); $i < $n; ++$i) {
        $m = std::map<string, int>();
        $m['key'] = $i;
        $sum += $m['key'];
    }
    return $sum;
}

function orderedLoop(int $n): int {
    $sum = std::int(0);
    for ($i = std::int(0); $i < $n; ++$i) {
        if ($i & 1) {
            $tree = std::orderedMap<string, int>(['key' => $i]);
        } else {
            $tree = std::orderedMap<string, int>();
            $tree['key'] = $i;
        }
        $sum += $tree['key'];
    }
    return $sum;
}

function main(): void {
    echo "vector array map orderedMap\n";
    for ($pass = 0; $pass < 7; ++$pass) {
        $t0 = hrtime(true);
        $v = vectorLoop(200000);
        $t1 = hrtime(true);
        $a = arrayLoop(200000);
        $t2 = hrtime(true);
        $m = mapLoop(200000);
        $t3 = hrtime(true);
        $o = orderedLoop(200000);
        $t4 = hrtime(true);
        if ($v !== 19999900000 || $a !== 19999900000 || $m !== 19999900000 || $o !== 19999900000) {
            throw new RuntimeException('Invalid container checksum');
        }
        echo ($t1 - $t0) / 1e6, ' ', ($t2 - $t1) / 1e6, ' ',
            ($t3 - $t2) / 1e6, ' ', ($t4 - $t3) / 1e6, "\n";
    }
}
