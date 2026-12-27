--TEST--
Two adjacent Std consumers share one traversal while preserving seeds, widths and Native checks
--FILE--
<?php
#[Native]
class Row {
    public uint16 $id;
    public function __construct(int $id) { $this->id = $id; }
}

function nativeTotals(std::vector<Row> $rows): void {
    $kept = $rows->filter(fn(Row $r): bool => $r->id > 0);
    $sum = $kept->reduce(fn(int $sum, Row $r): int => $sum + $r->id, 1);
    $n = count($kept);
    var_dump($sum, $n);
}

function clearSeed(std::vector<int> $v): int {
    $v->clear();
    return 5;
}

function main(): void {
    $v = std::vector<int>([1, 2, 3, 4, 5]);
    $threshold = 2;
    $bias = 10;
    $selected = $v->filter(fn(int $n): bool => $n > $threshold);
    $count = $selected->count();
    $sum = $selected->reduce(fn(int $sum, int $n): int => $sum + $n, $bias);
    var_dump($count, $sum);

    $page = $v->filter(fn(int $n): bool => $n > 1)->slice(-2);
    $total = $page->reduce(fn(int $s, int $n): int => $s + $n, 0);
    $weighted = $page->reduce(fn(int $s, int $n): int => $s * $bias + $n, 0);
    var_dump($total, $weighted);

    $a = std::array<uint8, 3>([100, 200, 3]);
    $mapped = $a->map(fn(uint8 $n): uint8 => $n * 10)->filter(fn(uint8 $x): bool => $x > 200);
    $narrow = $mapped->reduce(fn(uint8 $s, uint8 $n): uint8 => $s + $n, 250);
    $rounded = $mapped->reduce(fn(float32 $s, uint8 $n): float32 => $s + 1.0, 16777216.0);
    var_dump($narrow, $rounded === 16777216.0);

    $none = $a->filter(fn(uint8 $n): bool => $n > 250);
    $size = count($none);
    $empty = $none->reduce(fn(uint8 $s, uint8 $n): uint8 => $s + $n, 260);
    var_dump($size, $empty);

    $positive = $v->filter(fn(int $x): bool => $x > 0);
    $negativeSeed = $positive->reduce(fn(int $s, int $x): int => $s + $x, -1);
    $positiveCount = $positive->count();
    var_dump($negativeSeed, $positiveCount);

    $rows = std::vector<Row>();
    $rows->push(new Row(7));
    $rows->push(new Row(8));
    nativeTotals($rows);
    // Both slots share one object. The second reduction must observe both writes.
    $alias = new Row(1);
    $objects = std::vector<Row>([$alias, $alias]);
    $stored = $objects->filter(fn(Row $r): bool => true);
    $changed = $stored->reduce(fn(int $s, Row $r): int => $s + ++$r->id, 0);
    $observed = $stored->reduce(fn(int $s, Row $r): int => $s + $r->id, 0);
    var_dump($changed, $observed);
    $rows[1] = null;
    try {
        nativeTotals($rows);
    } catch (Error $e) { echo "null slot\n"; }

    // The second consumer depends on the first, through its seed or capture.
    $kept = $v->filter(fn(int $n): bool => $n > 2);
    $matches = count($kept);
    $dependent = $kept->reduce(fn(int $s, int $n): int => $s + $n * $matches, 0);
    var_dump($matches, $dependent);
    $small = $v->filter(fn(int $n): bool => $n < 3);
    $len = $small->count();
    $seeded = $small->reduce(fn(int $s, int $n): int => $s + $n, $len);
    var_dump($len, $seeded);

    // Effects must see the fully materialized result.
    $snapshot = $v->filter(fn(int $n): bool => true);
    $original = $snapshot->count();
    $result = $snapshot->reduce(fn(int $s, int $n): int => $s + $n, clearSeed($v));
    var_dump($original, $result, $v->count());
}
?>
--EXPECT--
int(3)
int(22)
int(9)
int(45)
int(178)
bool(true)
int(0)
int(4)
int(14)
int(5)
int(16)
int(2)
int(5)
int(6)
null slot
int(3)
int(36)
int(2)
int(5)
int(5)
int(20)
int(0)
