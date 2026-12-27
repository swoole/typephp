--TEST--
Mapped captures preserve argument scope, integer overflow, key order and callback side effects
--FILE--
<?php
declare(strict_types=1);

class ItemText
{
    public function __toString(): string
    {
        echo "converted\n";
        return 'text';
    }
}

function transformRows(array $rows, int $row, int $key, string $source, string $result): void
{
    $a = array_map(static fn(array $v): int => min($key, $v['n'] * $row + $row), $rows);
    $b = array_map(fn($v) => "{$source}{$v['n']}{$result}", $rows);
    $c = array_map(fn($v) => [
        'id' => $source . $v['n'] . $result,
        'qty' => max($v['n'] - $row, 0),
    ], $rows);
    echo json_encode([$a, $b, $c]), "\n";
}

function scalarLabels(array $values, string $item, int $index): void
{
    $out = array_map(fn($v) => $item . $v . ':' . $index, $values);
    echo json_encode($out), "\n";
}

function capturedTotals(array $values, int $factor): void
{
    $out = array_map(fn($v) => $v * $factor, $values);
    echo json_encode($out), "\n";
}

function differentScopes(array $values, int $v, int $source): void
{
    $a = array_map(fn($v) => $v + $source, $values);
    ++$source;
    $b = array_map(fn($v) => $v + $source, $values);
    echo json_encode([$a, $b, $v, $source]), "\n";
}

function main(): void
{
    transformRows([], 1, 9, 'a', 'b');
    transformRows(['first' => ['n' => 4], 5 => ['n' => -2], -1 => ['n' => 0]], 3, 10, "a\0", '#');
    transformRows([['n' => 8], ['n' => 2]], -4, 5, 'id-', '');
    scalarLabels([4 => 'a', 'item' => new ItemText(), 1 => false], '>', -5);
    scalarLabels(["b\0c", 12, -3], '', PHP_INT_MIN);
    capturedTotals([1, 2, PHP_INT_MAX], 2);
    capturedTotals([4, '7', 1.5], 3);
    differentScopes([3, 4], 100, 5);
    try {
        transformRows([['n' => 4], 5], 2, 3, 'id', '.');
    } catch (TypeError $e) {
        echo "invalid row\n";
    }
}
?>
--EXPECT--
[[],[],[]]
[{"first":10,"5":-3,"-1":3},{"first":"a\u00004#","5":"a\u0000-2#","-1":"a\u00000#"},{"first":{"id":"a\u00004#","qty":1},"5":{"id":"a\u0000-2#","qty":0},"-1":{"id":"a\u00000#","qty":0}}]
[[-36,-12],["id-8","id-2"],[{"id":"id-8","qty":12},{"id":"id-2","qty":6}]]
converted
{"4":">a:-5","item":">text:-5","1":">:-5"}
["b\u0000c:-9223372036854775808","12:-9223372036854775808","-3:-9223372036854775808"]
[2,4,1.8446744073709552e+19]
[12,21,4.5]
[[8,9],[9,10],100,6]
invalid row
