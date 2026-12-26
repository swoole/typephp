--TEST--
Typed callback algorithms support chaining, forwarding, captures and fixed-width values
--FILE--
<?php
function selectEven(std::vector<uint8> $v, std::func<(int): bool> $fn): std::vector<uint8> {
    return $v->filter($fn);
}
function main(): void {
    $v = std::vector<uint8>([1, 2, 3, 4]);
    $doubles = $v->filter(fn(int $n): bool => $n > 2)->map(fn(int $n): int => $n * 100);
    var_dump($doubles->first(), $doubles->last(), $v->count());
    $evens = selectEven($v, fn(int $x): bool => $x % 2 === 0);
    var_dump($evens->count(), $evens->reduce(fn(int $a, int $x): int => $a + $x, 1));
    $factor = 2;
    $more = $v->map(fn(int $n): int => $n * $factor);
    var_dump($more->last());
    $v->sort(fn(int $a, int $b): int => $b <=> $a);
    var_dump($v->first(), $v->last());
    $a = std::array<int, 3>([2, 4, 6]);
    $strings = $a->map(fn(int $n): string => "n" . $n);
    var_dump($strings->reduce(fn(string $s, string $x): string => $s . $x, ""));
    $empty = $v->filter(fn($n) => $n > 5);
    var_dump($empty->reduce(fn(int $sum, int $x): int => $sum + $x, 17));
    $m = std::orderedMap<string, float32>(['z' => 2.5, 'a' => 1.5]);
    $kept = $m->filter(fn(float $n): bool => $n > 2.0);
    $ids = $m->map(fn(float $n): int => (int) $n);
    var_dump($kept->count(), $kept['z'], $ids['a'], $ids->keys()->first());
    var_dump($m->reduce(fn(float $a, float $n): float => $a + $n, 0.0));
}
?>
--EXPECT--
int(300)
int(400)
int(4)
int(2)
int(7)
int(8)
int(4)
int(1)
string(6) "n2n4n6"
int(17)
int(1)
float(2.5)
int(1)
string(1) "a"
float(4)
