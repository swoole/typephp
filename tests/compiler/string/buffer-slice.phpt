--TEST--
Std\ReadBuffer slices consume the parent, keep independent bounds and survive the source
--FILE--
<?php
use Std\Bin;
function dynamicSlice(mixed $r): void {
    $part = $r->slice(length: 2);
    echo $part->length(), '/', $part->remaining(), '/', $part->readBytes(), '/', (int) $part->eof(), '/', (string) $part, "\n";
}
function packet(): Std\ReadBuffer {
    $r = std::readBuffer("X\0\x05abcdeZ");
    $r->seek(1);
    $view = $r->slice($r->readInt(Bin::UInt16BE));
    echo $r->tell(), '/', $r->readBytes(), '/', $view->tell(), '/', $view->length(), "\n";
    return $view;
}
function main(): void {
    $body = packet();
    $body->seek(1);
    $child = $body->slice(3);
    $copy = clone $child;
    echo $body->readBytes(), '/', $child->toString(), '/', $child->readInt(Bin::UInt16BE), "\n";
    $copy->seek(-1, SEEK_END);
    echo $copy->readBytes(), '/', $child->remaining(), "\n";
    try { $child->slice(2); } catch (UnderflowException $e) { echo "short\n"; }
    try { $child->slice(-1); } catch (ValueError $e) { echo "negative\n"; }
    try { $child->seek(4); } catch (ValueError $e) { echo "bounds\n"; }
    try { $child->readInt(Bin::UInt16BE); } catch (UnderflowException $e) { echo "field\n"; }
    echo $child->tell(), '/', $child->slice(0)->length(), '/', $child->readBytes(), "\n";
    $body->rewind();
    dynamicSlice($body);
    echo $body->slice(1)->readInt(Bin::UInt8), '/', $body->readBytes(), "\n";
}
?>
--EXPECT--
8/Z/0/5
e/bcd/25187
d/1
short
negative
bounds
field
2/0/d
2/2/ab/1/ab
99/de
