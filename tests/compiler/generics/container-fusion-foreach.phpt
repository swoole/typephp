--TEST--
Fused foreach preserves keys, captures, storage, control flow and eager fallback semantics
--FILE--
<?php
#[Native]
class Item {
    public int $id = 4;
}
function firstEven(std::vector<uint8> $v): int {
    foreach ($v->filter(fn(uint8 $n): bool => $n % 2 === 0) as $n) {
        return $n;
    }
    return -1;
}
function mark(int $n): int {
    echo "m", $n;
    return $n;
}
function clearAlias(std::vector<int> $alias): void {
    $alias->clear();
}
function main(): void {
    $v = std::vector<uint8>([1, 100, 2, 200, 3, 4]);
    $sum = 0;
    $factor = 10;
    foreach ($v->filter(fn(uint8 $x): bool => $x > 1)
               ->map(fn(uint8 $x): uint8 => $x * $factor) as $i => $value) {
        ++$factor;
        if ($i === 1) {
            continue;
        }
        $sum += $value;
        if ($i === 2) {
            break;
        }
    }
    var_dump($sum, $i, $value, $factor, firstEven($v));
    foreach ($v->filter(fn(uint8 $n): bool => false) as $i => $value) {
        ++$sum;
    }
    var_dump($i, $value);
    $total = 0;
    for ($pass = 0; $pass < 2; ++$pass) {
        foreach ($v->slice(-5)->filter(fn(uint8 $n): bool => $n > 2)
                   ->slice(1, 2)->map(fn(uint8 $n): int => $n + 1) as $idx => $num) {
            $total += $idx + $num;
        }
    }
    var_dump($total);
    $a = std::array<float32, 2>([16777216.0, 0.5]);
    $f = 0.0;
    foreach ($a->map(fn(float32 $x): float32 => $x + 1.0)
               ->map(fn(float32 $x): float => $x + 1.0) as $x) {
        $f += $x;
    }
    var_dump($f === 16777219.5);
    $tree = std::orderedMap<uint16, uint8>();
    $tree[30] = 4;
    $tree[10] = 1;
    $tree[20] = 3;
    $s = 0;
    foreach ($tree->filter(fn(uint8 $n): bool => $n > 1)
                  ->map(fn(uint8 $n): uint16 => $n * 100) as $key => $n) {
        $s += $key + $n;
    }
    foreach ($tree->keys()->slice(-2) as $pos => $k) {
        $s += $pos * $k;
    }
    var_dump($s);
    $m = std::map<uint8, uint16>();
    $m[2] = 7;
    $m[9] = 5;
    $m[4] = 3;
    $projection = $m->values();
    $tail = 0;
    foreach ($m->values()->slice(1) as $j => $v1) {
        $tail += $j * $v1;
    }
    var_dump($tail === $projection[2]);
    $numbers = std::vector<int>([1, 2, 3]);
    foreach ($numbers->map(fn(int $n): int => mark($n)) as $item) {
        break;
    }
    echo "\n";
    $snapshot = 0;
    foreach ($numbers->filter(fn(int $n): bool => true) as $item) {
        clearAlias($numbers);
        $snapshot += $item;
    }
    var_dump($snapshot, $numbers->count());
    $slots = std::array<Item, 2>();
    $slots[0] = new Item();
    try {
        foreach ($slots->map(fn(Item $obj): int => $obj->id) as $id) {
            break;
        }
    } catch (Error $e) {
        echo "checked later slot\n";
    }
}
?>
--EXPECT--
int(440)
int(2)
int(208)
int(13)
int(100)
int(2)
int(208)
int(412)
bool(true)
int(780)
bool(true)
m1m2m3
int(6)
int(0)
checked later slot
