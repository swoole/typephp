<?php
// Compile the same file at -O2 with both revisions. Each column measures
// 200,000 create/write/read/destroy cycles in ms. Discard the first row.
function vectorValue(int $i): int {
    $v = std::vector<int>();
    $v[] = $i;
    return $v[0];
}

function arrayValue(int $i): int {
    $grid = std::array<int, 64>();
    $grid[$i & 63] = $i;
    return $grid[$i & 63] + $grid[($i + 1) & 63];
}

function mapValue(int $i): int {
    $map = std::map<string, int>();
    $map['k'] = $i;
    return $map['k'];
}

function orderedValue(int $i): int {
    $tree = std::orderedMap<string, int>();
    $tree['k'] = $i;
    return $tree['k'];
}

function main(): void {
    echo "vector array map orderedMap\n";
    for ($pass = 0; $pass < 7; ++$pass) {
        $v = std::int(0);
        $a = std::int(0);
        $m = std::int(0);
        $o = std::int(0);
        $t0 = hrtime(true);
        for ($i = std::int(0); $i < 200000; ++$i) { $v += vectorValue($i); }
        $t1 = hrtime(true);
        for ($i = std::int(0); $i < 200000; ++$i) { $a += arrayValue($i); }
        $t2 = hrtime(true);
        for ($i = std::int(0); $i < 200000; ++$i) { $m += mapValue($i); }
        $t3 = hrtime(true);
        for ($i = std::int(0); $i < 200000; ++$i) { $o += orderedValue($i); }
        $t4 = hrtime(true);
        if ($v !== 19999900000 || $a !== 19999900000 || $m !== 19999900000 || $o !== 19999900000) {
            throw new RuntimeException('Invalid container checksum');
        }
        echo ($t1 - $t0) / 1e6, ' ', ($t2 - $t1) / 1e6, ' ',
            ($t3 - $t2) / 1e6, ' ', ($t4 - $t3) / 1e6, "\n";
    }
}
