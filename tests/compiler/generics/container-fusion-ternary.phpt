--TEST--
Std fusion preserves ternary branch selection, scalar conversions, Native checks and effect order
--FILE--
<?php
#[Native]
class Row {
    public uint8 $id;
    public function __construct(int $id) {
        $this->id = $id;
    }
}

function trace(int $x): int {
    echo "map ", $x, "\n";
    return $x;
}

function keep(int $x): bool {
    echo "test ", $x, "\n";
    return $x > 0;
}

function main(): void {
    $values = std::vector<int>([-2, 0, 3, 125]);
    $limit = 100;
    $total = $values->filter(fn(int $n): bool => $n > 0)
                    ->map(fn(int $n): int => $n > $limit ? $limit : $n)
                    ->reduce(fn(int $sum, int $n): int => $sum + $n, 0);
    var_dump($total);
    $positive = false;
    $max = $values->filter(fn(int $n): bool => $positive ? $n > 0 : $n <= 0)
                  ->reduce(fn(int $m, int $n): int => $m < $n ? $n : $m, -10);
    var_dump($max);
    $out = $values->map(fn(int $n): int => $n < 0 ? -1 : ($n === 0 ? 0 : 1))
                  ->map(fn(int $n): int => $n ?: 7);
    var_dump($out[0], $out[1], $out[2], $out[3]);
    // The unselected branch must not evaluate a remainder with a zero divisor.
    $mod = $values->map(fn(int $n): int => $n === 0 ? 11 : 20 % $n)
                  ->reduce(fn(int $s, int $n): int => $s + $n, 0);
    var_dump($mod);

    $bytes = std::vector<uint8>([10, 100, 200]);
    $nonzero = count($bytes->map(fn(uint8 $x): uint8 => $x < 100 ? 0 : $x * 10)
                           ->filter(fn(uint8 $x): bool => $x > 220));
    var_dump($nonzero);
    $a = std::array<int, 3>([0, 1, 2]);
    var_dump($a->map(fn(int $x): float32 => $x > 0 ? 16777216.0 + $x : 0.0)
               ->filter(fn(float32 $x): bool => $x === 16777216.0)->count());
    $names = std::vector<string>(['0', '', 'ok']);
    var_dump($names->map(fn(string $x): string => $x ?: 'none')
                   ->filter(fn(string $x): bool => $x === 'none')->count());
    $tree = std::orderedMap<uint16, int>();
    $tree[10] = 3;
    $tree[20] = 0;
    $tree[30] = 4;
    $offset = -2;
    $last = $tree->values()->filter(fn(int $n): bool => $n === 0 ? false : $n < 5)
                 ->slice($offset)->map(fn(int $n): int => $n % 2 === 0 ? 2 * $n : $n)[1];
    var_dump($last);

    $rows = std::vector<Row>();
    $a1 = new Row(2);
    $b = new Row(5);
    $rows->push($a1);
    $rows->push($b);
    $hit = $rows->filter(fn(Row $r): bool => $r === $a1 ? false : $r->id > 3)->first();
    var_dump($hit === $b);
    $sum = 0;
    foreach ($rows->map(fn(Row $r): int => $r->id > 2 ? 9 : $r->id) as $item) {
        $sum += $item;
    }
    var_dump($sum);
    $slots = std::array<Row, 2>();
    $slots[0] = $a1;
    try {
        var_dump($slots->map(fn(Row $r): int => $r->id > 0 ? 1 : 0)->first());
    } catch (Error $e) {
        echo "checked tail\n";
    }
    var_dump($rows->map(fn(Row $r): int => $r->id > 2 ? ++$r->id : 0)->first());
    var_dump($a1->id, $b->id);
    $small = std::vector<int>([1, 2, 3]);
    var_dump($small->map(fn(int $n): int => $n === 2 ? 0 : trace($n))
                   ->filter(fn(int $n): bool => keep($n))->first());
}
?>
--EXPECT--
int(103)
int(0)
int(-1)
int(7)
int(1)
int(1)
int(33)
int(1)
int(1)
int(2)
int(8)
bool(true)
int(11)
checked tail
int(0)
int(2)
int(6)
map 1
map 3
test 1
test 0
test 3
int(1)
