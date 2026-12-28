--TEST--
Integer concatenation and interpolation keep signed boundaries, binary bytes and evaluation order
--FILE--
<?php
function integerParts(string $prefix, int $n, string $suffix): void
{
    $path = $prefix . (string) $n . $suffix;
    $text = "{$prefix}{$n}{$suffix}";
    var_dump($path === $text, bin2hex($text));
    echo ($n & 255) . '-' . (string) ($n & 7), "\n";
}
function replaceNumber(int &$n): string
{
    $n = 42;
    return '!';
}
function slicedParts(string $s, int $offset, int $length): void
{
    $original = $s;
    $s = substr($s, $offset, $length) . 123 . substr($s, -2);
    echo bin2hex($original), '/', bin2hex($s), "\n";
}
function main(): void
{
    slicedParts("a\0cd", -3, -1);
    slicedParts('ab', 7, 10);
    slicedParts('xyz', PHP_INT_MIN, PHP_INT_MIN);
    integerParts("x\0", PHP_INT_MIN, "\0y");
    integerParts('', PHP_INT_MAX, '');
    integerParts('/', 0, '/');
    $n = 7;
    echo 'a' . (string) $n . replaceNumber($n) . $n, "\n";
    $n = 7;
    echo (string) $n . replaceNumber($n), "\n";
    $n = 7;
    echo ($n + 1) . replaceNumber($n), "\n";
    $n = 7;
    echo $n . replaceNumber($n), "\n";
}
?>
--EXPECT--
61006364/00633132336364
6162/3132336162
78797a/313233797a
bool(true)
string(48) "78002d393232333337323033363835343737353830380079"
0-0
bool(true)
string(38) "39323233333732303336383534373735383037"
255-7
bool(true)
string(6) "2f302f"
0-0
a7!42
7!
8!
42!
