--TEST--
Built-in count fuses Std pipelines without changing conversions, effects or Native slot checks
--FILE--
<?php
#[Native]
class Row {
    public uint8 $id;
    public function __construct(int $id) {
        $this->id = $id;
    }
    public function touch(): int {
        return ++$this->id;
    }
}

function numbers(): std::vector<uint16> {
    echo "source\n";
    return std::vector<uint16>([100, 200, 300, 400]);
}

function clearForOffset(std::vector<int> $v): int {
    $v->clear();
    return 1;
}

function checkBranch(bool $run, std::array<Row, 3> $slots): void {
    $matrix = std::array<int, [2, 3]>();
    $i = 0;
    $n = $run ? count($matrix[$i++]->slice(0, 1)) : -1;
    var_dump($i, $n);
    try {
        var_dump($run && count($slots->filter(fn(Row $r): bool => true)->slice(0, 1)) > 0);
    } catch (Error $e) {
        echo "checked tail\n";
    }
}

function page(std::vector<Row> $rows, int $offset, int $length): int {
    return count($rows->filter(fn(Row $r): bool => $r->id > 0)->slice($offset, $length));
}

function main(): void {
    $ids = std::vector<uint16>([1, 2, 3, 4, 5, 6]);
    $n = count($ids->filter(fn(uint16 $id): bool => $id % 2 === 1)
                   ->slice(1, 2));
    var_dump($n, $ids->filter(fn(uint16 $id): bool => $id % 2 === 1)->slice(1, 2)->count());
    var_dump(count($ids->map(fn(uint16 $n): uint8 => $n * 10)));
    var_dump(count(numbers()->map(fn(uint16 $n): uint8 => $n * 10)
                            ->filter(fn(uint8 $n): bool => $n > 200)));
    $array = std::array<int, 3>();
    $array[1] = 1;
    var_dump(count($array->map(fn(int $x): float32 => $x + 16777216.0)
                         ->filter(fn(float32 $f): bool => $f === 16777216.0)));
    $hash = std::map<string, int>();
    $hash['x'] = 3;
    $hash['y'] = 4;
    var_dump(count($hash->values()->filter(fn(int $x): bool => $x > 3)));
    var_dump(count($hash->keys()), count($hash->filter(fn(int $x): bool => $x < 0)));
    $tree = std::orderedMap<uint16, int>();
    $tree[8] = 1;
    $tree[2] = 2;
    var_dump(count($tree->keys()->slice(-1)->filter(fn(uint16 $x): bool => $x === 8)));

    $v = std::vector<int>([1, 2, 3]);
    var_dump(count($v->filter(fn(int $x): bool => true)->slice(clearForOffset($v))));
    var_dump(count($v));
    $rows = std::vector<Row>();
    var_dump(page($rows, -2, 1));
    $a = new Row(1);
    $b = new Row(2);
    $rows->push($a);
    $rows->push($b);
    $rows->push($a);
    var_dump(page($rows, -2, 1), page($rows, 0, -1), page($rows, 1, 0));
    var_dump(count($rows->map(fn(Row $r): int => $r->touch())));
    var_dump($a->id, $b->id);
    $slots = std::array<Row, 3>();
    $slots[0] = $a;
    $slots[1] = $b;
    checkBranch(false, $slots);
    checkBranch(true, $slots);
    var_dump(count($slots->slice(0, 2)->filter(fn(Row $r): bool => true)));
    try {
        var_dump(count($slots->map(fn(Row $r): int => $r->id)));
    } catch (Error $e) {
        echo "checked map\n";
    }
    var_dump(count([1, 2, 3]), count([[1, 2]], COUNT_RECURSIVE));
}
?>
--EXPECT--
int(2)
int(2)
int(6)
source
int(2)
int(3)
int(1)
int(2)
int(0)
int(1)
int(2)
int(0)
int(0)
int(1)
int(2)
int(0)
int(3)
int(3)
int(3)
int(0)
int(-1)
bool(false)
int(1)
int(1)
checked tail
int(2)
checked map
int(3)
int(3)
