--TEST--
Row reducers keep the initial value, evaluate only selected branches and replay observable reads once
--FILE--
<?php
declare(strict_types=1);

class ReduceAccess implements ArrayAccess
{
    public function offsetExists(mixed $key): bool
    {
        echo "has $key\n";
        return true;
    }

    public function offsetGet(mixed $key): mixed
    {
        echo "get $key\n";
        return 4;
    }

    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function reduceFields(array $rows, int $seed): void
{
    echo array_reduce($rows, static fn(int $s, array $r): int => $s + $r['n'], $seed), "\n";
    echo array_reduce($rows, fn($s, $r) => $s + ($r['extra'] ?? 3), $seed), "\n";
    echo array_reduce($rows, fn($s, $r) => $s + strlen($r['name']), $seed), "\n";
    echo array_reduce($rows, fn($s, $r) => min($s, $r['n']), $seed), "\n";
    echo array_reduce($rows, fn($s, $r) => max($s, $r['n']), $seed), "\n";
    echo array_reduce($rows, fn($s, $r) => $r['active'] ? $s + $r['n'] * $r['info']['qty'] : $s, $seed), "\n";
    echo array_reduce($rows, fn($s, $r) => $s + ($r['active'] && $r['info']['qty'] > 1 ? $r['n'] : 0), $seed), "\n";
    echo array_reduce($rows, fn($s, $r) => $s - ($r['active'] ? ($r['n'] > 1 ? $r['n'] : 1) : 0), $seed), "\n";
}

function reduceFallback(array $rows, int $seed): void
{
    echo array_reduce($rows, fn($s, $r) => $s + $r['n'], $seed), "\n";
    echo array_reduce($rows, fn($s, $r) => $s + ($r['n'] ?? 1), $seed), "\n";
}

function reduceTypes(array $rows): void
{
    try {
        echo array_reduce($rows, static fn(int $s, array $r): int => $s + $r['n'], 1), "\n";
    } catch (TypeError $e) {
        echo "type error\n";
    }
}

function reduceOverflow(array $rows): void
{
    $total = array_reduce($rows, fn($s, $r) => $s + $r['n'], 2);
    $amount = array_reduce($rows, fn($s, $r) => $s + $r['n'] * 2, 1);
    echo gettype($total), ' ', gettype($amount), "\n";
}

function reduceReference(mixed $row): void
{
    reduceFallback([['n' => 2], &$row, ['n' => 8]], 3);
}

function main(): void
{
    reduceFields([], 13);
    reduceFields([
        'first' => ['n' => 5, 'active' => true, 'info' => ['qty' => 2], 'name' => "x\0y", 'extra' => null],
        8 => ['n' => -3, 'active' => false, 'name' => ''],
        -1 => ['n' => 1, 'active' => true, 'info' => ['qty' => 1], 'name' => 'A', 'extra' => 7],
    ], 4);
    reduceFallback([['n' => 2], new ReduceAccess(), ['n' => 9]], 7);
    reduceFallback([['n' => 2], ['n' => '4'], ['n' => 9]], 7);
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        echo $message, "\n";
        return true;
    });
    reduceFallback([['n' => 2], [], ['n' => 8]], 3);
    restore_error_handler();
    reduceReference(['n' => 4]);
    reduceOverflow([['n' => 5], ['n' => PHP_INT_MAX]]);
    reduceTypes([['n' => 2], 11]);
    reduceTypes([['n' => 2], ['n' => PHP_INT_MAX]]);
}
?>
--EXPECT--
13
13
13
13
13
13
13
13
7
17
8
-3
5
15
9
-2
get n
22
has n
get n
22
22
22
Undefined array key "n"
13
14
17
17
double double
type error
type error
