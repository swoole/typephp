--TEST--
Std count comparisons stop at the decisive match, preserving width, checks and evaluation order
--FILE--
<?php
#[Native]
class Row {
    public int $id = 1;
}

function atLeastTwo(std::vector<int> $v): bool {
    $selected = $v->filter(fn(int $n): bool => $n > 0);
    return 2 <= count($selected);
}

function main(): void {
    $v = std::vector<int>();
    for ($i = 0; $i <= 4; ++$i) {
        // Counts below, at and above the threshold, in both operand orders.
        var_dump($v->filter(fn(int $n): bool => $n > 0)->count() > 2,
                 count($v->filter(fn(int $n): bool => $n > 0)) >= 2,
                 $v->filter(fn(int $n): bool => $n > 0)->count() < 2,
                 count($v->filter(fn(int $n): bool => $n > 0)) <= 2,
                 2 === $v->filter(fn(int $n): bool => $n > 0)->count(),
                 2 !== count($v->filter(fn(int $n): bool => $n > 0)),
                 2 == $v->filter(fn(int $n): bool => $n > 0)->count(),
                 2 != count($v->filter(fn(int $n): bool => $n > 0)),
                 atLeastTwo($v));
        $v->push($i + 1);
    }
    var_dump(0 < $v->filter(fn(int $x): bool => $x === 1)->count(),
             0 >= count($v->filter(fn(int $x): bool => $x < 0)),
             2 > count($v->filter(fn(int $x): bool => $x > 4)),
             $v->filter(fn(int $x): bool => true)->count() >= 0,
             $v->filter(fn(int $x): bool => true)->count() < 0,
             count($v->filter(fn(int $x): bool => true)) === 9223372036854775807);
    $a = std::array<uint8, 3>([100, 200, 3]);
    var_dump($a->map(fn(uint8 $n): uint8 => $n * 10)->filter(fn(uint8 $n): bool => $n > 200)->count() === 2);
    var_dump(count($v->map(fn(int $n): float32 => $n + 16777216.0)
                     ->filter(fn(float32 $n): bool => $n === 16777216.0)) === 1);
    $map = std::map<string, int>(['a' => 1, 'b' => 2, 'c' => 3]);
    var_dump($map->filter(fn(int $n): bool => $n > 1)->count() >= 2);
    $tree = std::orderedMap<int, int>([7 => 2, 1 => 5, 8 => 3]);
    $offset = 1;
    var_dump(count($tree->keys()->filter(fn(int $n): bool => $n > 0)->slice($offset, 2)) > 1);
    var_dump($v->filter(fn(int $n): bool => $n > 0)->slice(-2)->count() === 2);
    var_dump(count($v->filter(fn(int $n): bool => true)->slice(1, 0)) === 0);

    $rows = std::vector<Row>();
    $rows->push(new Row());
    $rows->push(new Row());
    var_dump($rows->filter(fn(Row $r): bool => $r->id > 0)->count() >= 1);
    var_dump(count($rows->map(fn(Row $r): int => ++$r->id)) > 0, $rows[1]->id);
    $rows[1] = null;
    $enabled = false;
    var_dump($enabled && count($rows->filter(fn(Row $r): bool => true)) > 0);
    try {
        var_dump(count($rows->filter(fn(Row $r): bool => true)) > 0);
    } catch (Error $e) { echo "later null\n"; }
    var_dump($rows->slice(0, 1)->filter(fn(Row $r): bool => true)->count() !== 0);

    $limit = 1;
    var_dump(count($v->filter(fn(int $n): bool => $n <= 1)) === $limit++, $limit);
    var_dump(count([1, 2]) === 2, count([[1]], COUNT_RECURSIVE) === 2);
}
?>
--EXPECT--
bool(false)
bool(false)
bool(true)
bool(true)
bool(false)
bool(true)
bool(false)
bool(true)
bool(false)
bool(false)
bool(false)
bool(true)
bool(true)
bool(false)
bool(true)
bool(false)
bool(true)
bool(false)
bool(false)
bool(true)
bool(false)
bool(true)
bool(true)
bool(false)
bool(true)
bool(false)
bool(true)
bool(true)
bool(true)
bool(false)
bool(false)
bool(false)
bool(true)
bool(false)
bool(true)
bool(true)
bool(true)
bool(true)
bool(false)
bool(false)
bool(false)
bool(true)
bool(false)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(false)
bool(false)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
int(2)
bool(false)
later null
bool(true)
bool(true)
int(2)
bool(true)
bool(true)
