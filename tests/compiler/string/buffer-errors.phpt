--TEST--
Buffer errors preserve cursor and contents, including dynamic receiver errors
--FILE--
<?php
use Std\Bin;
function readSource(mixed $source): Std\ReadBuffer {
    return std::readBuffer($source);
}
function makeWriter(mixed $capacity): Std\WriteBuffer {
    return std::writeBuffer($capacity);
}
function badCalls(mixed $w, mixed $r): void {
    try { $w->readByte(); } catch (Error $e) { echo "direction\n"; }
    try { $r->readBytes(8); } catch (UnderflowException $e) { echo "dynamic\n"; }
}
function main(): void {
    try { readSource(42); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { makeWriter("8"); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { std::writeBuffer(-1); } catch (ValueError $e) { echo $e->getMessage(), "\n"; }
    $reserved = makeWriter(8);
    echo $reserved->capacity(), '/', $reserved->length(), '/', $reserved->tell(), '/', strlen($reserved->toString()), "\n";
    $reserved->reserve(16);
    echo $reserved->capacity(), "\n";
    $r = readSource('ab');
    $r->readByte();
    try { $r->readInt(Bin::UInt16LE); } catch (UnderflowException $e) { echo "short\n"; }
    try { $r->readBytes(2); } catch (UnderflowException $e) { echo "bytes\n"; }
    try { $r->readBytes(-1); } catch (ValueError $e) { echo "length\n"; }
    try { $r->seek(3); } catch (ValueError $e) { echo "end\n"; }
    try { $r->seek(PHP_INT_MIN, SEEK_CUR); } catch (ValueError $e) { echo "negative\n"; }
    $w = std::writeBuffer();
    $w->writeBytes('abc');
    try { $w->seek(1, 99); } catch (ValueError $e) { echo "origin\n"; }
    try { $w->seek(PHP_INT_MAX, SEEK_END); } catch (ValueError $e) { echo "overflow\n"; }
    try { $w->reserve(-1); } catch (ValueError $e) { echo "reserve\n"; }
    try { $w->writeByte(256); } catch (ValueError $e) { echo "byte\n"; }
    try { $w->fill(-1, 2); } catch (ValueError $e) { echo "fill\n"; }
    try { $w->fill(0, -1); } catch (ValueError $e) { echo "count\n"; }
    try { $w->writeInt(-1, Bin::UInt32BE); } catch (ValueError $e) { echo "unsigned\n"; }
    try { $w->writeInt(128, Bin::Int8); } catch (ValueError $e) { echo "signed\n"; }
    try { $w->writeInt(65536, Bin::UInt16); } catch (ValueError $e) { echo "large\n"; }
    badCalls($w, $r);
    echo $w->tell(), '/', $w->toString(), '/', $r->tell(), '/', $r->readBytes(), "\n";
}
?>
--EXPECT--
std::readBuffer() expects a string
std::writeBuffer() expects an integer capacity
Buffer capacity is out of range
8/0/0/0
16
short
bytes
length
end
negative
origin
overflow
reserve
byte
fill
count
unsigned
signed
large
direction
dynamic
3/abc/1/b
