--TEST--
Fused Std queries short-circuit over transformed values and keep filtered indices and operand order
--FILE--
<?php
function source(): std::vector<uint8> {
    echo "source\n";
    return std::vector<uint8>([100, 200, 1]);
}
function needle(std::vector<int> $v): int {
    echo "needle\n";
    $v->clear();
    return 4;
}
function observe(int $x): int {
    echo $x;
    return $x;
}
function main(): void {
    var_dump(source()->map(fn(uint8 $x): uint8 => $x * 10)
                     ->filter(fn(uint8 $x): bool => $x > 200)->last());
    $v = std::vector<uint8>([1, 100, 2, 200, 3, 100, 4]);
    $target = 464;
    var_dump($v->filter(fn(uint8 $x): bool => $x >= 100)
               ->map(fn(uint8 $x): uint8 => $x * 10)->indexOf($target));
    var_dump($v->map(fn(uint8 $x): uint8 => $x * 10)
               ->filter(fn(uint8 $x): bool => $x > 200)->contains(488));
    var_dump($v->filter(fn(uint8 $x): bool => $x > 99)->indexOf(100));
    var_dump($v->filter(fn(uint8 $x): bool => $x > 200)->indexOf(100));
    var_dump($v->filter(fn(uint8 $x): bool => $x > 200)->isEmpty());
    var_dump($v->map(fn(uint8 $x): bool => $x < 1)->isEmpty());
    $a = std::array<float32, 3>([16777216.0, 2.0, 3.0]);
    var_dump($a->map(fn(float32 $x): float32 => $x + 1.0)->first() === 16777216.0);
    var_dump($a->map(fn(float32 $x): float32 => $x + 1.0)->contains(16777217.0));
    var_dump($a->filter(fn(float32 $x): bool => $x < 100.0)
               ->map(fn(float32 $x): float => $x * 2.0)->last() === 6.0);
    $big = std::vector<uint64>([-1, 1]);
    var_dump($big->filter(fn(uint64 $x): bool => $x < 0)->first());
    $flags = std::vector<bool>([false, true, false]);
    var_dump($flags->map(fn(bool $b): bool => !$b)->indexOf(false));
    var_dump($flags->filter(fn(bool $b): bool => !$b)->last());
    $strings = std::vector<string>(['x', '01', '1']);
    var_dump($strings->filter(fn(string $s): bool => $s !== 'x')->indexOf('1'));
    var_dump($strings->filter(fn(string $s): bool => $s !== 'x')->first());
    $rows = std::array<int, [2, 2]>([[1, 2], [3, 4]]);
    $i = 0;
    $position = $rows[$i++]->filter(fn(int $n): bool => $n === $i)->indexOf($i);
    var_dump($position, $i);
    $empty = std::vector<int>();
    var_dump($empty->map(fn(int $x): int => $x + 1)->contains(0));
    try {
        $empty->map(fn(int $x): int => $x + 1)->first();
    } catch (UnderflowException $e) {
        echo $e->getMessage(), "\n";
    }
    try {
        $v->filter(fn(uint8 $x): bool => false)->last();
    } catch (UnderflowException $e) {
        echo $e->getMessage(), "\n";
    }
    $v->push(5);
    var_dump($v->last());
    $numbers = std::vector<int>([1, 2, 3]);
    $first = $numbers->map(fn(int $x): int => observe($x))->first();
    echo " first=", $first, "\n";
    $found = $numbers->map(fn(int $x): int => $x * 2)->contains(needle($numbers));
    var_dump($found, $numbers->isEmpty());
}
?>
--EXPECT--
source
int(208)
int(1)
bool(true)
int(0)
int(-1)
bool(true)
bool(false)
bool(true)
bool(true)
bool(true)
int(-1)
int(1)
bool(false)
int(1)
string(2) "01"
int(0)
int(1)
bool(false)
Cannot read an empty std container
Cannot read an empty std container
int(5)
123 first=1
needle
bool(true)
bool(true)
