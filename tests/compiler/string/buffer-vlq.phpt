--TEST--
VLQ encodes the highest seven-bit group first and checks the full 64-bit bound before consuming input
--FILE--
<?php
function checkVLQ(int $value): void {
    $w = std::writeBuffer();
    $w->writeInt($value, Bin::VLQ);
    $r = std::readBuffer($w->toString());
    if ($r->readInt(Bin::VLQ) !== $value || !$r->eof()) {
        echo "failed ", $value, "\n";
    }
}
function main(): void {
    $w = std::writeBuffer();
    $w->writeInt(0, Bin::VLQ);
    $w->writeInt(127, Bin::VLQ);
    $w->writeInt(128, Bin::VLQ);
    $w->writeInt(300, Bin::VLQ);
    $w->writeInt(16384, Bin::VLQ);
    $w->writeInt(-1, Bin::VLQ);
    echo bin2hex($w->toString()), "\n";
    foreach ([0, 1, 127, 128, 300, 16383, 16384, 268435455, PHP_INT_MAX, PHP_INT_MIN, -1] as $n) {
        checkVLQ($n);
    }
    $r = std::readBuffer("x\x82\x2c");
    $r->seek(1);
    $part = $r->slice(1);
    try { $part->readInt(Bin::VLQ); } catch (UnderflowException $e) { echo "short/", $part->tell(), "\n"; }
    $r->seek(1);
    echo $r->readInt(Bin::VLQ), '/', $r->tell(), "\n";
    $r = std::readBuffer("x\x82" . str_repeat("\x80", 8) . "\x00");
    $r->seek(1);
    try { $r->readInt(Bin::VLQ); } catch (ValueError $e) { echo "overflow/", $r->tell(), "\n"; }
    $r = std::readBuffer(str_repeat("\x80", 10) . "\x00");
    try { $r->readInt(Bin::VLQ); } catch (ValueError $e) { echo "long/", $r->tell(), "\n"; }
}
?>
--EXPECT--
007f8100822c81800081ffffffffffffffff7f
short/0
300/3
overflow/1
long/0
