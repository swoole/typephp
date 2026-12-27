--TEST--
Fused Map and OrderedMap projection slices preserve iteration order, filtered positions and storage
--FILE--
<?php
#[Native]
class Item {
    public int $id = 9;
}
function tree(): std::orderedMap<string, uint8> {
    echo "source\n";
    $t = std::orderedMap<string, uint8>();
    $t['d'] = 200;
    $t['a'] = 1;
    $t['e'] = 5;
    $t['b'] = 100;
    $t['c'] = 2;
    return $t;
}
function pages(std::orderedMap<string, uint8> $t, int $start, int $limit): void {
    $page = $t->filter(fn(uint8 $x): bool => $x >= 5)->keys()->slice($start, $limit);
    var_dump($page->first(), $page->last());
    $sum = $t->values()->slice(1, -1)->map(fn(uint8 $x): uint16 => $x * 10)
             ->filter(fn(uint16 $x): bool => $x > 100)->slice($start, $limit)
             ->reduce(fn(int $s, uint16 $x): int => $s + $x, 0);
    var_dump($sum);
    var_dump($t->keys()->filter(fn(string $s): bool => $s !== 'a')
               ->slice($start, $limit)->getOrDefault(1, 'missing'));
    var_dump($t->filter(fn(uint8 $n): bool => $n >= 5)
               ->map(fn(uint8 $n): string => 'kept')->values()->slice($start, $limit)->count());
}
function checkHash(std::map<uint16, uint8> $m, int $offset, int $length): void {
    $keys = $m->keys();
    $values = $m->values();
    $expected = $keys->slice($offset, $length);
    $expectedValues = $values->slice($offset, $length);
    $actual = $m->keys()->slice($offset, $length);
    $actualValues = $m->values()->slice($offset, $length);
    if ($actual->count() !== $expected->count() || $actualValues->count() !== $expectedValues->count()) {
        throw new RuntimeException('wrong length');
    }
    for ($i = 0; $i < $actual->count(); ++$i) {
        if ($actual[$i] !== $expected[$i] || $actualValues[$i] !== $expectedValues[$i]) {
            throw new RuntimeException('wrong projection order');
        }
    }
    if (!$actual->isEmpty() && $m->keys()->slice($offset, $length)->last() !== $expected->last()) {
        throw new RuntimeException('wrong last key');
    }
    $filtered = $values->filter(fn(uint8 $n): bool => $n >= 100);
    $part = $filtered->slice($offset, $length);
    $direct = $m->values()->filter(fn(uint8 $n): bool => $n >= 100)->slice($offset, $length);
    if ($direct->count() !== $part->count()) {
        throw new RuntimeException('wrong filtered length');
    }
    for ($i = 0; $i < $direct->count(); ++$i) {
        if ($direct[$i] !== $part[$i]) {
            throw new RuntimeException('wrong filtered order');
        }
    }
}
function clearTree(std::orderedMap<string, uint8> $t): int {
    $t->clear();
    return 1;
}
function main(): void {
    $t = tree();
    $names = $t->keys()->slice(1, 3);
    var_dump($names->first(), $names->last());
    $values = $t->values()->slice(-4, -1)->slice(1);
    var_dump($values->first(), $values->last());
    $values[0] = 99;
    var_dump($t['c']);
    var_dump($t->values()->slice(1, 2)->last());
    var_dump($t->keys()->slice(-2)->indexOf('e'));
    var_dump($t->values()->slice(1, 3)->contains(200));
    var_dump($t->keys()->slice(1, 2)->keyExists(2));
    var_dump($t->values()->slice(-100, 2)->getOrDefault(2, 300));
    var_dump($t->keys()->slice(500)->isEmpty(), $t->values()->slice(0, 0)->count());
    var_dump($t->values()->slice(1, 3)->map(fn(uint8 $n): uint8 => $n * 10)
               ->filter(fn(uint8 $n): bool => $n > 200)->slice(1, 1)->first());
    var_dump($t->filter(fn(uint8 $n): bool => $n >= 5)->keys()->slice(0, 2)->last());
    var_dump(tree()->values()->slice(-1)->first());
    pages($t, 0, 2);
    pages($t, -2, -1);
    $m = std::map<uint16, uint8>();
    checkHash($m, -3, 1);
    try {
        $m->values()->slice(0, 1)->last();
    } catch (UnderflowException $e) { echo "empty\n"; }
    for ($i = 0; $i < 600; ++$i) {
        $m[$i] = $i;
    }
    for ($i = 1; $i < 600; $i += 3) {
        $m->remove($i);
    }
    checkHash($m, 0, 400);
    checkHash($m, 5, 12);
    checkHash($m, -12, -1);
    checkHash($m, -2000, 0);
    checkHash($m, 400, 20);
    var_dump($m->keys()->slice(1, 20)->count());
    $floats = std::orderedMap<int, float32>();
    $floats[1] = 16777216.0;
    var_dump($floats->values()->slice(-1)->map(fn(float32 $x): float32 => $x + 1.0)->first() === 16777216.0);
    $items = std::orderedMap<string, Item>();
    $r = new Item();
    $items['a'] = new Item();
    $items['b'] = $r;
    $result = $items->values()->slice(1, 1);
    var_dump($result->first() === $r);
    var_dump($items->values()->slice(-1)->reduce(fn(int $s, Item $x): int => $s + $x->id, 0));
    $saved = $t->values()->slice(clearTree($t), 1);
    var_dump($saved->first(), $t->count());
}
?>
--EXPECT--
source
string(1) "b"
string(1) "d"
int(2)
int(200)
int(2)
int(2)
int(1)
bool(true)
bool(false)
int(44)
bool(true)
int(0)
int(208)
string(1) "d"
source
int(5)
string(1) "b"
string(1) "d"
int(3000)
string(1) "c"
int(2)
string(1) "d"
string(1) "d"
int(1000)
string(7) "missing"
int(1)
empty
int(20)
bool(true)
bool(true)
int(9)
int(100)
int(0)
