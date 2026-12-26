--TEST--
Floating point row expressions preserve integer arithmetic, optional offsets and ordered fallback reads
--FILE--
<?php
declare(strict_types=1);

class PriceRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "isset $key "; return false; }
    public function offsetGet(mixed $key): mixed
    {
        echo "$key ";
        return $key === 'qty' ? 2 : 1.25;
    }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function totals(array $rows): void
{
    $sum = 0.0;
    foreach ($rows as $row) {
        $sum += $row['qty'] * $row['price'] + $row['fee'];
        $sum += ($row['price'] + $row['fee']) / $row['qty'];
        $sum += $row['price'] * $row['qty'] - ($row['discount'] ?? 0.0);
        $sum += $row['price'] * (1.0 + $row['fee']);
        $sum += $row['price'] > 0.0 ? $row['price'] : 0.0;
        $sum += round($row['price'] * $row['qty'], 2);
        $sum += max(0.0, $row['price'] - $row['fee']);
        $sum += abs($row['price'] - $row['qty']);
    }
    echo $sum, "\n";
}

function precision(array $rows): void
{
    $sum = 0.0;
    foreach ($rows as $row) {
        $sum += $row['price'] * ($row['x'] - $row['y']);
        echo $sum, ' ', abs($row['x'] - $row['y']), "\n";
    }
}

function checkPrices(array $rows): void
{
    foreach ($rows as $row) {
        echo json_encode([round($row['price'], 2), round($row['price'], 0, PHP_ROUND_HALF_EVEN),
            ceil($row['price']), floor($row['price']), is_int(max(0.0, $row['price']))]), "\n";
    }
}

function specialPrices(array $rows): void
{
    foreach ($rows as $row) {
        echo json_encode([is_finite($row['price']), is_nan(sqrt($row['price'])),
            is_nan(log($row['price'])), fdiv(1.0, max($row['price'], 0.0)) < 0.0]), "\n";
    }
}

function referencedPrice(mixed $price): void
{
    totals([['price' => &$price, 'qty' => 2, 'fee' => 0.75],
            ['price' => -1.5, 'qty' => 2.0, 'fee' => 0.25, 'discount' => null],
            ['price' => '2.5', 'qty' => 2, 'fee' => 1, 'discount' => '0.5']]);
}

function main(): void
{
    referencedPrice(3.125);
    totals([new PriceRow()]);
    precision([['price' => 2.5, 'x' => 9007199254740993, 'y' => 9007199254740992]]);
    checkPrices([['price' => 1.005], ['price' => -2.5], ['price' => 3]]);
    specialPrices([['price' => -0.0], ['price' => NAN], ['price' => INF]]);
    try {
        totals([['price' => 1.0, 'qty' => -0.0, 'fee' => 2.5]]);
    } catch (DivisionByZeroError $e) {
        echo "zero divisor\n";
    }
    try {
        checkPrices([['price' => '2.5']]);
    } catch (TypeError $e) {
        echo "type error\n";
    }
}
?>
--EXPECT--
52.53125
qty price fee price fee qty price qty isset discount price fee price price price qty price fee price qty 14.8125
2.5 1
[1.01,1,2,1,false]
[-2.5,-2,-2,-3,false]
[3,3,3,3,true]
[true,false,false,true]
[false,true,true,false]
[false,false,false,false]
zero divisor
type error
