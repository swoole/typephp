--TEST--
Destructured local arithmetic preserves nested reads, references, overflow and argument errors
--FILE--
<?php
declare(strict_types=1);

final class PartsSource implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { return true; }
    public function offsetGet(mixed $key): mixed
    {
        echo "get($key) ";
        return $key === 'id' ? 7 : [3, "a\0b"];
    }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function weightedRows(array $rows): void
{
    $sum = 0;
    foreach ($rows as $index => ['id' => $id, 'data' => [$qty, $name]]) {
        try {
            $sum += $index + $id * $qty + strlen($name);
        } catch (TypeError $e) {
            echo "error ";
        }
        echo $sum, "\n";
    }
}

function snapshots(mixed $id, mixed $data): void
{
    $rows = [['id' => &$id, 'data' => &$data]];
    $sum = 1;
    foreach ($rows as ['id' => $a, 'data' => [$b, $s]]) {
        $id = 10;
        $data = [11, 'changed'];
        $sum += $a * $b - strlen($s);
    }
    echo $sum, ' ', $a, ' ', $b, ' ', $s, "\n";
}

function boundaries(array $items): void
{
    $sum = 0;
    foreach ($items as [$x, $y]) {
        $sum += ($x + $y) - $x;
        $sum += $x * $y - $y * $x;
        echo (int)$sum, "\n";
    }
}

function main(): void
{
    weightedRows([
        ['id' => 2, 'data' => [3, 'x']],
        ['data' => ['4', 'yz'], 'id' => '5'],
        new PartsSource(),
        ['id' => 2, 'data' => [2, []]],
        ['id' => [], 'data' => [1, 'abc']],
        ['id' => 2, 'data' => [1.5, 'ok']],
    ]);
    snapshots(5, [4, 'foo']);
    boundaries([[2, 5], [PHP_INT_MAX, 2], [PHP_INT_MIN, -1], ['7', 1]]);
}
?>
--EXPECT--
7
30
get(id) get(data) 56
error 56
error 56
66
18 5 4 foo
5
5
5
6
