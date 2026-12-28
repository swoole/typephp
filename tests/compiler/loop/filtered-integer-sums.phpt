--TEST--
Filtered integer sums commit the last visited value, including break and continue, or replay normally
--FILE--
<?php
declare(strict_types=1);

function subtotal(array $rows): void
{
    $sum = 4;
    foreach ($rows as $value) {
        if (($value & 3) === 2) continue;
        if ($value > 20) break;
        $sum += $value;
        if ($value >= 10) break;
    }
    echo $sum, '/', $value ?? 'none', "\n";
}

function main(): void
{
    subtotal([]);
    subtotal([1, 2, 3, 6]);
    subtotal([2, 6]);
    subtotal([5, 23, 9]);
    subtotal([3, 11, 99]);
    subtotal([1, 3, '5', 6]);
    $rows = [1, 3, 5];
    unset($rows[1]);
    subtotal($rows);
    $alias = std::any(7);
    subtotal([1, &$alias, 3]);
    subtotal(['x' => 3, 'y' => 5]);
    try {
        subtotal([3, []]);
    } catch (TypeError $e) {
        echo "type error\n";
    }
}
?>
--EXPECT--
4/none
8/6
4/6
9/23
18/11
13/6
10/5
15/3
12/5
type error
