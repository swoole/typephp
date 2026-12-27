--TEST--
Fused std subscript reads preserve positions, storage, exact bounds and eager evaluation
--FILE--
<?php
#[Native]
class Record {
    public int $id = 9;
}
function numbers(): std::vector<int> {
    echo "source\n";
    return std::vector<int>([1, 2, 3, 4, 5, 6]);
}
function resetSource(std::vector<int> $v): int {
    $v->clear();
    return 1;
}
function mark(int $x): int {
    echo $x;
    return $x;
}
function page(std::vector<int> $v, int $offset, int $length, int $pos): void {
    try {
        $value = $v->filter(fn(int $n): bool => $n % 2 === 0)
                   ->slice($offset, $length)->map(fn(int $n): bool => $n > 3)[$pos];
        var_dump($value);
    } catch (Error $e) {
        echo $e->getMessage(), "\n";
    }
}
function main(): void {
    $v = numbers();
    $pos = 1;
    var_dump($v->map(fn(int $x): int => $x * 2)[$pos + 1]);
    var_dump($v->filter(fn(int $x): bool => $x > 2)[$pos]);
    var_dump($v->slice(-4, 3)->filter(fn(int $x): bool => $x > 3)->map(fn(int $x): int => $x + 1)[1]);
    var_dump($v->filter(fn(int $x): bool => $x > 1)->slice(1, 2)[0]);
    page($v, 1, 2, 0);
    page($v, -3, 2, 0);
    page($v, -2, 2, 2);
    page($v, 0, 5, 3);
    page($v, 0, 0, 0);
    try {
        $bad = $v->slice(1, 2)[2];
    } catch (Error $e) { echo $e->getMessage(), "\n"; }
    try {
        $bad = $v->filter(fn(int $x): bool => $x > 4)[-1];
    } catch (Error $e) { echo $e->getMessage(), "\n"; }
    try {
        $bad = $v->filter(fn(int $x): bool => $x > 9)[20];
    } catch (Error $e) { echo $e->getMessage(), "\n"; }
    $a = std::array<uint8, 4>([1, 100, 2, 200]);
    var_dump($a->map(fn(uint8 $n): uint8 => $n * 10)
               ->filter(fn(uint8 $n): bool => $n > 200)
               ->map(fn(uint8 $n): uint16 => $n * 2)[1]);
    $f = std::vector<float32>([1.5, 16777216.0]);
    var_dump($f->map(fn(float32 $n): float32 => $n + 1.0)[1] === 16777216.0);
    $bits = std::vector<bool>([false, true]);
    var_dump($bits->slice(-1)[0]);
    $words = std::vector<string>(['skip', 'yes']);
    var_dump($words->filter(fn(string $s): bool => $s !== 'skip')[0]);
    $m = std::map<uint16, uint8>();
    $m[65535] = 200;
    $m[3] = 4;
    var_dump($m->filter(fn(uint8 $x): bool => $x > 4)->map(fn(uint8 $x): uint8 => $x * 10)[-1]);
    $values = $m->values();
    var_dump($m->values()[1] === $values[1]);
    try {
        $bad = $m->filter(fn(uint8 $n): bool => $n > 4)[3];
    } catch (Error $e) { echo $e->getMessage(), "\n"; }
    $t = std::orderedMap<string, int>();
    $t['b'] = 11;
    $t['a'] = 10;
    var_dump($t->map(fn(int $n): int => $n + 1)['b']);
    var_dump($t->filter(fn(int $n): bool => $n > 10)->keys()[0]);
    try {
        $bad = $t->map(fn(int $n): int => $n + 1)['missing'];
    } catch (Error $e) { echo $e->getMessage(), "\n"; }
    $matrix = std::array<int, [2, 2]>([[1, 2], [3, 4]]);
    $i = 0;
    $row = $matrix[$i++]->map(fn(int $x): int => $x + $i)[$i];
    var_dump($row, $i);
    $i = 0;
    $mapped = $matrix[$i++]->map(fn(int $x): int => $x + $i);
    var_dump($mapped[$i], $i);
    $flag = false;
    if ($flag && numbers()->slice(0)[99] > 0) { echo "wrong\n"; }
    var_dump(numbers()->map(fn(int $x): int => $x + 10)[0]);
    $slots = std::array<Record, 2>();
    $slots[0] = new Record();
    try {
        $bad = $slots->map(fn(Record $r): int => $r->id)[0];
    } catch (Error $e) { echo "checked later slot\n"; }
    $hit = $v->map(fn(int $x): int => mark($x))[0];
    echo "\n";
    $p = 0;
    $snapshot = $v->map(fn(int $x): int => $x + $p)[++$p];
    var_dump($hit, $snapshot, $p);
    $after = $v->map(fn(int $x): int => $x * 10)[resetSource($v)];
    var_dump($after, $v->count());
}
?>
--EXPECT--
source
int(6)
int(4)
int(6)
int(3)
bool(true)
bool(false)
Array index out of bounds: index 2, size 2
Array index out of bounds: index 3, size 3
Array index out of bounds: index 0, size 0
Array index out of bounds: index 2, size 2
Array index out of bounds: index -1, size 2
Array index out of bounds: index 20, size 0
int(416)
bool(true)
bool(true)
string(3) "yes"
int(208)
bool(true)
Undefined std container key
int(12)
string(1) "b"
Undefined std container key
int(3)
int(1)
int(3)
int(1)
source
int(11)
checked later slot
123456
int(1)
int(2)
int(1)
int(20)
int(0)
