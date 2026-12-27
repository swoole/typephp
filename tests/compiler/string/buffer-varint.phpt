--TEST--
Unsigned LEB128 and signed ZigZag preserve all 64 bits and fail without consuming input
--FILE--
<?php
use Std\Bin;
function checkInts(int $value): void {
    $w = std::writeBuffer();
    $w->writeInt($value, Bin::UVarInt);
    $w->writeInt($value, Bin::VarInt);
    $r = std::readBuffer($w->toString());
    if ($r->readInt(Bin::UVarInt) !== $value || $r->readInt(Bin::VarInt) !== $value || !$r->eof()) {
        echo "bad ", $value, "\n";
    }
}
function main(): void {
    $w = std::writeBuffer();
    $w->writeInt(0, Bin::UVarInt);
    $w->writeInt(127, Bin::UVarInt);
    $w->writeInt(128, Bin::UVarInt);
    $w->writeInt(300, Bin::UVarInt);
    $w->writeInt(-1, Bin::VarInt);
    $w->writeInt(1, Bin::VarInt);
    $w->writeInt(-123, Bin::VarInt);
    $w->writeInt(-1, Bin::UVarInt);
    echo bin2hex($w->toString()), "\n";
    foreach ([0, 1, -1, 127, 128, 300, -123, PHP_INT_MIN, PHP_INT_MAX] as $n) {
        checkInts($n);
    }
    $r = std::readBuffer("X\xac\x02");
    $r->seek(1);
    $short = $r->slice(1);
    try { $short->readInt(Bin::UVarInt); } catch (UnderflowException $e) { echo "short/", $short->tell(), "\n"; }
    $r->seek(1);
    echo $r->readInt(Bin::UVarInt), '/', $r->tell(), "\n";
    $bad = std::readBuffer("x" . str_repeat("\xff", 9) . "\x02");
    $bad->seek(1);
    try { $bad->readInt(Bin::VarInt); } catch (ValueError $e) { echo "overflow/", $bad->tell(), "\n"; }
    $long = std::readBuffer(str_repeat("\x80", 10));
    try { $long->readInt(Bin::UVarInt); } catch (ValueError $e) { echo "long/", $long->tell(), "\n"; }
}
?>
--EXPECT--
007f8001ac020102f501ffffffffffffffffff01
short/0
300/3
overflow/1
long/0
