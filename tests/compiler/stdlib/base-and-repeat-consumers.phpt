--TEST--
Power-of-two digit prefixes and repeated byte counts retain zero, sign, overflow and exception semantics
--FILE--
<?php
declare(strict_types=1);

function formats(int $n): void
{
    $hex = hexdec('Af' . dechex($n));
    $oct = octdec('07' . decoct($n));
    $bin = bindec('11' . decbin($n));
    echo json_encode([$hex, $oct, $bin]), "\n";
}

function repeated(string $s, int $n): void
{
    try {
        echo strlen(str_repeat($s, $n)), "\n";
    } catch (ValueError $e) {
        echo "negative count\n";
    }
}

function main(): void
{
    formats(0);
    formats(16);
    formats(4095);
    formats(-1);
    formats(PHP_INT_MAX);
    repeated("a\0b", 4);
    repeated('', 0);
    repeated('abc', 4097);
    repeated('', -1);
}
?>
--EXPECT--
[2800,56,6]
[44816,464,112]
[720895,32767,16383]
[3.246626956972881e+21,5.34955578137577e+20,7.378697629483821e+19]
[3.2374035849360263e+21,7.378697629483821e+19,3.6893488147419103e+19]
12
0
12291
negative count
