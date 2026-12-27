--TEST--
Fused Vector and one-dimensional Array scalar terminals preserve ordered accumulation and seed timing
--FILE--
<?php
function source(): std::vector<uint8> {
    echo "source\n";
    return std::vector<uint8>([100, 200, 1]);
}
function seed(std::vector<int> $v): int {
    $v->clear();
    echo "seed\n";
    return 7;
}
function accumulate(std::vector<uint8> $v, int $start, int $bias): int {
    return $v->map(fn(uint8 $n): uint8 => $n * 10)
             ->filter(fn(uint8 $n): bool => $n > 200)
             ->map(fn(uint8 $n): uint16 => $n + $bias)
             ->reduce(static function (uint8 $sum, uint16 $n): uint8 { return $sum + $n; }, $start);
}
function main(): void {
    var_dump(accumulate(source(), 257, 2));
    $v = std::vector<uint8>([100, 200, 1]);
    var_dump($v->filter(fn(uint8 $n): bool => $n > 250)
               ->reduce(fn(uint8 $s, uint8 $n): uint8 => $s + $n, 258));
    var_dump($v->map(fn(uint8 $n): uint8 => $n * 10)->filter(fn(uint8 $n): bool => $n > 220)->count());
    var_dump($v->map(fn(uint8 $n): int => $n + 10)->count());
    $empty = std::vector<uint8>();
    var_dump($empty->filter(fn(uint8 $n): bool => true)->count());
    var_dump($empty->map(fn(uint8 $n): int => $n)->reduce(fn(uint8 $s, int $n): uint8 => $s + $n, 259));
    $a = std::array<float32, 3>([16777216.0, 1.0, 1.0]);
    $rounded = $a->map(fn(float32 $n): float32 => $n + 0.0)
                 ->reduce(fn(float32 $s, float32 $n): float32 => $s + $n, 0.0);
    $wide = $a->filter(fn(float32 $n): bool => $n > 0.0)
              ->reduce(fn(float $s, float32 $n): float => $s + $n, 0.0);
    var_dump($rounded === 16777216.0, $wide === 16777218.0);
    $digits = std::array<int, 4>([1, 2, 3, 4]);
    var_dump($digits->filter(fn(int $n): bool => $n !== 2)
                    ->reduce(fn(int $s, int $n): int => $s * 10 + $n, 0));
    $flags = std::vector<bool>([true, false, true]);
    var_dump($flags->filter(fn(bool $b): bool => $b)
                   ->reduce(fn(bool $s, bool $b): bool => $s && $b, true));
    $words = std::vector<string>(['a', 'b', 'c']);
    var_dump($words->filter(fn(string $word): bool => $word !== 'c')
                   ->reduce(fn(string $s, string $word): string => $word, ''));
    $numbers = std::vector<int>([2, 3]);
    var_dump($numbers->map(fn(int $n): int => $n + 1)
                     ->reduce(fn(int $s, int $n): int => $s + $n, seed($numbers)));
    var_dump($numbers->count());
}
?>
--EXPECT--
source
int(189)
int(2)
int(1)
int(3)
int(0)
int(3)
bool(true)
bool(true)
int(134)
bool(true)
string(1) "b"
seed
int(14)
int(0)
