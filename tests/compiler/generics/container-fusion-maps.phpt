--TEST--
Map and OrderedMap fusion preserves projected order, key storage and scalar conversions
--FILE--
<?php
function makeTree(): std::orderedMap<uint16, uint8> {
    echo "source\n";
    $t = std::orderedMap<uint16, uint8>();
    $t[65535] = 200;
    $t[3] = 1;
    $t[2] = 100;
    return $t;
}
function main(): void {
    $t = makeTree();
    $kept = $t->map(fn(uint8 $n): uint8 => $n * 10)
              ->filter(fn(uint8 $n): bool => $n > 200)
              ->map(fn(uint8 $n): uint16 => $n + 100);
    var_dump($kept->count(), $kept[2], $kept[65535], $t[2]);
    $keys = $t->filter(fn(uint8 $n): bool => $n > 5)->keys();
    var_dump($keys->first(), $keys->last());
    $k = $t->filter(fn(uint8 $n): bool => $n > 5)->keys()
           ->map(fn(uint16 $x): uint8 => $x + 2);
    var_dump($k->first(), $k->last());
    $order = $t->filter(fn(uint8 $n): bool => $n > 0)
               ->reduce(fn(int $s, uint8 $n): int => $s * 1000 + $n, 0);
    var_dump($order);
    var_dump($t->map(fn(uint8 $n): uint8 => $n * 10)->values()
               ->filter(fn(uint8 $n): bool => $n > 200)->last());
    var_dump(makeTree()->keys()->filter(fn(uint16 $n): bool => $n > 2)->first());
    $m = std::map<uint16, uint8>();
    var_dump($m->keys()->isEmpty(), $m->values()->count());
    try {
        $m->keys()->last();
    } catch (UnderflowException $e) { echo "empty\n"; }
    $m[45] = 3;
    $m[65535] = 8;
    $m[1] = 6;
    $m[500] = 1;
    $mk = $m->keys();
    $mv = $m->values();
    var_dump($m->keys()->first() === $mk->first(), $m->keys()->last() === $mk->last());
    var_dump($m->values()->last() === $mv->last(), $m->values()->indexOf(6) === $mv->indexOf(6));
    $sum = $m->values()->filter(fn(uint8 $x): bool => $x > 1)
             ->reduce(fn(uint8 $s, uint8 $n): uint8 => $s * 10 + $n, 0);
    $selected = $mv->filter(fn(uint8 $x): bool => $x > 1);
    var_dump($sum === $selected->reduce(fn(uint8 $s, uint8 $n): uint8 => $s * 10 + $n, 0));
    $out = $m->keys()->map(fn(uint16 $k): uint16 => $k + 1);
    var_dump($out->count(), $out->contains(0));
    var_dump($m->filter(fn(uint8 $n): bool => $n > 1)->map(fn(uint8 $n): int => $n * 3)->contains(18));
    var_dump($m->filter(fn(uint8 $n): bool => $n > 3)->count());
    var_dump($m->filter(fn(uint8 $n): bool => $n > 8)->isEmpty());
    $filtered = $m->filter(fn(uint8 $x): bool => $x > 1);
    var_dump($m->filter(fn(uint8 $x): bool => $x > 1)->reduce(fn(int $s, uint8 $n): int => $s + $n, 0)
             === $filtered->reduce(fn(int $s, uint8 $n): int => $s + $n, 0));
    for ($i = 0; $i < 513; ++$i) {
        $m[$i] = $i;
    }
    for ($i = 0; $i < 513; $i += 3) {
        $m->remove($i);
    }
    $original = $m->keys();
    $projected = $m->keys()->map(fn(uint16 $k): uint16 => $k);
    $matches = $original->count() === $projected->count();
    for ($i = 0; $i < $original->count(); ++$i) {
        if ($original[$i] !== $projected[$i]) {
            $matches = false;
        }
    }
    $rebuilt = $m->filter(fn(uint8 $n): bool => $n > 100);
    $expectedKeys = $rebuilt->keys();
    $last = $m->filter(fn(uint8 $n): bool => $n > 100)->keys()->last();
    // A separately rebuilt hash table can have a different iteration order.
    var_dump($matches, $rebuilt->keys()->last() === $expectedKeys->last(), $rebuilt->keyExists($last));
    $names = std::orderedMap<string, float32>();
    $names['b'] = 1.0;
    $names['a'] = 16777216.0;
    $names['c'] = 1.0;
    var_dump($names->values()->reduce(fn(float32 $s, float32 $n): float32 => $s + $n, 0.0) === 16777216.0);
    var_dump($names->filter(fn(float32 $n): bool => $n < 10.0)->keys()->first());
    var_dump($names->keys()->filter(fn(string $s): bool => $s !== 'b')->indexOf('c'));
}
?>
--EXPECT--
source
int(2)
int(332)
int(308)
int(100)
int(2)
int(65535)
int(4)
int(1)
int(100001200)
int(208)
source
int(3)
bool(true)
int(0)
empty
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
int(4)
bool(true)
bool(true)
int(2)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
string(1) "b"
int(1)
