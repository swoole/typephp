--TEST--
Integer foreach expressions preserve counters and bindings on empty, sparse and mixed arrays
--FILE--
<?php
declare(strict_types=1);

function indexedSum(array $rows, int $n): void
{
    $total = 5;
    foreach ($rows as $v) {
        $total += $v * $n;
        $n++;
    }
    echo $total, '/', $n, '/', $v ?? 'none', "\n";
}

function keyedSum(array $rows): void
{
    $total = 5;
    foreach ($rows as $k => $v) {
        $total += $v + strlen((string)$k);
    }
    echo $total, '/', $k ?? 'none', '/', $v ?? 'none', "\n";
}

function main(): void
{
    indexedSum([], 2);
    indexedSum([3, 4, 5], -1);
    indexedSum([3, '4', 5], 1);
    $rows = [3, 4, 5];
    unset($rows[1]);
    indexedSum($rows, 1);
    $value = std::any(7);
    indexedSum([2, &$value, 4], 1);
    keyedSum([]);
    keyedSum(["y\0z" => 2, 'x' => 7]);
    keyedSum(['x' => 2, 123 => 7]);
    keyedSum(['x' => 2, 'yy' => '7']);
    keyedSum(['x' => 2, 'yz' => &$value]);
    $rows = [1, 2, 3];
    $total = 1;
    foreach ($rows as $v) {
        $total += $v * $total;
        ++$total;
    }
    echo $total, "\n";
    try {
        indexedSum([1, [], 2], 0);
    } catch (TypeError $e) {
        echo "invalid\n";
    }
}
?>
--EXPECT--
5/2/none
7/2/5
31/4/5
18/3/5
33/4/4
5/none/none
18/x/7
18/123/7
17/yy/7
17/yz/7
41
invalid
