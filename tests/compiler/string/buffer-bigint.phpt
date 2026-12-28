--TEST--
BigInt buffer fields preserve unsigned 64-bit values and signed and unsigned 128-bit limits
--FILE--
<?php
function main(): void {
    $w = std::writeBuffer();
    $u64 = std::bigInt("18446744073709551615");
    $u128 = std::bigInt("340282366920938463463374607431768211455");
    $min = std::bigInt("-170141183460469231731687303715884105728");
    $max = std::bigInt("170141183460469231731687303715884105727");
    $w->writeByte(42);
    $w->writeBigInt($u64, Bin::UInt64BE);
    $w->writeBigInt($min, Bin::Int128LE);
    $w->writeBigInt($max, Bin::Int128BE);
    $w->writeBigInt(format: Bin::UInt128LE, value: $u128);
    echo $w->tell(), '/', bin2hex($w->toString()), "\n";
    $r = std::readBuffer($w->toString());
    $r->seek(1);
    $value = $r->readBigInt(format: Bin::UInt64BE);
    echo $value->toString(), '/', ($value + std::bigInt(1))->toString(), "\n";
    echo $r->readBigInt(Bin::Int128LE)->toString(), "\n";
    echo $r->readBigInt(Bin::Int128BE)->toString(), "\n";
    echo $r->readBigInt(Bin::UInt128LE)->toString(), '/', $r->remaining(), "\n";

    $input = hex2bin("0102030405060708090a0b0c0d0e0f10");
    $r = std::readBuffer($input);
    $w->clear();
    $w->writeBigInt($r->readBigInt(Bin::UInt128BE), Bin::UInt128LE);
    echo bin2hex($w->toString()), "\n";
    $r->rewind();
    $w->clear();
    $w->writeBigInt($r->readBigInt(Bin::UInt64LE), Bin::UInt64BE);
    echo bin2hex($w->toString()), "\n";

    $w->clear();
    $w->writeBigInt(std::bigInt(-2), Bin::Int128);
    $w->writeBigInt(std::bigInt(1), Bin::UInt128);
    $w->writeBigInt(std::bigInt(1), Bin::UInt64);
    $le = pack("S", 1) === "\x01\x00";
    $n = str_repeat("\xff", 15);
    $z = str_repeat("\0", 15);
    var_dump($w->toString() === ($le ? "\xfe" . $n . "\x01" . $z : $n . "\xfe" . $z . "\x01") . pack("Q", 1));
    $r = std::readBuffer($w->toString());
    echo $r->readBigInt(Bin::Int128)->toString(), '/', $r->readBigInt(Bin::UInt128)->toString(), '/', $r->readBigInt(Bin::UInt64)->toString(), "\n";

    $w->rewind();
    $w->writeBigInt(std::bigInt(0), Bin::UInt128BE);
    var_dump(substr($w->toString(), 0, 16) === str_repeat("\0", 16));
    $before = $w->toString();
    $w->seek(1);
    $errors = 0;
    try { $w->writeBigInt(std::bigInt(-1), Bin::UInt64); } catch (ValueError $e) { ++$errors; }
    try { $w->writeBigInt($u64 + std::bigInt(1), Bin::UInt64LE); } catch (ValueError $e) { ++$errors; }
    try { $w->writeBigInt(std::bigInt(-1), Bin::UInt128BE); } catch (ValueError $e) { ++$errors; }
    try { $w->writeBigInt($u128 + std::bigInt(1), Bin::UInt128); } catch (ValueError $e) { ++$errors; }
    try { $w->writeBigInt($min - std::bigInt(1), Bin::Int128BE); } catch (ValueError $e) { ++$errors; }
    try { $w->writeBigInt($max + std::bigInt(1), Bin::Int128LE); } catch (ValueError $e) { ++$errors; }
    echo $errors, '/', $w->tell(), "\n";
    var_dump($w->toString() === $before);
    $r = std::readBuffer($input);
    $part = $r->slice(15);
    try { $part->readBigInt(Bin::UInt128BE); } catch (UnderflowException $e) { echo $part->tell(), "\n"; }
    $part->seek(8);
    try { $part->readBigInt(Bin::UInt64); } catch (UnderflowException $e) { echo $part->tell(), "\n"; }
}
?>
--EXPECT--
57/2affffffffffffffff000000000000000000000000000000807fffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff
18446744073709551615/18446744073709551616
-170141183460469231731687303715884105728
170141183460469231731687303715884105727
340282366920938463463374607431768211455/0
100f0e0d0c0b0a090807060504030201
0807060504030201
bool(true)
-2/1/1
bool(true)
6/1
bool(true)
0
8
