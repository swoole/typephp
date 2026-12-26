--TEST--
Explicit inline signatures select exact container storage and narrow at callback return
--FILE--
<?php
function showBytes(std::vector<uint8> $values): void {
    var_dump($values->first(), $values->last());
}
function main(): void {
    $v = std::vector<uint8>([100, 200]);
    $small = $v->map(fn(uint8 $n): uint8 => $n * 10);
    showBytes($small);
    $small->sort(fn(uint8 $a, uint8 $b): int => $a <=> $b);
    showBytes($small->filter(fn(uint8 $n): bool => $n > 210));
    $wide = $v->map(fn(uint8 $n): int => $n * 10);
    var_dump($wide->last());
    var_dump($v->reduce(fn(uint8 $sum, uint8 $n): uint8 => $sum + $n, 256));
    $empty = std::vector<uint8>();
    var_dump($empty->reduce(fn(uint8 $a, uint8 $n): uint8 => $a + $n, 257));
    var_dump($v->reduce(fn(uint8 $a, uint8 $n): uint8 => $a > 255 ? 0 : $a + $n, 200));
    $delta = 1;
    $changed = $v->map(function(uint8 $n) use ($delta): uint16 {
        $n += 256;
        return $n + $delta;
    });
    var_dump($changed->last());
    $f = std::array<float32, 2>([16777216.0, 0.5]);
    $rounded = $f->map(fn(float32 $x): float32 => $x + 1.0);
    var_dump($rounded->first() === 16777216.0, $rounded->last() === 1.5);
    $more = $f->map(fn(float32 $x): float => $x + 1.0);
    var_dump($more->first() === 16777217.0);
    $m = std::orderedMap<uint16, int8>();
    $m[65535] = -128;
    $products = $m->map(static function (int8 $n): int16 {
        return $n * 10;
    });
    var_dump($products[65535], $products->keys()->last());
    $big = std::vector<uint64>([-1]);
    $signed = $big->map(fn(uint64 $n): int => $n >> 1);
    var_dump($signed->first());
}
?>
--EXPECT--
int(232)
int(208)
int(232)
int(232)
int(2000)
int(44)
int(1)
int(244)
int(457)
bool(true)
bool(true)
bool(true)
int(-1280)
int(65535)
int(-1)
