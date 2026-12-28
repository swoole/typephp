--TEST--
Float16 and BFloat16 round independently and preserve wire order, special values and slice boundaries
--FILE--
<?php
function main(): void {
    $w = std::writeBuffer();
    $w->writeByte(1);
    $w->writeFloat(1.5, Bin::Float16BE);
    $w->writeFloat(-2, Bin::Float16LE);
    $w->writeFloat(format: Bin::BFloat16BE, value: 1.5);
    $w->writeFloat(-2.0, Bin::BFloat16LE);
    echo bin2hex($w->toString()), "\n";
    $r = std::readBuffer($w->toString());
    $r->seek(1);
    echo $r->readFloat(Bin::Float16BE), '/', $r->readFloat(Bin::Float16LE), "\n";
    echo $r->readFloat(Bin::BFloat16BE), '/', $r->readFloat(Bin::BFloat16LE), '/', $r->remaining(), "\n";

    $w->clear();
    $w->writeFloat(1001.0, Bin::Float16);
    $w->writeFloat(1001.0, Bin::BFloat16);
    var_dump($w->toString() === pack('S2', 0x63d2, 0x447a));
    $r = std::readBuffer($w->toString());
    echo $r->readFloat(Bin::Float16), '/', $r->readFloat(Bin::BFloat16), "\n";
    $w->clear();
    $w->writeFloat(-0.0, Bin::BFloat16BE);
    $w->writeFloat(65520.0, Bin::Float16BE);
    $w->writeFloat(1.0004882812500002, Bin::Float16BE);
    $w->writeFloat(1.0039062500000002, Bin::BFloat16BE);
    echo bin2hex($w->toString()), "\n";
    $r = std::readBuffer("\x7c\x01\x7f\xc0\xff\x80");
    var_dump(is_nan($r->readFloat(Bin::Float16BE)), is_nan($r->readFloat(Bin::BFloat16BE)));
    var_dump(is_infinite($r->readFloat(Bin::BFloat16BE)));
    $r = std::readBuffer("ab");
    $child = $r->slice(1);
    try { $child->readFloat(Bin::Float16); } catch (UnderflowException $e) { echo $child->tell(), "\n"; }
}
?>
--EXPECT--
013e0000c03fc000c0
1.5/-2
1.5/-2/0
bool(true)
1001/1000
80007c003c013f81
bool(true)
bool(true)
bool(true)
0
