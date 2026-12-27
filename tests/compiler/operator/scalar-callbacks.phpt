--TEST--
Scalar array maps preserve keys, value snapshots, binary strings and arithmetic fallback
--FILE--
<?php
declare(strict_types=1);

function mapStrings(array $input): void
{
    $trim = array_map(static fn(string $s): string => trim($s), $input);
    $upper = array_map(fn($s) => strtoupper($s), $input);
    $length = array_map(static fn(string $s): int => strlen($s), $input);
    echo json_encode([$trim, $upper, $length]), "\n";
}

function mapNumbers(array $input): void
{
    $affine = array_map(static fn(int $n): int => 3 * $n - 2, $input);
    $square = array_map(fn($v) => $v * $v, $input);
    echo json_encode([$affine, $square]), "\n";
}

function mapReference(mixed $text): void
{
    $input = ['x', &$text];
    $copy = array_map(fn($v) => $v, $input);
    $trim = array_map(fn($v) => trim($v), $input);
    $text = 'changed';
    echo json_encode([$copy, $trim, $input]), "\n";
}

function mapFallback(array $input): void
{
    $out = array_map(fn($v) => $v + 1, $input);
    echo json_encode($out), "\n";
}

function main(): void
{
    mapStrings([]);
    mapStrings([-1 => " \0Ab\0 ", '02' => "a\0b", 9 => "\xc3\xa9", 'k' => '', 1 => '0']);
    mapNumbers([-3 => -5, 'v' => 12, 0 => 0]);
    mapReference(" old ");
    mapFallback([3, '7', 1.5]);
    mapFallback([1, PHP_INT_MAX]);
    try {
        mapStrings([' hi ', []]);
    } catch (TypeError $e) {
        echo "type error\n";
    }
}
?>
--EXPECT--
[[],[],[]]
[{"-1":"Ab","02":"a\u0000b","9":"\u00e9","k":"","1":"0"},{"-1":" \u0000AB\u0000 ","02":"A\u0000B","9":"\u00e9","k":"","1":"0"},{"-1":6,"02":3,"9":2,"k":0,"1":1}]
[{"-3":-17,"v":34,"0":-2},{"-3":25,"v":144,"0":0}]
[["x"," old "],["x","old"],["x","changed"]]
[4,8,2.5]
[2,9.223372036854776e+18]
type error
