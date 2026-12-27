--TEST--
Checked row choices keep lazy branches, shorthand values, callbacks and numeric fallback
--FILE--
<?php
declare(strict_types=1);

final class ChoiceRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "isset($key) "; return false; }
    public function offsetGet(mixed $key): mixed
    {
        echo "get($key) ";
        if ($key === 'bad') {
            throw new RuntimeException('unselected');
        }
        return match ($key) {
            'active' => true,
            'qty' => 3,
            'stock' => 0,
            'price' => 5,
            default => null,
        };
    }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function choices(array $rows): void
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += $row['active'] ? $row['qty'] : $row['stock'];
        $sum += $row['stock'] ?: $row['price'];
        $sum += ($row['active'] ? $row['qty'] : 0) * $row['price'];
        $sum += $row['qty'] > $row['stock'] ? $row['qty'] - $row['stock'] : 0;
        $sum += ($row['off'] ?? 0) > 0 ? $row['qty'] : 0;
        $sum += $row['active'] ? ($row['stock'] > 0 ? $row['stock'] : 0) : $row['qty'];
        $sum += ($row['qty'] & 1) ? $row['price'] : 0;
        if ($row['qty'] * $row['price'] >= $row['stock']) {
            ++$sum;
        }
        if (($row['active'] ? $row['qty'] : $row['price']) > 2) {
            ++$sum;
        }
        echo $sum, "\n";
    }
}

function lazyChoices(array $rows): void
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += $row['active'] ? $row['qty'] : $row['bad'];
        $sum += $row['qty'] ?: $row['bad'];
        $sum += intdiv($row['active'] ? $row['price'] : $row['bad'], 2);
        $sum += max(0, $row['active'] ? $row['qty'] : $row['bad']);
        if ($row['active'] || $row['bad'] * 3 > 0) {
            ++$sum;
        }
        if ($row['stock'] && $row['bad'] + 1 < 2) {
            ++$sum;
        }
        echo $sum, "\n";
    }
}

function nullableChoices(array $rows): void
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += $row['off'] === null ? $row['price'] : $row['price'] - $row['off'];
        $sum += $row['off'] !== null ? $row['off'] : 0;
        echo $sum, "\n";
    }
}

function boundaries(array $rows): void
{
    foreach ($rows as $row) {
        echo (int)is_float(abs($row['active'] ? $row['min'] : $row['max'])), ' ';
        if ($row['max'] + 1 > 0) {
            echo "positive ";
        }
        try {
            echo intdiv($row['active'] ? $row['max'] + 1 : $row['other'], 2);
        } catch (TypeError $e) {
            echo "type error";
        }
        echo "\n";
    }
}

function checkReferences(mixed $qty, mixed $active): void
{
    choices([['active' => &$active, 'qty' => &$qty, 'stock' => -3, 'price' => 7, 'off' => 2]]);
}

function main(): void
{
    checkReferences(4, true);
    choices([['active' => false, 'qty' => 0, 'stock' => 5, 'price' => 6, 'off' => null],
        ['active' => '0', 'qty' => '3', 'stock' => '0', 'price' => 4],
        ['active' => null, 'qty' => 7, 'stock' => -1, 'price' => 2], new ChoiceRow()]);
    lazyChoices([['active' => true, 'qty' => 3, 'stock' => 0, 'price' => 5, 'bad' => []], new ChoiceRow()]);
    nullableChoices([['off' => null, 'price' => 8], ['off' => 2, 'price' => 7], ['off' => '0', 'price' => 1]]);
    boundaries([['active' => true, 'max' => PHP_INT_MAX, 'min' => PHP_INT_MIN, 'other' => 12],
        ['active' => false, 'max' => PHP_INT_MAX, 'min' => PHP_INT_MIN, 'other' => 12]]);
}
?>
--EXPECT--
42
11
27
43
get(active) get(qty) get(stock) get(price) get(active) get(qty) get(price) get(qty) get(stock) get(qty) get(stock) isset(off) get(active) get(stock) get(qty) get(price) get(qty) get(price) get(stock) get(active) get(qty) 76
12
get(active) get(qty) get(qty) get(active) get(price) get(active) get(qty) get(active) get(stock) 24
8
15
16
1 positive type error
0 positive 6
