--TEST--
Bin 24- and 48-bit integers use exactly three and six bytes and reject out-of-range values before advancing
--FILE--
<?php
function main(): void {
    $w = std::writeBuffer();
    $w->writeByte(0xaa);
    $w->writeInt(-8388608, Bin::Int24BE);
    $w->writeInt(8388607, Bin::Int24LE);
    $w->writeInt(0x123456, Bin::UInt24BE);
    $w->writeInt(0xfedcba, Bin::UInt24LE);
    $w->writeInt(-140737488355328, Bin::Int48LE);
    $w->writeInt(140737488355327, Bin::Int48BE);
    $w->writeInt(0xabcdef123456, Bin::UInt48BE);
    $w->writeInt(0x123456789abc, Bin::UInt48LE);
    echo $w->tell(), '/', bin2hex($w->toString()), "\n";

    $r = std::readBuffer($w->toString());
    $r->seek(1);
    echo $r->readInt(Bin::Int24BE), '/', $r->readInt(Bin::Int24LE), "\n";
    echo $r->readInt(Bin::UInt24BE), '/', $r->readInt(Bin::UInt24LE), "\n";
    echo $r->readInt(Bin::Int48LE), '/', $r->readInt(Bin::Int48BE), "\n";
    echo $r->readInt(Bin::UInt48BE), '/', $r->readInt(Bin::UInt48LE), '/', $r->remaining(), "\n";

    $w->clear();
    $w->writeInt(-2, Bin::Int24);
    $w->writeInt(0xffffff, Bin::UInt24);
    $w->writeInt(-3, Bin::Int48);
    $w->writeInt(0xffffffffffff, Bin::UInt48);
    $le = pack('S', 1) === "\x01\x00";
    $native = ($le ? "feffff" : "fffffe") . "ffffff"
        . ($le ? "fdffffffffff" : "fffffffffffd") . "ffffffffffff";
    var_dump(bin2hex($w->toString()) === $native);
    $r = std::readBuffer($w->toString());
    echo $r->readInt(Bin::Int24), '/', $r->readInt(Bin::UInt24), "\n";
    echo $r->readInt(Bin::Int48), '/', $r->readInt(Bin::UInt48), "\n";

    $before = $w->toString();
    $w->seek(1);
    $errors = 0;
    try { $w->writeInt(-8388609, Bin::Int24); } catch (ValueError $e) { ++$errors; }
    try { $w->writeInt(8388608, Bin::Int24LE); } catch (ValueError $e) { ++$errors; }
    try { $w->writeInt(-1, Bin::UInt24BE); } catch (ValueError $e) { ++$errors; }
    try { $w->writeInt(16777216, Bin::UInt24); } catch (ValueError $e) { ++$errors; }
    try { $w->writeInt(-140737488355329, Bin::Int48BE); } catch (ValueError $e) { ++$errors; }
    try { $w->writeInt(140737488355328, Bin::Int48); } catch (ValueError $e) { ++$errors; }
    try { $w->writeInt(-1, Bin::UInt48); } catch (ValueError $e) { ++$errors; }
    try { $w->writeInt(281474976710656, Bin::UInt48LE); } catch (ValueError $e) { ++$errors; }
    echo $errors, '/', $w->tell(), "\n";
    var_dump($before === $w->toString());

    $r = std::readBuffer("123456");
    $r->seek(1);
    try { $r->readInt(Bin::UInt48BE); } catch (UnderflowException $e) { echo $r->tell(), "\n"; }
    $r->seek(4);
    try { $r->readInt(Bin::Int24LE); } catch (UnderflowException $e) { echo $r->tell(), "\n"; }
}
?>
--EXPECT--
37/aa800000ffff7f123456badcfe0000000000807fffffffffffabcdef123456bc9a78563412
-8388608/8388607
1193046/16702650
-140737488355328/140737488355327
188900967593046/20015998343868/0
bool(true)
-2/16777215
-3/281474976710655
8/1
bool(true)
1
4
