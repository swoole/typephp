--TEST--
Inline algorithms accept storage-width inputs while arithmetic and accumulators use PHP scalar semantics
--FILE--
<?php
function forward(std::vector<uint8> $items, std::func<(int): int> $transform): std::vector<int> {
    return $items->map($transform);
}
function main(): void {
    $v = std::vector<uint8>([1, 2, 3, 255]);
    $result = $v->filter(fn(int $n): bool => $n > 2)
                ->map(fn(int $n): int => $n * 10);
    var_dump($result->first(), $result->last());
    $wide = $v->map(function(int $n): int {
        $n += 256;
        return $n;
    });
    var_dump($wide->last(), $v->last());
    $factor = 10;
    $viaCallback = forward($v, fn(int $n): int => $n * $factor);
    var_dump($viaCallback->last() === $result->last());
    var_dump($v->reduce(fn(int $sum, int $n): int => $sum + $n, 1000));

    $big = std::vector<uint64>();
    $big->push(2);
    $big->push(-1);
    $big->sort(fn(int $a, int $b): int => $a <=> $b);
    $signed = $big->map(fn(int $n): int => $n >> 1);
    var_dump($big->first(), $signed->first(), $signed->last());
    $negative = $big->filter(fn($n) => $n < 0);
    var_dump($negative->count(), $negative->first());

    $f = std::array<float32, 2>([16777216.0, 0.5]);
    $more = $f->map(fn(float $x): float => $x + 1.0);
    var_dump($more->first() === 16777217.0, $more->last() === 1.5);
    var_dump($f->reduce(fn(float $sum, float $x): float => $sum + $x, 1.0) === 16777217.5);

    $m = std::orderedMap<uint16, int8>();
    $m[65535] = -128;
    $m[1] = 127;
    $squares = $m->map(fn(int $x): int => $x * $x);
    var_dump($squares[65535], $squares[1], $m->keys()->last());
    $mask = std::vector<bool>([true, false]);
    $flipped = $mask->map(fn(bool $x): bool => !$x);
    var_dump($flipped->first(), $flipped->last());
}
?>
--EXPECT--
int(30)
int(2550)
int(511)
int(255)
bool(true)
int(1261)
int(-1)
int(-1)
int(1)
int(1)
int(-1)
bool(true)
bool(true)
bool(true)
int(16384)
int(16129)
int(65535)
bool(false)
bool(true)
