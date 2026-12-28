--TEST--
Bin packed BCD is unsigned, uses 1-8 bytes, pads on the left and reverses bytes but not digits
--FILE--
<?php
function main(): void {
    $w = std::writeBuffer();
    $w->writeInt(18, Bin::BCD8);
    $w->writeInt(3549, Bin::BCD16BE);
    $w->writeInt(20261228, Bin::BCD32BE);
    $w->writeInt(7, Bin::BCD16LE);
    $w->writeInt(9999999999999999, Bin::BCD64BE);
    echo bin2hex($w->toString()), "\n";
    $before = $w->toString();
    $r = std::readBuffer($before);
    echo $r->readInt(Bin::BCD8), '/', $r->readInt(Bin::BCD16BE), "\n";
    echo $r->readInt(Bin::BCD32BE), '/', $r->readInt(Bin::BCD16LE), '/', $r->readInt(Bin::BCD64BE), '/', $r->remaining(), "\n";
    $w->seek(1);
    $errors = 0;
    try { $w->writeInt(-1, Bin::BCD16); } catch (ValueError $e) { ++$errors; }
    try { $w->writeInt(100, Bin::BCD8); } catch (ValueError $e) { ++$errors; }
    try { $w->writeInt(10000000000000000, Bin::BCD64); } catch (ValueError $e) { ++$errors; }
    echo $errors, '/', $w->tell(), "\n";
    var_dump($before === $w->toString());
    $r = std::readBuffer("x\x12\x3f\xa1");
    $r->seek(1);
    try { $r->readInt(Bin::BCD16BE); } catch (ValueError $e) { echo "low/", $r->tell(), "\n"; }
    $r->seek(3);
    try { $r->readInt(Bin::BCD8); } catch (ValueError $e) { echo "high/", $r->tell(), "\n"; }
    try { $r->readInt(Bin::BCD16LE); } catch (UnderflowException $e) { echo "short/", $r->tell(), "\n"; }
    $w->clear();
    $w->writeInt(123456, Bin::BCD24LE);
    $w->writeInt(1234567890, Bin::BCD40BE);
    $w->writeInt(123456789012, Bin::BCD48LE);
    $w->writeInt(20261228183549, Bin::BCD56BE);
    echo bin2hex($w->toString()), "\n";
    $r = std::readBuffer($w->toString());
    echo $r->readInt(Bin::BCD24LE), '/', $r->readInt(Bin::BCD40BE), "\n";
    echo $r->readInt(Bin::BCD48LE), '/', $r->readInt(Bin::BCD56BE), "\n";
    $w->clear();
    $w->writeInt(format: Bin::BCD16, value: 1234);
    var_dump($w->toString() === pack('S', 0x1234));
    $r = std::readBuffer($w->toString());
    echo $r->readInt(format: Bin::BCD16), "\n";
}
?>
--EXPECT--
1835492026122807009999999999999999
18/3549
20261228/7/9999999999999999/0
3/1
bool(true)
low/1
high/3
short/3
563412123456789012907856341220261228183549
123456/1234567890
123456789012/20261228183549
bool(true)
1234
