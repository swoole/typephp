--TEST--
Stream and Bin names resolve globally and respect explicit imports
--FILE--
<?php
namespace Vendor {
    final class ReadBuffer {}
    final class Bin { public const UInt8 = 42; }
}
namespace Consumer {
    use Vendor\ReadBuffer;
    use Vendor\Bin;
    function check(ReadBuffer $value): void {
        echo get_class($value), '/', Bin::UInt8, "\n";
    }
}
namespace Example {
    final class Packet {
        public ReadBuffer $body;
        public function __construct(\ReadBuffer $input) {
            $this->body = $input;
        }
    }
    function encode(WriteBuffer $w): ReadBuffer {
        $w->writeInt(1, Bin::UInt16LE);
        $w->writeInt(2, \Bin::UInt16BE);
        return std::readBuffer($w->toString());
    }
    function check(): void {
        $w = std::writeBuffer();
        $p = new Packet(encode($w));
        echo bin2hex($p->body->toString()), '/', $p->body->readInt(Bin::UInt16LE), "\n";
        $fn = new \ReflectionFunction('Example\encode');
        echo $fn->getParameters()[0]->getType()->getName(), '/', $fn->getReturnType()->getName(), "\n";
        $prop = new \ReflectionProperty(Packet::class, 'body');
        echo $prop->getType()->getName(), "\n";
    }
}
namespace {
    function main(): void {
        Example\check();
        Consumer\check(new Vendor\ReadBuffer());
    }
}
?>
--EXPECT--
01000002/1
WriteBuffer/ReadBuffer
ReadBuffer
Vendor\ReadBuffer/42
