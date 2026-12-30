--TEST--
Std mutations preserve aliases, guard iteration and commit writes only after all callbacks succeed
--FILE--
<?php
function main(): void {
    $v = std::vector<int>([1, 2, 3, 4]);
    $alias = $v->toStdVector<int>();
    try {
        $v->transform(function(int $x): int {
            if ($x === 3) { throw new RuntimeException("stop"); }
            return $x + 1;
        });
    } catch (RuntimeException $e) { echo "transform\n"; }
    try {
        $v->removeIf(function(int $x): bool {
            if ($x === 3) { throw new RuntimeException("stop"); }
            return true;
        });
    } catch (RuntimeException $e) { echo "remove\n"; }
    var_dump($alias->sum(), $alias->count());
    $v->transform(fn(int $x): int => $x * 2);
    var_dump($v->removeIf(fn(int $x): bool => $x % 4 === 0), $alias[0], $alias[1]);
    foreach ($v as $x) {
        try { $alias->appendAll($v); } catch (Error $e) { echo "append guard\n"; }
        try { $alias->transform(fn(int $n): int => 0); } catch (Error $e) { echo "transform guard\n"; }
        try { $alias->removeIf(fn(int $n): bool => true); } catch (Error $e) { echo "remove guard\n"; }
        break;
    }
    $a = std::array<uint8, 2>([255, 1]);
    $a->transform(fn(uint8 $n): uint8 => $n + 1);
    var_dump($a[0], $a[1]);
    $m = std::map<int, string>();
    $m[4] = 'one';
    $m[5] = 'two';
    $m->transform(fn(string $s): string => $s . '!');
    var_dump($m->removeIf(fn(string $s): bool => $s === 'two!'), $m[4], $m->keyExists(5));
    $bits = std::vector<bool>([true, false, true]);
    $bits->transform(fn(bool $b): bool => !$b);
    var_dump($bits->unique()->count(), $bits->max(), $bits->removeIf(fn(bool $b): bool => !$b), $bits[0]);
}
?>
--EXPECT--
transform
remove
int(10)
int(4)
int(2)
int(2)
int(6)
append guard
transform guard
remove guard
int(0)
int(2)
int(1)
string(4) "one!"
bool(false)
int(2)
bool(true)
int(2)
bool(true)
