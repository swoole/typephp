--TEST--
Std\WriteBuffer clear retains capacity and isolates readers, snapshots and clones
--FILE--
<?php
function clearDynamic(mixed $writer): void {
    $writer->clear();
}
function main(): void {
    $w = std::writeBuffer();
    $w->seek(100);
    $w->clear();
    echo $w->length(), '/', $w->tell(), '/', $w->capacity(), "\n";

    $w->writeBytes("first");
    $capacity = $w->capacity();
    $snapshot = $w->toString();
    $reader = std::readBuffer($snapshot);
    $w->clear();
    echo $w->length(), '/', $w->tell(), '/', (int) ($w->capacity() === $capacity), "\n";
    $w->writeBytes("second");
    echo $snapshot, '/', $reader->readBytes(), '/', $w->toString(), "\n";

    $w->reserve(64);
    $clone = clone $w;
    clearDynamic($w);
    echo $w->length(), '/', $w->tell(), '/', $w->capacity(), "\n";
    $w->writeBytes("third");
    echo $clone->toString(), '/', $clone->tell(), '/', $w->toString(), "\n";
}
?>
--EXPECT--
0/0/0
0/0/1
first/first/second
0/0/64
second/6/third
