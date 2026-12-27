--TEST--
Truncation preserves capacity, clamps sparse cursors and isolates clones and snapshots
--FILE--
<?php
function shorten(mixed $writer): void {
    $writer->truncate(length: 2);
}
function main(): void {
    $w = std::writeBuffer(32);
    $w->writeBytes('abcde');
    $snapshot = $w->toString();
    $clone = clone $w;
    $w->truncate(3);
    echo $w->toString(), '/', $w->tell(), '/', $w->capacity(), '/', $clone->toString(), '/', $snapshot, "\n";
    $w->seek(1);
    shorten($w);
    try { $w->truncate(-1); } catch (ValueError $e) { echo "negative\n"; }
    try { $w->truncate(3); } catch (ValueError $e) { echo "grow\n"; }
    echo $w->toString(), '/', $w->tell(), '/', $w->capacity(), "\n";
    $w->seek(12);
    $w->truncate(2);
    echo $w->tell(), '/', $w->length(), "\n";
    $w->seek(4);
    $w->writeByte(90);
    echo bin2hex($w->toString()), "\n";
    $w->truncate(0);
    echo $w->length(), '/', $w->tell(), '/', $w->capacity(), "\n";
}
?>
--EXPECT--
abc/3/32/abcde/abcde
negative
grow
ab/1/32
2/2
616200005a
0/0/32
