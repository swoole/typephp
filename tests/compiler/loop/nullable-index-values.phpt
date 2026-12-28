--TEST--
Integer index probes preserve reference and missing values, and coalescing writes are still lazy
--FILE--
<?php
declare(strict_types=1);

function nextValue(int &$calls): int
{
    ++$calls;
    return 5;
}

class RowCount implements Countable
{
    public function count(): int
    {
        echo "counted\n";
        return 9;
    }
}

function sizes(array $rows, string $key): void
{
    $sum = 0;
    for ($i = 0; $i < 4; ++$i) {
        $sum += count($rows[$i & 1]);
    }
    echo $sum, '/', count($rows[$key]), "\n";
    try {
        count($rows['invalid']);
    } catch (TypeError $e) {
        echo "invalid\n";
    }
}

function sums(array $values): void
{
    $total = 0;
    $calls = 0;
    for ($i = 0; $i < 4; ++$i) {
        $value = ($i & 1) ? null : ($i & 3);
        $value ??= 7;
        $value ??= nextValue($calls);
        $total += $value;
        $total += $values[$i] ?? 3;
        $total += empty($values[$i & 1 ? 'x' : 'y']) ? 1 : 0;
    }
    echo $total, '/', $calls, "\n";
}

function main(): void
{
    $n = std::any(4);
    sums([1, &$n, null, '6', 'x' => 0, 'y' => 2]);
    sums([2 => 9, 'y' => null]);
    $row = std::any([1, 2, 3]);
    sizes([&$row, new RowCount(), 'invalid' => false], '0');
}
?>
--EXPECT--
32/0
38/0
counted
counted
24/3
invalid
