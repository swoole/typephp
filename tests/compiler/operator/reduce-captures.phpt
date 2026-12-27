--TEST--
Reductions capture scalar parameters once, respect accumulator scope and restart from the seed on unsafe inputs
--FILE--
<?php
declare(strict_types=1);

class CaptureRow implements ArrayAccess
{
    public function offsetExists(mixed $k): bool
    {
        echo "exists $k\n";
        return true;
    }

    public function offsetGet(mixed $k): mixed
    {
        echo "get $k\n";
        return 4;
    }

    public function offsetSet(mixed $k, mixed $v): void {}
    public function offsetUnset(mixed $k): void {}
}

function capturedReduce(array $rows, int $total, int $row, string $source, int $seed): void
{
    $a = array_reduce($rows, static fn(int $sum, array $r): int => $sum + ($r['n'] ?? $row) * $total, $seed);
    $b = array_reduce($rows, function ($sum, $r) use ($source, $row, $total) {
        return $sum + (str_starts_with($r['text'], $source) ? $row : $total);
    }, $seed);
    $c = array_reduce($rows, fn($sum, $r) => $sum + (isset($r['n']) && $r['n'] > $total ? $r['n'] - $total : 0), $seed);
    $d = array_map(fn($r) => ($r['n'] ?? $row) * $total, $rows);
    echo json_encode([$a, $b, $c, $d]), "\n";
}

function dynamicReduce(array $rows, int $factor): mixed
{
    return array_reduce($rows, fn($sum, $r) => $sum + ($r['n'] ?? $factor) * $factor, 5);
}

function fallbackReduce(array $rows, int $sum, mixed $next): void
{
    $a = array_reduce($rows, fn($sum, $r) => $r['n'] > $sum ? $sum + $r['n'] : $sum, 0);
    $b = array_reduce($rows, function ($s, $r) use (&$next) { return $s + $r['n'] * $next++; }, 1);
    echo json_encode([$a, $b, $sum, $next]), "\n";
}

function main(): void
{
    capturedReduce([], 3, 5, 'ab', 11);
    capturedReduce([
        'a' => ['n' => 9, 'text' => "a\0b"],
        8 => ['n' => null, 'text' => 'ab'],
        'z' => ['text' => 'a'],
    ], 3, 5, "a\0", 11);
    fallbackReduce([['n' => 2], ['n' => 1], ['n' => 3]], 99, 2);
    echo dynamicReduce([['n' => 3], new CaptureRow(), []], 2), "\n";
    echo dynamicReduce([['n' => 3], ['n' => '7']], 2), "\n";
    echo gettype(dynamicReduce([['n' => 1], ['n' => PHP_INT_MAX]], 2)), "\n";
    try {
        dynamicReduce([['n' => 1], ['n' => []]], 3);
    } catch (TypeError $e) {
        echo "invalid\n";
    }
}
?>
--EXPECT--
[11,11,11,[]]
[68,22,17,{"a":27,"8":15,"z":15}]
[5,20,99,5]
exists n
get n
23
25
double
invalid
