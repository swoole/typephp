--TEST--
Fused getOrDefault and keyExists use output positions, preserve map keys and eagerly evaluate arguments
--FILE--
<?php
#[Native]
class Record {
    public int $id = 42;
}
function numbers(): std::vector<int> {
    echo "source\n";
    return std::vector<int>([1, 2, 3, 4, 5, 6]);
}
function window(std::vector<int> $v, int $start, int $limit, int $pos): void {
    var_dump($v->filter(fn(int $n): bool => $n % 2 === 0)->slice($start, $limit)->keyExists($pos));
    var_dump($v->filter(fn(int $n): bool => $n % 2 === 0)->slice($start, $limit)
               ->map(fn(int $n): int => $n * 10)->getOrDefault($pos, -1));
}
function resetSource(std::vector<int> $v): int {
    echo "default\n";
    $v->clear();
    return 99;
}
function visit(int $x): int {
    echo $x;
    return $x;
}
function main(): void {
    $v = numbers();
    var_dump($v->filter(fn(int $x): bool => $x > 3)->keyExists(2));
    var_dump($v->filter(fn(int $x): bool => $x > 3)->keyExists(3));
    var_dump($v->filter(fn(int $x): bool => $x > 3)->getOrDefault(1, 99));
    var_dump($v->filter(fn(int $x): bool => $x > 6)->getOrDefault(0, 99));
    var_dump($v->map(fn(int $x): int => $x + 1)->keyExists(-1));
    var_dump($v->slice(-3)->getOrDefault(-1, -8), $v->slice(-3)->getOrDefault(2, -8));
    var_dump($v->slice(3, 0)->keyExists(0));
    window($v, 1, 2, 1);
    window($v, -2, 2, 1);
    window($v, 0, -1, 2);
    window($v, 1, 0, 0);
    $a = std::array<uint8, 4>([1, 100, 2, 200]);
    var_dump($a->map(fn(uint8 $n): uint8 => $n * 10)->getOrDefault(3, 300));
    var_dump($a->filter(fn(uint8 $n): bool => $n >= 100)->getOrDefault(2, 300));
    var_dump($a->filter(fn(uint8 $n): bool => $n >= 100)
               ->map(fn(uint8 $n): uint16 => $n * 10)->getOrDefault(1, 0));
    $f = std::vector<float32>([1.0, 16777216.0]);
    var_dump($f->slice(1)->map(fn(float32 $n): float32 => $n + 1.0)->getOrDefault(0, 0.0) === 16777216.0);
    var_dump($f->filter(fn(float32 $n): bool => false)->getOrDefault(0, 16777217.0) === 16777216.0);
    $words = std::vector<string>(['skip', 'a', 'b']);
    var_dump($words->filter(fn(string $s): bool => $s !== 'skip')->getOrDefault(1, 'missing'));
    $bits = std::vector<bool>([false, true]);
    var_dump($bits->slice(-1)->getOrDefault(0, false));
    $empty = std::vector<int>();
    var_dump($empty->map(fn(int $x): int => $x * 2)->getOrDefault(0, 11));
    $tree = std::orderedMap<string, uint8>();
    $tree['b'] = 200;
    $tree['a'] = 1;
    var_dump($tree->filter(fn(uint8 $x): bool => $x > 1)->keyExists('a'));
    var_dump($tree->filter(fn(uint8 $x): bool => $x > 1)->keys()->getOrDefault(0, 'none'));
    var_dump($tree->map(fn(uint8 $x): uint16 => $x * 10)->getOrDefault('b', 0));
    $map = std::map<uint16, int>();
    $map[65535] = 7;
    $map[3] = 4;
    var_dump($map->filter(fn(int $x): bool => $x > 5)->keyExists(-1));
    var_dump($map->filter(fn(int $x): bool => $x > 5)->map(fn(int $x): int => $x * 2)->getOrDefault(-1, -1));
    var_dump($map->map(fn(int $x): int => $x + 1)->getOrDefault(4, -9));
    $values = $map->values();
    var_dump($map->values()->getOrDefault(1, 99) === $values[1]);
    $selected = $map->filter(fn(int $x): bool => $x > 0);
    $rebuilt = $selected->values();
    var_dump($map->filter(fn(int $x): bool => $x > 0)->values()->getOrDefault(0, 99) === $rebuilt[0]);
    var_dump($map->keys()->keyExists(2));
    $slots = std::array<Record, 2>();
    $slots[0] = new Record();
    try {
        $slots->map(fn(Record $r): int => $r->id)->keyExists(0);
    } catch (Error $e) { echo "null key\n"; }
    try {
        $slots->map(fn(Record $r): int => $r->id)->getOrDefault(0, 0);
    } catch (Error $e) { echo "null value\n"; }
    $matrix = std::array<int, [2, 2]>([[1, 2], [3, 4]]);
    $i = 0;
    $row = $matrix[$i++]->map(fn(int $x): int => $x + 10)->getOrDefault($i, -1);
    var_dump($i, $row);
    var_dump(numbers()->filter(fn(int $x): bool => $x > 1)->getOrDefault(0, 11));
    $i = 1;
    $value = $v->map(fn(int $x): int => $x * 10)->getOrDefault($i, ++$i);
    var_dump($value, $i);
    $found = $v->map(fn(int $x): int => visit($x))->keyExists(0);
    echo "\n";
    var_dump($found);
    $hit = $v->filter(fn(int $x): bool => $x > 1)->getOrDefault(0, resetSource($v));
    var_dump($hit, $v->count());
}
?>
--EXPECT--
source
bool(true)
bool(false)
int(5)
int(99)
bool(false)
int(-8)
int(6)
bool(false)
bool(true)
int(60)
bool(true)
int(60)
bool(false)
int(-1)
bool(false)
int(-1)
int(208)
int(44)
int(2000)
bool(true)
bool(true)
string(1) "b"
bool(true)
int(11)
bool(false)
string(1) "b"
int(2000)
bool(true)
int(14)
int(-9)
bool(true)
bool(true)
bool(false)
null key
null value
int(1)
int(12)
source
int(2)
int(20)
int(2)
123456
bool(true)
default
int(2)
int(0)
