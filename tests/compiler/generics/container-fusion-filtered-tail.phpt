--TEST--
Filtered negative slices count matches, preserve order and reuse callback captures across consumers
--FILE--
<?php
function checkNested(std::vector<int> $v, int $offset, int $length): void {
    $even = $v->filter(fn(int $n): bool => $n % 2 === 0);
    $first = $even->slice($offset, $length);
    $mapped = $first->map(fn(int $n): uint8 => $n * 100);
    $selected = $mapped->filter(fn(uint8 $n): bool => $n > 100);
    $expected = $selected->slice(-3, -1);
    $actual = $v->filter(fn(int $n): bool => $n % 2 === 0)->slice($offset, $length)
                ->map(fn(int $n): uint8 => $n * 100)->filter(fn(uint8 $n): bool => $n > 100)
                ->slice(-3, -1);
    if ($expected->count() !== $actual->count()) {
        throw new RuntimeException('nested length');
    }
    for ($i = 0; $i < $expected->count(); ++$i) {
        if ($expected[$i] !== $actual[$i]) {
            throw new RuntimeException('nested value');
        }
    }
}
function traceMatch(int $n): bool {
    echo $n;
    return $n > 1;
}
function tail(std::vector<int> $v, int $offset, int $limit): int {
    $sum = 0;
    foreach ($v->filter(fn(int $n): bool => $n % 2 === 0)->slice($offset, $limit) as $i => $n) {
        $sum = $sum * 10 + $n + $i;
    }
    return $sum;
}
function main(): void {
    $v = std::vector<int>([1, 2, 3, 4, 5, 6, 7, 8, 9]);
    for ($o = -6; $o <= 6; ++$o) {
        for ($l = -6; $l <= 6; ++$l) {
            checkNested($v, $o, $l);
        }
    }
    $take = 2;
    var_dump($v->filter(fn(int $n): bool => $n < 6)->slice(-$take)->first());
    $min = PHP_INT_MIN;
    checkNested($v, $min, 20);
    checkNested($v, 0, $min);
    echo "nested ok\n";
    var_dump($v->filter(fn(int $n): bool => $n % 2 === 0)->slice(-2)
               ->reduce(fn(int $s, int $n): int => $s * 10 + $n, 0));
    var_dump($v->filter(fn(int $n): bool => $n % 2 === 0)->slice(1, -1)->last());
    var_dump($v->slice(1, -2)->filter(fn(int $n): bool => $n % 2 === 0)->slice(-3, -1)[1]);
    var_dump($v->filter(fn(int $n): bool => $n > 5)->slice(-10, 2)->first());
    var_dump($v->filter(fn(int $n): bool => false)->slice(-1)->isEmpty());
    var_dump($v->filter(fn(int $n): bool => $n > 4)->slice(-2, -3)->count());
    var_dump($v->filter(fn(int $n): bool => $n > 3)->slice(-4, 0)->getOrDefault(0, 77));
    var_dump($v->filter(fn(int $n): bool => $n > 3)->slice(1, 4)->slice(-2)->indexOf(8));
    var_dump(tail($v, -3, -1), tail($v, 1, 2));
    $a = std::array<uint8, 4>([1, 100, 2, 200]);
    $factor = 10;
    $last = $a->map(fn(uint8 $n): uint8 => $n * $factor)
              ->filter(fn(uint8 $n): bool => $n > 200)->slice(-1);
    var_dump($last->first(), $a[3]);
    $f = std::vector<float32>([4.0, 16777216.0, 1.0]);
    var_dump($f->map(fn(float32 $n): float32 => $n + 1.0)
               ->filter(fn(float32 $n): bool => $n < 16777217.0)->slice(-2, 1)->first() === 16777216.0);
    $bits = std::vector<bool>([true, false, true]);
    var_dump($bits->filter(fn(bool $x): bool => $x)->slice(-1)[0]);
    $tree = std::orderedMap<string, int>();
    $tree['b'] = 20;
    $tree['d'] = 40;
    $tree['c'] = 1;
    $tree['a'] = 10;
    var_dump($tree->filter(fn(int $n): bool => $n > 1)->keys()->slice(-2, -1)->first());
    $map = std::map<uint8, int>();
    for ($k = 0; $k < 20; ++$k) {
        $map[$k] = $k;
    }
    $values = $map->values();
    $evens = $values->filter(fn(int $x): bool => $x % 2 === 0);
    $target = $evens->slice(-4, -2);
    $actual = $map->values()->filter(fn(int $x): bool => $x % 2 === 0)->slice(-4, -2);
    var_dump($actual->count() === 2 && $actual[0] === $target[0] && $actual[1] === $target[1]);
    $end = $v->filter(fn(int $n): bool => traceMatch($n))->slice(-1)->first();
    echo " ", $end, "\n";
}
?>
--EXPECT--
int(4)
nested ok
int(68)
int(6)
int(4)
int(6)
bool(true)
int(0)
int(77)
int(1)
int(47)
int(47)
int(208)
int(200)
bool(true)
bool(true)
string(1) "b"
bool(true)
123456789 9
