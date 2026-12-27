--TEST--
Global classes can use the short names of Std types without affecting builtins
--FILE--
<?php
use Std\Bin as Format;

final class Bin { public const UInt8 = 42; }
final class ReadBuffer { public function readByte(): int { return 11; } }
final class WriteBuffer { public function length(): int { return 12; } }
final class FiberGenerator {}

function main(): void {
    $r = new ReadBuffer();
    $w = new WriteBuffer();
    echo $r->readByte(), '/', $w->length(), '/', Bin::UInt8, '/', get_class(new FiberGenerator()), "\n";
    $out = std::writeBuffer();
    $out->writeInt(123, Format::UInt8);
    $in = std::readBuffer($out->toString());
    echo get_class($out), '/', get_class($in), '/', $in->readInt(Std\Bin::UInt8), "\n";
}
?>
--EXPECT--
11/12/42/FiberGenerator
Std\WriteBuffer/Std\ReadBuffer/123
