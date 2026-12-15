--TEST--
Large folded class constants preserve high bytes and embedded NULs in Zend metadata
--FILE--
<?php
final class Payload
{
    private const A = "A\0\xff中";
    private const B = self::A . self::A . self::A . self::A;
    private const C = self::B . self::B . self::B . self::B;
    private const D = self::C . self::C . self::C . self::C;
    private const E = self::D . self::D . self::D . self::D;
    private const F = self::E . self::E . self::E . self::E;
    public const DATA = self::F . self::F . self::F . self::F;
}

function main(): void
{
    $expected = str_repeat("A\0\xff中", 4096);
    $reflected = (new ReflectionClass(Payload::class))->getConstant('DATA');
    var_dump(strlen(Payload::DATA), Payload::DATA === $expected, $reflected === $expected);
}
?>
--EXPECT--
int(24576)
bool(true)
bool(true)
