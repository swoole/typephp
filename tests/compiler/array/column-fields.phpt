--TEST--
Integer columns keep offset types, fallback order, string bytes and reference values
--FILE--
<?php
declare(strict_types=1);

final class Columns implements ArrayAccess
{
    public function offsetExists(mixed $key): bool
    {
        echo "isset($key) ";
        return $key !== 4;
    }

    public function offsetGet(mixed $key): mixed
    {
        echo is_int($key) ? "int($key) " : "str($key) ";
        return match ($key) {
            0 => 13,
            1 => 'sku-9',
            2 => [3, 13, 4],
            3 => ['items' => [['name' => 'foo']]],
            default => null,
        };
    }

    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

function columns(array $rows): void
{
    $sum = 0;
    foreach ($rows as $row) {
        $sum += ($row[0] >> 1) & 3;
        $sum += intdiv($row[0] + 2, 3);
        $sum += count(explode('-', $row[1]));
        $sum += (int)str_starts_with($row[1], 'sku');
        $sum += strlen(trim($row[1]));
        $sum += array_sum($row[2]);
        $sum += (int)in_array($row[0], $row[2], true);
        $sum += abs($row[2][1] - $row[2][0]);
        $sum += strlen($row[3]['items'][0]['name'] ?? 'none');
        $sum += ($row[4] ?? 2) & 3;
        if ($row[0] & 1) {
            ++$sum;
        }
        echo $sum, "\n";
    }
}

function bytes(array $rows): void
{
    foreach ($rows as $row) {
        echo ord($row[1][0]), ' ';
        echo (int)($row[1][0] === 's'), ' ';
        echo strlen($row[1][8] ?? '--'), ' ';
        echo (int)isset($row[1][1]), "\n";
    }
}

function references(mixed $value, mixed $text): void
{
    columns([[&$value, &$text, [3, &$value, 4], ['items' => []], null]]);
}

function errors(array $rows): void
{
    foreach ($rows as $row) {
        try {
            echo strlen(trim($row[1]));
        } catch (TypeError $e) {
            echo "type error";
        }
        echo ' ', (int)is_float(array_sum($row[2])), "\n";
    }
}

function tokens(array $rows): void
{
    foreach ($rows as $row) {
        echo strlen(explode('::', $row[0])[1] ?? 'miss'), ' ';
        echo strlen(explode('::', $row[0])[2] ?? '--'), ' ';
        echo strlen(explode('::', $row[0], 2)[1] ?? '-'), ' ';
        echo strlen(explode('::', $row[0], 3)[1] ?? '-'), "\n";
    }
}

function main(): void
{
    tokens([['none'], ['::'], ['a::b::cc'], ['a::::x'], ["a::b\0c::"]]);
    references(13, 'sku-9');
    columns([[2 => [3, 13, 4], 1 => ' x ', 0 => 7, 3 => []], new Columns()]);
    bytes([["", "s\0"], ["", "\xff"], ["", ['s', 'a']], new Columns(), 'as']);
    errors([[0, 12, [PHP_INT_MAX, 1]], [1, ' xx ', [2, 3]]]);
}
?>
--EXPECT--
4 2 1 1
0 2 0 0
1 2 5 1
0 1 3 0
3 0 5 3
53
45
int(0) int(0) int(1) int(1) int(1) int(2) int(0) int(2) int(2) int(2) isset(3) int(3) isset(4) int(0) 97
115 1 2 1
255 0 2 0
115 1 2 1
int(1) 115 int(1) 1 isset(1) int(1) 2 isset(1) int(1) 1
115 1 2 0
type error 1
2 0
