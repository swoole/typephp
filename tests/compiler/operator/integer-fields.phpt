--TEST--
Integer field calculations keep PHP shift, overflow, bitwise string and overloaded read semantics
--FILE--
<?php
declare(strict_types=1);

class FlagRow implements ArrayAccess
{
    public function offsetExists(mixed $key): bool { echo "isset $key "; return false; }
    public function offsetGet(mixed $key): mixed
    {
        echo "$key ";
        return $key === 'flags' ? 7 : 3;
    }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function calculate(array $rows): void
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += ($row['flags'] >> 1) & 7;
        $sum += ($row['flags'] << 2) | $row['mask'];
        $sum += ($row['extra'] ?? 2) ^ 3;
        $sum += ($row['flags'] + 7) & ~7;
        $sum += -$row['flags'];
        $sum += abs($row['flags'] - 5);
        $sum += ($row['flags'] - 1) % 7;
        $sum += intdiv($row['flags'] + $row['mask'], 2);
        $sum += max(0, $row['flags'] * $row['mask'] - 4);
        if (($row['flags'] & $row['mask']) !== 0) {
            ++$sum;
        }
        if (($row['flags'] >> 1) > 2) {
            ++$sum;
        }
        if ($row['flags'] & 1) {
            ++$sum;
        }
        echo $sum, "\n";
    }
}

function stringBits(array $rows): void
{
    foreach ($rows as $row) {
        echo bin2hex($row['a'] & $row['b']), ' ', bin2hex($row['a'] ^ $row['b']), "\n";
        if (($row['a'] & $row['b']) !== 0) {
            echo "not integer zero\n";
        }
    }
}

function boundaries(array $rows): void
{
    foreach ($rows as $row) {
        echo json_encode([($row['min'] << 1) === 0, ($row['min'] >> 1) < 0, ($row['max'] << 1) === -2,
            is_float(abs($row['min'] - 0)), is_float(max(0, $row['max'] + 1)),
            is_float(abs($row['min'] - 1))]), "\n";
        try {
            echo intdiv($row['max'] + 1, 2);
        } catch (TypeError $e) {
            echo "overflow\n";
        }
    }
}

function checkReference(mixed $flags): void
{
    calculate([['flags' => &$flags, 'mask' => 4], ['flags' => 0, 'mask' => 7, 'extra' => null],
        ['flags' => 9, 'mask' => 5, 'extra' => 0], ['flags' => '7', 'mask' => 2]]);
}

function main(): void
{
    checkReference(-9);
    calculate([new FlagRow()]);
    stringBits([['a' => 'A', 'b' => 'a'], ['a' => "\0", 'b' => 'x']]);
    boundaries([['min' => PHP_INT_MIN, 'max' => PHP_INT_MAX]]);
    try {
        calculate([['flags' => [], 'mask' => 1]]);
    } catch (TypeError $e) {
        echo "type error\n";
    }
}
?>
--EXPECT--
-20
-5
102
162
flags flags mask isset extra flags flags flags flags flags mask flags mask flags mask flags flags 69
41 20
not integer zero
00 78
not integer zero
[true,true,true,true,true,true]
overflow
type error
