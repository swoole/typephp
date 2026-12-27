--TEST--
Vector and one-dimensional Array pipelines preserve every scalar stage, rounding boundary and source snapshot
--FILE--
<?php
function makeSource(): std::vector<uint8> {
    echo "source\n";
    return std::vector<uint8>([100, 200]);
}
function convert(std::vector<uint8> $v, int $factor): std::vector<uint16> {
    return $v->map(fn(uint8 $n): uint8 => $n * 10)
             ->filter(fn(uint8 $n): bool => $n > 220)
             ->map(static function (uint8 $n) use ($factor): uint16 { return $n * $factor; })
             ->map(fn(uint16 $n): uint16 => $n + 1);
}
function checked(int $n): int {
    if ($n === 0) {
        throw new RuntimeException('stop');
    }
    return $n;
}
function effect(int $n): int {
    echo "m", $n;
    return $n;
}
function main(): void {
    $v = std::vector<uint8>([100, 200]);
    $out = convert($v, 2);
    var_dump($out->count(), $out->first(), $v->first(), $v->last());
    $single = makeSource()->filter(fn($n) => $n >= 100)
                          ->filter(fn($n) => $n < 200)
                          ->map(fn(int $n): int => $n * 10);
    var_dump($single->count(), $single->last());
    $a = std::array<float32, 3>([16777216.0, 0.5, 2.0]);
    $f = $a->map(fn(float32 $n): float32 => $n + 1.0)
           ->map(fn(float32 $n): float => $n + 1.0)
           ->filter(fn(float $n): bool => $n > 2.5);
    var_dump($f->count(), $f->first() === 16777217.0, $f->last() === 4.0);
    $s = std::array<int8, 4>([-128, -1, 0, 127]);
    $mask = $s->filter(fn(int8 $n): bool => $n < 127)
              ->map(fn(int8 $n): bool => $n < 0)
              ->map(fn(bool $negative): bool => !$negative);
    var_dump($mask->count(), $mask->first(), $mask->last());
    $b = std::vector<bool>([true, false, true]);
    var_dump($b->map(fn(bool $x): bool => !$x)->filter(fn(bool $x): bool => $x)->count());
    $big = std::vector<uint64>([-1, 2]);
    $signed = $big->map(fn(uint64 $n): uint64 => $n)
                  ->filter(fn(uint64 $n): bool => $n < 0)
                  ->map(fn(uint64 $n): int => $n + 1);
    var_dump($signed->count(), $signed->first());
    $divisor = 3;
    $q = std::vector<int16>([7, 12, -16]);
    $divided = $q->map(fn(int16 $n): int16 => $n / $divisor)
                 ->filter(fn(int16 $n): bool => 10 % $n === 0);
    var_dump($divided->count(), $divided->first(), $divided->last());
    $empty = std::vector<int>();
    $emptyResult = $empty->map(fn(int $n): int => $n * 2)->filter(fn(int $n): bool => true);
    var_dump($emptyResult->isEmpty());
    $words = std::vector<string>(['a', 'b', 'a']);
    $only = $words->filter(fn(string $s): bool => $s === 'a')->map(fn(string $s): string => $s);
    var_dump($only->count(), $only->last());
    $numbers = std::vector<int>([2, 0, 4]);
    try {
        $numbers->map(fn(int $n): int => checked($n))->map(fn(int $n): int => effect($n))->count();
    } catch (RuntimeException $e) {
        echo "stopped\n";
    }
}
?>
--EXPECT--
int(1)
int(465)
int(100)
int(200)
source
int(1)
int(1000)
int(2)
bool(true)
bool(true)
int(3)
bool(false)
bool(true)
int(1)
int(1)
int(0)
int(2)
int(2)
int(-5)
bool(true)
int(2)
string(1) "a"
stopped
