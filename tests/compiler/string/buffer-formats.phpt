--TEST--
The 26 fixed-width buffer formats with pack equivalents agree with pack, including unaligned signed values
--FILE--
<?php
function main(): void {
    var_dump(class_exists('Bin', false), enum_exists('Bin', false));
    $w = std::writeBuffer();
    $w->writeByte(0);
    $w->writeInt(-128, Bin::Int8);
    $w->writeInt(255, Bin::UInt8);
    $w->writeInt(-32768, Bin::Int16);
    $w->writeInt(-32768, Bin::Int16BE);
    $w->writeInt(-32768, Bin::Int16LE);
    $w->writeInt(65535, Bin::UInt16);
    $w->writeInt(65535, Bin::UInt16BE);
    $w->writeInt(65535, Bin::UInt16LE);
    $w->writeInt(-2147483648, Bin::Int32);
    $w->writeInt(-2147483648, Bin::Int32BE);
    $w->writeInt(-2147483648, Bin::Int32LE);
    $w->writeInt(4294967295, Bin::UInt32);
    $w->writeInt(4294967295, Bin::UInt32BE);
    $w->writeInt(4294967295, Bin::UInt32LE);
    $w->writeInt(PHP_INT_MIN, Bin::Int64);
    $w->writeInt(PHP_INT_MIN, Bin::Int64BE);
    $w->writeInt(PHP_INT_MIN, Bin::Int64LE);
    $w->writeInt(-1, Bin::UInt64);
    $w->writeInt(-1, Bin::UInt64BE);
    $w->writeInt(-1, Bin::UInt64LE);
    $w->writeFloat(-1.5, Bin::Float32);
    $w->writeFloat(-1.5, Bin::Float32BE);
    $w->writeFloat(-1.5, Bin::Float32LE);
    $w->writeFloat(1.25, Bin::Float64);
    $w->writeFloat(1.25, Bin::Float64BE);
    $w->writeFloat(1.25, Bin::Float64LE);
    $expected = "\0"
        . pack('c', -128)
        . pack('C', 255)
        . pack('s', -32768)
        . pack('n', -32768)
        . pack('v', -32768)
        . pack('S', 65535)
        . pack('n', 65535)
        . pack('v', 65535)
        . pack('l', -2147483648)
        . pack('N', -2147483648)
        . pack('V', -2147483648)
        . pack('L', 4294967295)
        . pack('N', 4294967295)
        . pack('V', 4294967295)
        . pack('q', PHP_INT_MIN)
        . pack('J', PHP_INT_MIN)
        . pack('P', PHP_INT_MIN)
        . pack('Q', -1)
        . pack('J', -1)
        . pack('P', -1)
        . pack('f', -1.5)
        . pack('G', -1.5)
        . pack('g', -1.5)
        . pack('d', 1.25)
        . pack('E', 1.25)
        . pack('e', 1.25);
    var_dump($w->toString() === $expected);
    $r = std::readBuffer($expected);
    $r->seek(1);
    if ($r->readInt(Bin::Int8) !== -128) { echo "Int8\n"; }
    if ($r->readInt(Bin::UInt8) !== 255) { echo "UInt8\n"; }
    if ($r->readInt(Bin::Int16) !== -32768) { echo "Int16\n"; }
    if ($r->readInt(Bin::Int16BE) !== -32768) { echo "Int16BE\n"; }
    if ($r->readInt(Bin::Int16LE) !== -32768) { echo "Int16LE\n"; }
    if ($r->readInt(Bin::UInt16) !== 65535) { echo "UInt16\n"; }
    if ($r->readInt(Bin::UInt16BE) !== 65535) { echo "UInt16BE\n"; }
    if ($r->readInt(Bin::UInt16LE) !== 65535) { echo "UInt16LE\n"; }
    if ($r->readInt(Bin::Int32) !== -2147483648) { echo "Int32\n"; }
    if ($r->readInt(Bin::Int32BE) !== -2147483648) { echo "Int32BE\n"; }
    if ($r->readInt(Bin::Int32LE) !== -2147483648) { echo "Int32LE\n"; }
    if ($r->readInt(Bin::UInt32) !== 4294967295) { echo "UInt32\n"; }
    if ($r->readInt(Bin::UInt32BE) !== 4294967295) { echo "UInt32BE\n"; }
    if ($r->readInt(Bin::UInt32LE) !== 4294967295) { echo "UInt32LE\n"; }
    if ($r->readInt(Bin::Int64) !== PHP_INT_MIN) { echo "Int64\n"; }
    if ($r->readInt(Bin::Int64BE) !== PHP_INT_MIN) { echo "Int64BE\n"; }
    if ($r->readInt(Bin::Int64LE) !== PHP_INT_MIN) { echo "Int64LE\n"; }
    if ($r->readInt(Bin::UInt64) !== -1) { echo "UInt64\n"; }
    if ($r->readInt(Bin::UInt64BE) !== -1) { echo "UInt64BE\n"; }
    if ($r->readInt(Bin::UInt64LE) !== -1) { echo "UInt64LE\n"; }
    if ($r->readFloat(Bin::Float32) !== -1.5) { echo "Float32\n"; }
    if ($r->readFloat(Bin::Float32BE) !== -1.5) { echo "Float32BE\n"; }
    if ($r->readFloat(Bin::Float32LE) !== -1.5) { echo "Float32LE\n"; }
    if ($r->readFloat(Bin::Float64) !== 1.25) { echo "Float64\n"; }
    if ($r->readFloat(Bin::Float64BE) !== 1.25) { echo "Float64BE\n"; }
    if ($r->readFloat(Bin::Float64LE) !== 1.25) { echo "Float64LE\n"; }
    var_dump($r->eof());
    $w->clear();
    $w->writeFloat(format: Bin::Float32BE, value: 1.25);
    $w->writeInt(std::readBuffer('A')->readInt(Bin::UInt8), Bin::UInt8);
    echo bin2hex($w->toString()), "\n";
}
?>
--EXPECT--
bool(false)
bool(false)
bool(true)
bool(true)
3fa0000041
