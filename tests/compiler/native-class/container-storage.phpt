--TEST--
Native storage reuse keeps fresh vector contents, fixed-array snapshots and guarded reads
--FILE--
<?php
#[Native]
class Entry {
    public function __construct(public int $id) {}
}

function capacity(std::vector<Entry> $items): int {
    return $items->capacity();
}

function vectors(int $n): void {
    for ($i = 0; $i < $n; ++$i) {
        $v = std::vector<Entry>();
        var_dump(empty($v), isset($v[0]));
        $limit = $i === 1 ? 128 : 1;
        for ($j = 0; $j < $limit; ++$j) {
            $v[] = new Entry($i + $j);
        }
        echo $v[0]->id, ' ', $v[$limit - 1]->id, "\n";
        $visible = std::vector<Entry>();
        $borrowed = std::vector<Entry>();
        echo $visible->capacity(), ' ', capacity($borrowed), "\n";
        $visible[] = $v[0];
        $borrowed[] = $v[0];
    }
    var_dump(isset($v));
}

#[Native]
function grid(Entry $row): std::array<Entry, [2, 2]> {
    $grid = std::array<Entry, [2, 2]>();
    $grid[1][0] = $row;
    return $grid;
}

#[Native]
function snapshot(Entry $row): std::array<Entry, 2> {
    $items = std::array<Entry, 2>([$row, $row]);
    try { return $items; } finally { $items->clear(); }
}

function guarded(bool $bind): int {
    if ($bind) { $v = std::vector<Entry>([new Entry(5)]); }
    if (!isset($v)) { return -1; }
    return $v[0]->id;
}

function main(): void {
    vectors(0);
    vectors(3);
    $e = new Entry(9);
    $a = grid($e);
    $b = snapshot($e);
    $e->id = 11;
    var_dump(isset($a[0][0]));
    echo $a[1][0]->id, ' ', $b[1]->id, "\n";
    echo guarded(false), ' ', guarded(true), "\n";
}
?>
--EXPECT--
bool(false)
bool(true)
bool(false)
0 0
0 0
bool(true)
bool(false)
1 128
0 0
bool(true)
bool(false)
2 2
0 0
bool(true)
bool(false)
11 11
-1 5
